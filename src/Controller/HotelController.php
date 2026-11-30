<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\PriceService;
use App\Service\ImportService;
use Throwable;
use React\Promise\PromiseInterface;
use App\Repository\HotelRepository;
use App\Validation\HotelValidator;
use App\Validation\ImportPayload;
use App\Validation\SearchValidator;
use InvalidArgumentException;
use JsonException;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response;
use stdClass;

final class HotelController
{
    public function __construct(
        private readonly HotelRepository $repository,
        private readonly PriceService $prices,
        private readonly ImportService $imports
    ) {
    }

    private static function error(int $status, string $detail): Response
    {
        return Response::json(['detail' => $detail])->withStatus($status);
    }

    public function import(ServerRequestInterface $request): Response|PromiseInterface
    {
        $receivedAt = time();
        try {
            $payload = new ImportPayload((string) $request->getBody());
        } catch (InvalidArgumentException $e) {
            return self::error(400, $e->getMessage());
        }
        return $this->imports->submit($payload, $receivedAt)->then(
            static fn (array $result): Response => Response::json($result),
            static function (Throwable $e): Response {
                fwrite(STDERR, 'Import: ' . $e->getMessage() . PHP_EOL);
                return self::error(500, 'internal error');
            }
        );
    }

    public function put(string $id, ServerRequestInterface $request): Response
    {
        try {
            $data = json_decode((string) $request->getBody(), false, 512, JSON_THROW_ON_ERROR);
            $hotel = HotelValidator::contract($id, $data);
        } catch (JsonException | InvalidArgumentException $e) {
            return self::error(422, $e->getMessage());
        }
        $this->repository->save($hotel);
        return Response::json($hotel->toArray());
    }

    public function delete(string $id): Response
    {
        if (!$this->repository->delete($id)) {
            return self::error(404, 'not found');
        }
        return Response::json(['deleted' => true]);
    }

    public function search(ServerRequestInterface $request): Response
    {
        try {
            $parameters = SearchValidator::parse($request->getQueryParams());
        } catch (InvalidArgumentException $e) {
            return self::error(422, $e->getMessage());
        }
        return Response::json($this->repository->search(...$parameters));
    }

    public function source(ServerRequestInterface $request): Response
    {
        try {
            $data = json_decode((string) $request->getBody(), false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return self::error(422, 'Invalid JSON');
        }
        if (!$data instanceof stdClass || !isset($data->url) || !is_string($data->url)
            || !preg_match('~\Ahttps?://~', $data->url)) {
            return self::error(422, 'Invalid supplier URL');
        }
        $this->prices->setSource($data->url);
        return Response::json(['source' => $data->url]);
    }

    public function get(string $id): Response|PromiseInterface
    {
        return $this->prices->get($id);
    }
}
