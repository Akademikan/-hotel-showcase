<?php
declare(strict_types=1);

require '/app/vendor/autoload.php';

use React\EventLoop\Loop;
use React\Http\Browser;
use function React\Promise\all;

const API = 'http://hotels-test-api:8000';
function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo "[PASS] $label\n";
}
function call(string $method, string $path, string $payload = ''): array {
    $context = stream_context_create(['http'=>[
        'method'=>$method,'timeout'=>25,'ignore_errors'=>true,
        'header'=>"Content-Type: application/json\r\nConnection: close\r\n",
        'content'=>$payload
    ]]);
    $start = microtime(true);
    $body = file_get_contents(API.$path,false,$context);
    if ($body === false) throw new RuntimeException('Request failed: '.$path);
    return [(int)explode(' ',$http_response_header[0])[1],json_decode($body,true,512,JSON_THROW_ON_ERROR),microtime(true)-$start];
}
function payload(int $price): string {
    $body = '{"hotels":[';
    for ($i=1;$i<=50000;$i++) {
        $body .= ($i === 1 ? '' : ',') . json_encode([
            'id'=>sprintf('h-%07d',$i+1000000),'name'=>'Hotel '.$i,'city'=>'LDA',
            'price'=>(string)($price+$i%1000),'stars'=>$i%6,
            'address'=>str_repeat('A',165),'amenities'=>['wifi','parking','breakfast']
        ],JSON_THROW_ON_ERROR);
    }
    return $body.']}';
}
$payload = payload(2000);
echo 'Snapshot bytes: '.strlen($payload).PHP_EOL;
check(strlen($payload)<15000000,'Snapshot within 15 MB');
$r=call('POST','/import',$payload);
check($r[0]===200 && $r[1]['imported']===50000 && $r[1]['skipped']===0,'First import 50000 records in '.round($r[2],3).' s');
unset($payload);
$r=call('GET','/hotels?city=LDA&limit=100');
check($r[0]===200 && $r[1]['total']===50000 && count($r[1]['items'])===100,'Search all 50000 in '.round($r[2],3).' s');
$payload = payload(3000);
$browser=(new Browser())->withTimeout(20)->withRejectErrorResponse(false);
$start=microtime(true);
$import=$browser->post(API.'/import',['Content-Type'=>'application/json'],$payload);
$measurements=[];
$searches=[];
for ($i=0;$i<20;$i++) {
    $deferred = new \React\Promise\Deferred();
    $searches[] = $deferred->promise();
    Loop::addTimer($i * 0.035, function () use ($browser, &$measurements, $deferred) {
        $sent = microtime(true);
        $browser->get(API.'/hotels?city=LDA&limit=20')->then(function($r)use(&$measurements,$sent,$deferred){
            $body=json_decode((string)$r->getBody(),true,512,JSON_THROW_ON_ERROR);
            $prices=array_column($body['items']??[],'price_minor');
            $old=$prices!==[] && max($prices)<300000;
            $new=$prices!==[] && min($prices)>=300000;
            check($r->getStatusCode()===200 && $body['total']===50000 && count($prices)===20 && ($old || $new),'Concurrent search snapshot complete');
            $measurements[]=microtime(true)-$sent;
            $deferred->resolve(true);
        })->then(null, static fn($e)=>$deferred->reject($e));
    });
}
$results=null;$error=null;
all(array_merge([$import],$searches))->then(function($r)use(&$results){$results=$r;Loop::stop();},function($e)use(&$error){$error=$e;Loop::stop();});
Loop::run();
if($error)throw $error;
$r=$results[0];
check($r->getStatusCode()===200 && json_decode((string)$r->getBody(),true)['imported']===50000,'Repeated full import');
echo 'Concurrent search maximum seconds: '.round(max($measurements),3).PHP_EOL;
check(max($measurements)<3,'Concurrent search deadline');
$r=call('GET','/hotels?city=LDA&limit=1');
check($r[1]['items'][0]['price_minor']===300000,'New snapshot published');
check(call('GET','/health')[0]===200,'Health after repeated large import');
echo "ALL LOAD SMOKE CHECKS PASSED\n";
