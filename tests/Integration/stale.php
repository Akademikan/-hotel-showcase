<?php
declare(strict_types=1);

require '/app/vendor/autoload.php';

use App\Infrastructure\Database;
use App\Infrastructure\Stats;
use App\Repository\HotelRepository;
use App\Service\PriceService;
use App\Supplier\SupplierClient;
use App\Validation\HotelValidator;
use React\EventLoop\Loop;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;

const SUPPLIER = 'http://hotels-test-supplier:9000';

$db = new Database();
$repo = new HotelRepository($db->connection());
$stats = new Stats();
$service = new PriceService($repo, $stats, new SupplierClient($stats));
$service->setSource(SUPPLIER);

function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo "[PASS] $label\n";
}
function awaitResponse(Response|PromiseInterface $value): Response {
    if ($value instanceof Response) return $value;
    $result = null;
    $error = null;
    $value->then(function ($r) use (&$result) { $result = $r; Loop::stop(); }, function ($e) use (&$error) { $error = $e; Loop::stop(); });
    if ($result === null && $error === null) Loop::run();
    if ($error) throw $error;
    return $result;
}
function seed(HotelRepository $repo, string $id, int $age = 61): void {
    $repo->save(HotelValidator::supplier((object)[
        'id'=>$id, 'name'=>'Old name', 'city'=>'SVX', 'price'=>'1000',
        'stars'=>4, 'address'=>'Old address', 'amenities'=>['wifi']
    ], time() - $age));
}
function body(Response $r): array { return json_decode((string)$r->getBody(), true, 512, JSON_THROW_ON_ERROR); }
function mode(string $id, string $mode): void {
    file_get_contents(SUPPLIER . '/set?id=' . $id . '&mode=' . $mode);
}
seed($repo,'h-0000080',10);
$r = awaitResponse($service->get('h-0000080'));
check($r->getHeaderLine('X-Source') === 'LOCAL' && body($r)['price_minor'] === 100000, 'Fresh cached price');
seed($repo,'h-0000081');
$r = awaitResponse($service->get('h-0000081'));
check($r->getStatusCode() === 200 && $r->getHeaderLine('X-Source') === 'SUPPLIER' && body($r)['price_minor'] === 540055, 'Stale price refreshed');
check(body($r)['stars'] === 4 && body($r)['address'] === 'Old address' && body($r)['amenities'] === ['wifi'], 'Missing XML optional fields merged with stored data');
check($repo->find('h-0000081')->priceMinor === 540055 && $repo->find('h-0000081')->priceUpdatedAt >= time()-3, 'Refresh persisted');
foreach (['busy','badgateway','hang'] as $i=>$mode) {
    $id = 'h-000008' . ($i+2);
    seed($repo,$id);
    mode($id,$mode);
    $start = microtime(true);
    $r = awaitResponse($service->get($id));
    check($r->getStatusCode() === 200 && $r->getHeaderLine('X-Source') === 'SUPPLIER' && body($r)['price_minor'] === 100000 && microtime(true)-$start < 3, 'Stale fallback on '.$mode);
}
seed($repo,'h-0000085');
mode('h-0000085','missing');
check(awaitResponse($service->get('h-0000085'))->getStatusCode() === 404 && $repo->find('h-0000085') === null, 'NOT_FOUND removes stale hotel');
mode('h-0000085','ok');
check(awaitResponse($service->get('h-0000085'))->getStatusCode() === 200, 'NOT_FOUND never permanently cached');

seed($repo,'h-0000086');
mode('h-0000086','slow');
$pending = $service->get('h-0000086');
Loop::addTimer(0.05, static fn () => $repo->delete('h-0000086'));
check(awaitResponse($pending)->getStatusCode() === 404 && $repo->find('h-0000086') === null, 'Deletion wins over in-flight refresh');

seed($repo,'h-0000087');
mode('h-0000087','slow');
$pending = $service->get('h-0000087');
Loop::addTimer(0.05, static function () use ($repo,$service) {
    $repo->replaceSupplier([(object)['id'=>'h-0000087','name'=>'Snapshot','city'=>'SVX','price'=>'7777']],time());
    $service->imported();
});
$r = awaitResponse($pending);
check(body($r)['price_minor'] === 777700 && $repo->find('h-0000087')->priceMinor === 777700, 'New import wins over in-flight refresh');
mode('h-0000088','slow');
$pending = $service->get('h-0000088');
Loop::addTimer(0.05, static function () use ($repo,$service) {
    $repo->replaceSupplier([],time());
    $service->imported();
});
check(awaitResponse($pending)->getStatusCode() === 404 && $repo->find('h-0000088') === null, 'New snapshot wins over previously unknown in-flight hotel');

mode('h-0000089','busy');
check(awaitResponse($service->get('h-0000089'))->getStatusCode() === 503, 'BUSY for unknown ID');
$before=$stats->snapshot($repo)['supplier_requests'];
$repo->replaceSupplier([],time());
$service->imported();
$r=awaitResponse($service->get('h-0000089'));
check($r->getStatusCode() === 503 && $stats->snapshot($repo)['supplier_requests']===$before, 'Import does not cancel active Retry-After');
echo "ALL STALE/RACE CHECKS PASSED\n";
