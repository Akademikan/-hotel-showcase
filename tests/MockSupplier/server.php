<?php
declare(strict_types=1);

require '/app/vendor/autoload.php';

use Psr\Http\Message\ServerRequestInterface;
use React\EventLoop\Loop;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Promise\Deferred;
use React\Socket\SocketServer;

$modes = [];
$calls = [];
$server = new HttpServer(function (ServerRequestInterface $r) use (&$modes, &$calls) {
    $id = $r->getQueryParams()['id'] ?? '';
    if ($r->getUri()->getPath() === '/set') {
        $modes[$id] = $r->getQueryParams()['mode'] ?? 'ok';
        return Response::json(['ok' => true]);
    }
    if ($r->getUri()->getPath() === '/calls') {
        return Response::json(['calls' => $calls[$id] ?? 0]);
    }
    $path = $r->getUri()->getPath();
    if ($path !== '/hotel' && $path !== '/alternate/hotel') {
        return new Response(404);
    }
    $calls[$id] = ($calls[$id] ?? 0) + 1;
    $mode = $path === '/alternate/hotel' ? 'price2' : ($modes[$id] ?? 'ok');
    $price = $mode === 'price2' ? '6800.25' : '5400.55';
    $headers = ['Content-Type' => 'application/xml; charset=utf-8'];
    if ($mode === 'missing') {
        return new Response(200, $headers, '<HotelResponse><Error code="HOTEL_NOT_FOUND">Not found</Error></HotelResponse>');
    }
    if ($mode === 'busy') {
        return new Response(503, $headers + ['Retry-After' => '4'], '<HotelResponse><Error code="BUSY">Try later</Error></HotelResponse>');
    }
    if ($mode === 'badgateway') {
        return new Response(502, ['Content-Type' => 'text/html'], '<html>Bad gateway</html>');
    }
    $body = '<?xml version="1.0" encoding="UTF-8"?><HotelResponse><Hotel id="' .
        htmlspecialchars($id, ENT_XML1, 'UTF-8') . '" city="SVX"><Name>' .
        'Гостиница &quot;Исеть&quot; &amp; SPA</Name><Price>' . $price . '</Price></Hotel></HotelResponse>';
    $response = new Response(200, $headers, $body);
    if ($mode === 'slow' || $mode === 'hang') {
        $deferred = new Deferred();
        Loop::addTimer($mode === 'slow' ? 0.35 : 8.0, static fn () => $deferred->resolve($response));
        return $deferred->promise();
    }
    return $response;
});
$server->listen(new SocketServer('0.0.0.0:9000'));
echo "Mock supplier ready\n";
