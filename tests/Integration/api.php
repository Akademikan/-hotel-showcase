<?php
declare(strict_types=1);

require '/app/vendor/autoload.php';

use React\EventLoop\Loop;
use React\Http\Browser;
use Psr\Http\Message\ResponseInterface;
use function React\Promise\all;

const API = 'http://hotels-test-api:8000';
const SUPPLIER = 'http://hotels-test-supplier:9000';
$count = 0;
function check(bool $ok, string $label): void {
    global $count;
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    ++$count;
    echo "[PASS] $label\n";
}
function call(string $method, string $path, mixed $data = null, ?string $raw = null, string $base = API): array {
    $context = stream_context_create(['http' => [
        'method' => $method, 'ignore_errors' => true, 'timeout' => 5,
        'header' => "Content-Type: application/json\r\nConnection: close\r\n",
        'content' => $raw ?? ($data === null ? '' : json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))
    ]]);
    $start = microtime(true);
    $body = file_get_contents($base . $path, false, $context);
    if ($body === false) throw new RuntimeException('HTTP transport failure: ' . $path);
    $elapsed = microtime(true) - $start;
    $headers = [];
    foreach ($http_response_header as $line) {
        if (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $headers[strtolower($k)] = trim($v);
        }
    }
    return [(int) explode(' ', $http_response_header[0])[1], json_decode($body, true, 512, JSON_THROW_ON_ERROR), $headers, $elapsed];
}
function mode(string $id, string $mode): void {
    call('GET', '/set?id=' . $id . '&mode=' . $mode, base: SUPPLIER);
}
function calls(string $id): int {
    return call('GET', '/calls?id=' . $id, base: SUPPLIER)[1]['calls'];
}
function supplier(string $id, string $price, array $extra = []): array {
    return ['id' => $id, 'name' => 'Hotel', 'city' => 'SVX', 'price' => $price] + $extra;
}

check(call('GET', '/health')[0] === 200, 'Health before supplier configuration');
check(call('GET', '/hotels/h-0000099')[0] === 503, 'Unknown hotel before source');
check(call('POST', '/supplier/source', ['url' => 'ftp://invalid'])[0] === 422, 'Invalid source');
check(call('POST', '/supplier/source', ['url' => SUPPLIER])[1] === ['source' => SUPPLIER], 'Set source');
check(call('PUT', '/hotels/c-17', ['name'=>'Contract', 'city'=>'SVX', 'price_minor'=>200000])[0] === 200, 'Contract create');
check(call('PUT', '/hotels/h-0000001', ['name'=>'Wrong', 'city'=>'SVX', 'price_minor'=>1])[0] === 422, 'Reject supplier PUT');
check(call('PUT', '/hotels/c-17', ['name'=>'Wrong', 'city'=>'SVX', 'price_minor'=>'1'])[0] === 422, 'Reject string price');
check(call('PUT', '/hotels/c-17', ['name'=>'Wrong', 'city'=>'SVX', 'price_minor'=>1, 'stars'=>4.5])[0] === 422, 'Reject fractional stars');
$r = call('POST', '/import', ['hotels'=>[
    supplier('h-0000001','3000',['stars'=>4,'address'=>'Old address','amenities'=>['wifi']]),
    supplier('h-0000002','2000'), supplier('h-0000002','1500'),
    supplier('h-0000003','0'), null, ['id'=>'bad']
]]);
check($r[0] === 200 && $r[1] === ['imported'=>2,'skipped'=>3,'dropped'=>0], 'Import duplicates and invalid records');
$r = call('GET','/hotels?city=SVX');
check($r[1]['total'] === 3 && array_column($r[1]['items'],'id') === ['h-0000002','c-17','h-0000001'], 'Search ordering and contract inclusion');
check(call('GET','/hotels?city=SVX&stars_min=4')[1]['total'] === 1, 'Stars filter');
check(call('GET','/hotels?city=SVX&stars_min=0&max_price=200000')[1]['total'] === 2, 'Price filter and unknown stars');
check(call('GET','/hotels?city=SVX&offset=1&limit=1')[1]['items'][0]['id'] === 'c-17', 'Pagination');
foreach (['city=svx','city=SVX&limit=0','city=SVX&offset=-1','city=SVX&stars_min=6','city=SVX&max_price=1.5','city=SVX&limit[]=1'] as $query) {
    check(call('GET','/hotels?'.$query)[0] === 422, 'Invalid query '.$query);
}
check(call('POST','/import',raw:'{')[0] === 400, 'Invalid JSON import');
check(call('POST','/import',['hotels'=>(object)[]])[0] === 400, 'Invalid hotels container');
check(call('GET','/hotels?city=SVX')[1]['total'] === 3, 'Invalid body preserves snapshot');
$r = call('GET','/hotels/h-0000001');
check($r[0] === 200 && $r[2]['x-source'] === 'LOCAL' && calls('h-0000001') === 0, 'Fresh import cache');
$r = call('GET','/hotels/c-17');
check($r[0] === 200 && $r[2]['x-source'] === 'LOCAL' && calls('c-17') === 0, 'Contract never contacts supplier');
check(call('DELETE','/hotels/h-0000002')[0] === 200, 'Delete supplier hotel');
check(call('GET','/hotels/h-0000002')[0] === 404 && calls('h-0000002') === 0, 'Hidden hotel not fetched');
check(call('DELETE','/hotels/h-0000002')[0] === 404, 'Repeat deletion');
$r = call('POST','/import',['hotels'=>[supplier('h-0000002','1200')]]);
check($r[1] === ['imported'=>1,'skipped'=>0,'dropped'=>1], 'Full snapshot drops absent hotels and restores hidden');
check(call('GET','/hotels?city=SVX')[1]['total'] === 2, 'Contract preserved');
check(call('GET','/hotels/h-0000002')[1]['price_minor'] === 120000, 'Restored hotel price');
$r = call('GET','/hotels/h-0000010');
check($r[0] === 200 && $r[2]['x-source'] === 'SUPPLIER' && $r[1]['price_minor'] === 540055, 'Supplier XML price');
check($r[1]['name'] === 'Гостиница "Исеть" & SPA' && $r[1]['stars'] === null && $r[1]['amenities'] === [], 'XML UTF-8 entities and optional fields');
check(call('GET','/hotels/h-0000010')[2]['x-source'] === 'LOCAL' && calls('h-0000010') === 1, 'Supplier price cached');
mode('h-0000011','missing');
check(call('GET','/hotels/h-0000011')[0] === 404, 'HTTP 200 XML not found');
mode('h-0000011','ok');
check(call('GET','/hotels/h-0000011')[0] === 200 && calls('h-0000011') === 2, 'No negative cache');
mode('h-0000012','busy');
$r = call('GET','/hotels/h-0000012');
check($r[0] === 503 && $r[2]['retry-after'] === '4', 'BUSY Retry-After');
check(call('GET','/hotels/h-0000012')[0] === 503 && calls('h-0000012') === 1, 'BUSY backoff');
mode('h-0000013','badgateway');
check(call('GET','/hotels/h-0000013')[0] === 503, '502 HTML upstream');
mode('h-0000014','hang');
$r = call('GET','/hotels/h-0000014');
check($r[0] === 503 && $r[3] < 3 && isset($r[2]['retry-after']), 'Hanging supplier deadline '.round($r[3],3).' s');
mode('h-0000015','slow');
$before = call('GET','/stats')[1];
$browser = (new Browser())->withTimeout(4)->withRejectErrorResponse(false);
$promises = [];
for ($i=0; $i<20; $i++) $promises[] = $browser->get(API.'/hotels/h-0000015');
$results = null;
$error = null;
all($promises)->then(function ($r) use (&$results) { $results = $r; Loop::stop(); }, function ($e) use (&$error) { $error = $e; Loop::stop(); });
Loop::run();
if ($error) throw $error;
check(count($results ?? []) === 20, '20 concurrent cards returned');
foreach ($results as $r) {
    if ($r->getStatusCode() !== 200 || json_decode((string)$r->getBody(),true)['price_minor'] !== 540055 || $r->getHeaderLine('X-Source') !== 'SUPPLIER') {
        throw new RuntimeException('Concurrent response body or headers invalid');
    }
}
check(calls('h-0000015') === 1, 'Singleflight one external request');
$after = call('GET','/stats')[1];
check($after['supplier_requests'] - $before['supplier_requests'] === 1 && $after['served_from_supplier'] - $before['served_from_supplier'] === 20, 'Independent supplier counters');
check(call('DELETE','/hotels/c-17')[0] === 200 && call('GET','/hotels/c-17')[0] === 404, 'Delete contract');
check(call('GET','/health')[0] === 200, 'Health after integration suite');
echo "ALL $count API CHECKS PASSED\n";
