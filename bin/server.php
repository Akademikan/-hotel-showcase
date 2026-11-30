<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Application;
use React\Http\HttpServer;
use React\Socket\SocketServer;
use React\Http\Middleware\StreamingRequestMiddleware;
use React\Http\Middleware\RequestBodyBufferMiddleware;
use React\Http\Middleware\LimitConcurrentRequestsMiddleware;
use Psr\Http\Message\ServerRequestInterface;

$app = new Application();
$writeLimit = new LimitConcurrentRequestsMiddleware(2);
$largeBuffer = new RequestBodyBufferMiddleware(16 * 1024 * 1024);
$smallBuffer = new RequestBodyBufferMiddleware(64 * 1024);

$server = new HttpServer(
    new StreamingRequestMiddleware(),
    static function (ServerRequestInterface $request, callable $next) use ($writeLimit, $largeBuffer, $smallBuffer) {
        if (in_array($request->getMethod(), ['POST', 'PUT'], true)) {
            return $writeLimit($request, static fn ($r) => $largeBuffer($r, $next));
        }
        return $smallBuffer($request, $next);
    },
    $app
);

$socket = new SocketServer('0.0.0.0:8000');

$server->listen($socket);

echo 'Hotel Showcase started on port 8000' . PHP_EOL;