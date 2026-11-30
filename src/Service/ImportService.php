<?php
declare(strict_types=1);

namespace App\Service;

use App\Repository\HotelRepository;
use App\Validation\ImportPayload;
use Generator;
use React\EventLoop\Loop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SplQueue;
use Throwable;

/**
 * Stage complete snapshots in short transactions, yielding to network I/O
 * between batches. Publish only once the entire snapshot has been staged.
 */
final class ImportService
{
    private SplQueue $queue;
    private ?Deferred $active = null;
    private ?Generator $records = null;
    private int $timestamp = 0;
    private int $skipped = 0;

    public function __construct(
        private readonly HotelRepository $repository,
        private readonly PriceService $prices
    ) {
        $this->queue = new SplQueue();
    }

    public function submit(ImportPayload $payload, int $timestamp): PromiseInterface
    {
        $deferred = new Deferred();
        $this->queue->enqueue([$payload->records(), $timestamp, $deferred]);
        $this->startNext();
        return $deferred->promise();
    }

    private function startNext(): void
    {
        if ($this->active !== null || $this->queue->isEmpty()) {
            return;
        }
        [$this->records, $this->timestamp, $this->active] = $this->queue->dequeue();
        $this->skipped = 0;
        try {
            $this->repository->clearStage();
            Loop::futureTick(fn () => $this->step());
        } catch (Throwable $e) {
            $this->fail($e);
        }
    }

    private function batch(): Generator
    {
        $deadline = hrtime(true) + 10_000_000;
        for ($i = 0; $i < 512 && $this->records->valid(); ++$i) {
            yield $this->records->current();
            $this->records->next();
            if (hrtime(true) >= $deadline) {
                break;
            }
        }
    }

    private function step(): void
    {
        try {
            $this->skipped += $this->repository->stageRecords($this->batch(), $this->timestamp);
            if ($this->records->valid()) {
                Loop::addTimer(0.001, fn () => $this->step());
                return;
            }
            $result = $this->repository->publishStage($this->skipped);
            $this->prices->imported();
            $deferred = $this->active;
            $this->active = null;
            $this->records = null;
            $deferred->resolve($result);
            $this->startNext();
        } catch (Throwable $e) {
            $this->fail($e);
        }
    }

    private function fail(Throwable $error): void
    {
        try {
            $this->repository->clearStage();
        } catch (Throwable $e) {
            fwrite(STDERR, 'Import stage cleanup: ' . $e->getMessage() . PHP_EOL);
        }
        $deferred = $this->active;
        $this->active = null;
        $this->records = null;
        $deferred?->reject($error);
        $this->startNext();
    }
}
