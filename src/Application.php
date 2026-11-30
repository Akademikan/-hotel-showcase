<?php
declare(strict_types=1);

namespace App;

use App\Controller\HealthController;
use App\Controller\HotelController;
use App\Infrastructure\Database;
use App\Infrastructure\Stats;
use App\Service\PriceService;
use App\Service\ImportService;
use App\Supplier\SupplierClient;
use React\Promise\PromiseInterface;
use App\Repository\HotelRepository;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response;
use Throwable;

final class Application
{
    private HealthController $healthController;
    private HotelController $hotelController;
    private Database $database;
    private HotelRepository $repository;
    private Stats $stats;

    public function __construct()
    {
        $this->healthController = new HealthController();
        $this->database = new Database();
        $this->repository = new HotelRepository($this->database->connection());
        $this->stats = new Stats();
        $prices = new PriceService($this->repository, $this->stats, new SupplierClient($this->stats));
        $imports = new ImportService($this->repository, $prices);
        $this->hotelController = new HotelController($this->repository, $prices, $imports);
    }

    public function __invoke(ServerRequestInterface $request): Response|PromiseInterface
    {
        $method = $request->getMethod();
        $path = $request->getUri()->getPath();
        try {
            if ($method === 'GET' && $path === '/health') {
                return $this->healthController->handle();
            }
            if ($method === 'GET' && $path === '/stats') {
                return Response::json($this->stats->snapshot($this->repository));
            }
            if ($method === 'POST' && $path === '/supplier/source') {
                return $this->hotelController->source($request);
            }
            if ($method === 'POST' && $path === '/import') {
                return $this->hotelController->import($request);
            }
            if ($method === 'GET' && $path === '/hotels') {
                return $this->hotelController->search($request);
            }
            if (preg_match('~\A/hotels/([^/]+)\z~', $path, $matches)) {
                $id = rawurldecode($matches[1]);
                return match ($method) {
                    'GET' => $this->hotelController->get($id),
                    'PUT' => $this->hotelController->put($id, $request),
                    'DELETE' => $this->hotelController->delete($id),
                    default => Response::json(['detail' => 'not found'])->withStatus(404)
                };
            }
            return Response::json(['detail' => 'not found'])->withStatus(404);
        } catch (Throwable $e) {
            fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . PHP_EOL);
            return Response::json(['detail' => 'internal error'])->withStatus(500);
        }
    }
}
