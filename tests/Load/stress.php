<?php
declare(strict_types=1);

require '/app/vendor/autoload.php';

use React\EventLoop\Loop;
use React\Http\Browser;
use React\Promise\Deferred;
use function React\Promise\all;

const API = 'http://hotels-test-api:8000';
const SUPPLIER = 'http://hotels-test-supplier:9000';

function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo "[PASS] $label\n";
}
function waitAll(array $promises): array {
    $result = null; $error = null;
    all($promises)->then(
        function ($r) use (&$result) { $result = $r; Loop::stop(); },
        function ($e) use (&$error) { $error = $e; Loop::stop(); }
    );
    if ($result === null && $error === null) Loop::run();
    if ($error !== null) throw $error;
    return $result;
}
function decode($r): array { return json_decode((string)$r->getBody(),true,512,JSON_THROW_ON_ERROR); }
function percentile(array $values, float $p): float {
    sort($values, SORT_NUMERIC);
    return $values[max(0,(int)ceil(count($values)*$p)-1)];
}
function payload(int $price): string {
    $body = '{"hotels":[';
    $amenities = array_fill(0, 40, 'a');
    for ($i=1;$i<=50000;$i++) {
        $body .= ($i === 1 ? '' : ',') . json_encode([
            'id'=>sprintf('h-%07d',$i+2000000),'name'=>'Hotel '.$i,'city'=>'STX',
            'price'=>(string)$price,'stars'=>$i%6,
            'address'=>str_repeat('A',12),'amenities'=>$amenities
        ],JSON_THROW_ON_ERROR);
    }
    return $body.']}';
}

$browser = (new Browser())->withTimeout(20)->withRejectErrorResponse(false)->withResponseBuffer(4*1024*1024);
$bodyA=payload(4000);
$bodyB=payload(5000);
check(strlen($bodyA)<15000000 && strlen($bodyB)<15000000,'Two dense snapshots under 15 MB each ('.strlen($bodyA).' bytes)');
$r=waitAll([$browser->post(API.'/import',['Content-Type'=>'application/json'],$bodyA)])[0];
check($r->getStatusCode()===200 && decode($r)['imported']===50000,'Dense baseline import');
$start=microtime(true);
$jobs=[
    $browser->post(API.'/import',['Content-Type'=>'application/json'],$bodyB),
    $browser->post(API.'/import',['Content-Type'=>'application/json'],$bodyA)
];
unset($bodyA,$bodyB);
$latencies=[];
for($i=0;$i<30;$i++){
    $deferred=new Deferred();
    $jobs[]=$deferred->promise();
    Loop::addTimer($i*0.045,function()use($browser,$deferred,&$latencies){
        $sent=microtime(true);
        $browser->get(API.'/hotels?city=STX&limit=20')->then(function($r)use($deferred,&$latencies,$sent){
            $d=decode($r);
            $prices=array_unique(array_column($d['items']??[],'price_minor'));
            if($r->getStatusCode()!==200 || $d['total']!==50000 || count($d['items'])!==20 || count($prices)!==1 || !in_array(reset($prices),[400000,500000],true)){
                throw new RuntimeException('Partial snapshot or mixed prices');
            }
            $latencies[]=microtime(true)-$sent;
            $deferred->resolve(true);
        })->then(null,static fn($e)=>$deferred->reject($e));
    });
}
$results=waitAll($jobs);
check($results[0]->getStatusCode()===200 && decode($results[0])['imported']===50000 && $results[1]->getStatusCode()===200 && decode($results[1])['imported']===50000,'Two simultaneous complete imports');
check(count($latencies)===30 && max($latencies)<3,'30 searches during two imports, max '.round(max($latencies),3).' s, p95 '.round(percentile($latencies,.95),3).' s');

$ids=[];
$setup=[];
for($i=0;$i<120;$i++){
    $id=sprintf('h-%07d',3000000+$i);
    $ids[]=$id;
    $setup[]=$browser->get(SUPPLIER.'/set?id='.$id.'&mode='.($i<40?'hang':'slow'));
}
waitAll($setup);
$jobs=[];$latencies=[];$status=[];
$before=decode(waitAll([$browser->get(API.'/stats')])[0]);
foreach($ids as $i=>$id){
    $sent=microtime(true);
    $jobs[]=$browser->get(API.'/hotels/'.$id)->then(function($r)use(&$latencies,&$status,$i,$sent){
        $d=decode($r);
        $expected=$i<40?503:200;
        if($r->getStatusCode()!==$expected || ($expected===200 && $d['price_minor']!==540055) || ($expected===503 && !$r->hasHeader('Retry-After'))){
            throw new RuntimeException('Unexpected upstream result '.$i.': '.$r->getStatusCode());
        }
        $latencies[]=microtime(true)-$sent;
        $status[]=$expected;
    });
}
$healthLatencies=[];
for($i=0;$i<10;$i++){
    $deferred=new Deferred();$jobs[]=$deferred->promise();
    Loop::addTimer($i*0.12,function()use($browser,$deferred,&$healthLatencies){
        $sent=microtime(true);
        $browser->get(API.'/health')->then(function($r)use($deferred,&$healthLatencies,$sent){
            if($r->getStatusCode()!==200)throw new RuntimeException('Health failed');
            $healthLatencies[]=microtime(true)-$sent;
            $deferred->resolve(true);
        })->then(null,static fn($e)=>$deferred->reject($e));
    });
}
waitAll($jobs);
$after=decode(waitAll([$browser->get(API.'/stats')])[0]);
check(count($status)===120 && max($latencies)<3,'120 distinct supplier requests (40 hanging), max '.round(max($latencies),3).' s, p95 '.round(percentile($latencies,.95),3).' s');
check($after['supplier_requests']-$before['supplier_requests']===120,'Distinct supplier request counters');
check(count($healthLatencies)===10 && max($healthLatencies)<3,'Health responsive during supplier failure, max '.round(max($healthLatencies),3).' s');
echo "ALL STRESS CHECKS PASSED\n";
