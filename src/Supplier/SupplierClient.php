<?php
declare(strict_types=1);

namespace App\Supplier;

use App\Infrastructure\Stats;
use Psr\Http\Message\ResponseInterface;
use React\Http\Browser;
use React\Promise\PromiseInterface;
use Throwable;
use function React\Promise\resolve;

final class SupplierClient
{
    private Browser $browser;
    private ?string $source = null;

    public function __construct(private readonly Stats $stats)
    {
        $this->browser = (new Browser())
            ->withTimeout(1.7)
            ->withRejectErrorResponse(false)
            ->withFollowRedirects(false)
            ->withResponseBuffer(1024 * 1024);
    }

    public function setSource(string $source): void
    {
        $this->source = $source;
    }

    public function hasSource(): bool
    {
        return $this->source !== null;
    }

    /** @return PromiseInterface<array{kind:string,body?:string,retry?:int}> */
    public function request(string $id): PromiseInterface
    {
        if ($this->source === null) {
            return resolve(['kind' => 'unavailable', 'retry' => 1]);
        }
        $url = rtrim($this->source, '/') . '/hotel?id=' . rawurlencode($id);
        try {
            $this->stats->incrementSupplierRequests();
            return $this->browser->get($url, ['Accept' => 'application/xml'])->then(
                static function (ResponseInterface $response): array {
                    $status = $response->getStatusCode();
                    if ($status === 200) {
                        return ['kind' => 'xml', 'body' => (string) $response->getBody()];
                    }
                    if ($status === 503) {
                        $header = $response->getHeaderLine('Retry-After');
                        $retry = preg_match('/\A[0-9]+\z/', $header) ? (int) $header : 1;
                        return ['kind' => 'busy', 'retry' => $retry];
                    }
                    return ['kind' => 'unavailable', 'retry' => 1];
                },
                static fn (Throwable $e): array => ['kind' => 'unavailable', 'retry' => 1]
            );
        } catch (Throwable $e) {
            return resolve(['kind' => 'unavailable', 'retry' => 1]);
        }
    }
}
