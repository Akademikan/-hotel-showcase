<?php
declare(strict_types=1);

namespace App\Service;

use App\Domain\Hotel;
use App\Infrastructure\Stats;
use App\Repository\HotelRepository;
use App\Supplier\SupplierClient;
use App\Supplier\XmlParser;
use App\Validation\HotelValidator;
use InvalidArgumentException;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;
use Throwable;

final class PriceService
{
    private const TTL = 55;
    private int $sourceVersion = 0;
    private int $importVersion = 0;
    private array $pending = [];
    private array $retryUntil = [];
    private XmlParser $parser;

    public function __construct(
        private readonly HotelRepository $repository,
        private readonly Stats $stats,
        private readonly SupplierClient $client
    ) {
        $this->parser = new XmlParser();
    }

    public function setSource(string $url): void
    {
        $this->client->setSource($url);
        ++$this->sourceVersion;
        $this->retryUntil = [];
    }

    public function imported(): void
    {
        ++$this->importVersion;
    }

    private function local(Hotel $hotel): Response
    {
        $this->stats->incrementLocal();
        return $this->card($hotel, 'LOCAL');
    }

    private function card(Hotel $hotel, string $source): Response
    {
        return new Response(200, ['Content-Type' => 'application/json', 'X-Source' => $source], $hotel->toJson());
    }

    private function notFound(): Response
    {
        return Response::json(['detail' => 'not found'])->withStatus(404);
    }

    private function unavailable(?Hotel $hotel, int $retry, string $source): Response
    {
        if ($hotel !== null) {
            return $source === 'LOCAL' ? $this->local($hotel) : $this->card($hotel, $source);
        }
        return Response::json(['detail' => 'supplier unavailable'])
            ->withStatus(503)->withHeader('Retry-After', (string) max(0, $retry));
    }

    public function get(string $id): Response|PromiseInterface
    {
        if (HotelValidator::isContractId($id)) {
            $hotel = $this->repository->find($id);
            return $hotel === null ? $this->notFound() : $this->local($hotel);
        }
        if (!HotelValidator::isSupplierId($id) || $this->repository->isHidden($id)) {
            return $this->notFound();
        }

        $hotel = $this->repository->find($id);
        if ($hotel !== null && $hotel->priceUpdatedAt !== null
            && time() - $hotel->priceUpdatedAt < self::TTL) {
            return $this->local($hotel);
        }
        if (!$this->client->hasSource()) {
            return $this->unavailable($hotel, 1, 'LOCAL');
        }

        $now = microtime(true);
        // Keep only active backoffs; bounded storage for repeated BUSY responses.
        if (isset($this->retryUntil[$id])) {
            $remaining = $this->retryUntil[$id] - $now;
            if ($remaining > 0) {
                return $this->unavailable($hotel, (int) ceil($remaining), 'LOCAL');
            }
            unset($this->retryUntil[$id]);
        }

        $sourceVersion = $this->sourceVersion;
        $importVersion = $this->importVersion;
        $key = $sourceVersion . ':' . $importVersion . ':' . $id;
        $this->stats->incrementFromSupplier();

        if (isset($this->pending[$key])) {
            return $this->copyResponse($this->pending[$key]);
        }

        $requestedAt = time();
        $promise = $this->client->request($id)->then(
            function (array $result) use ($id, $sourceVersion, $importVersion, $requestedAt): Response {
                $current = $this->repository->find($id);
                if ($this->repository->isHidden($id)) {
                    return $this->notFound();
                }
                // Do not let an old request overwrite a newer full snapshot or source.
                if ($sourceVersion !== $this->sourceVersion) {
                    return $this->unavailable($current, 1, 'SUPPLIER');
                }
                $retry = $result['retry'] ?? 1;
                if ($result['kind'] === 'busy' && $retry > 0) {
                    if (count($this->retryUntil) >= 10000) {
                        $this->retryUntil = array_filter($this->retryUntil, static fn ($until) => $until > microtime(true));
                        if (count($this->retryUntil) >= 10000) {
                            array_shift($this->retryUntil);
                        }
                    }
                    $this->retryUntil[$id] = microtime(true) + $retry;
                }
                if ($importVersion !== $this->importVersion) {
                    if ($current !== null) {
                        return $this->card($current, 'SUPPLIER');
                    }
                    if ($result['kind'] !== 'xml') {
                        return $this->unavailable(null, $retry, 'SUPPLIER');
                    }
                    return $this->notFound();
                }
                if ($result['kind'] === 'xml') {
                    try {
                        $updated = $this->parser->parse($result['body'], $id, $current, $requestedAt);
                    } catch (InvalidArgumentException $e) {
                        return $this->unavailable($current, 1, 'SUPPLIER');
                    }
                    if ($updated === null) {
                        $this->repository->forgetSupplier($id);
                        return $this->notFound();
                    }
                    $this->repository->save($updated);
                    return $this->card($updated, 'SUPPLIER');
                }
                return $this->unavailable($current, $retry, 'SUPPLIER');
            }
        )->then(null, function (Throwable $e): Response {
            fwrite(STDERR, 'Price refresh: ' . $e->getMessage() . PHP_EOL);
            return Response::json(['detail' => 'supplier unavailable'])->withStatus(503)->withHeader('Retry-After', '1');
        });

        $this->pending[$key] = $promise;
        $promise->then(function () use ($key): void {
            unset($this->pending[$key]);
        });
        return $this->copyResponse($promise);
    }

    // Give each waiter an independent PSR-7 response body.
    private function copyResponse(PromiseInterface $promise): PromiseInterface
    {
        return $promise->then(static fn (Response $r): Response =>
            new Response($r->getStatusCode(), $r->getHeaders(), (string) $r->getBody())
        );
    }
}
