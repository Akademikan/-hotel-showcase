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
    $result=null;$error=null;
    all($promises)->then(
        function($r)use(&$result){$result=$r;Loop::stop();},
        function($e)use(&$error){$error=$e;Loop::stop();}
    );
    if($result===null && $error===null)Loop::run();
    if($error!==null)throw $error;
    return $result;
}
function body($r): array {return json_decode((string)$r->getBody(),true,512,JSON_THROW_ON_ERROR);}
function get(Browser $b,string $url){return waitAll([$b->get($url)])[0];}
function post(Browser $b,string $path,array $data){return waitAll([$b->post(API.$path,['Content-Type'=>'application/json'],json_encode($data,JSON_THROW_ON_ERROR))])[0];}

$b=(new Browser())->withTimeout(5)->withRejectErrorResponse(false);
check(post($b,'/supplier/source',['url'=>SUPPLIER])->getStatusCode()===200,'Set source');
$id='h-9000001';
$r=get($b,API.'/hotels/'.$id);
check($r->getHeaderLine('X-Source')==='SUPPLIER' && body($r)['price_minor']===540055,'Initial supplier price');
$cachedAt=microtime(true);
get($b,SUPPLIER.'/set?id='.$id.'&mode=price2');
$r=get($b,API.'/hotels/'.$id);
check($r->getHeaderLine('X-Source')==='LOCAL' && body($r)['price_minor']===540055,'Fresh cache avoids supplier');

$raceId='h-9000002';
get($b,SUPPLIER.'/set?id='.$raceId.'&mode=slow');
$old=$b->get(API.'/hotels/'.$raceId);
$next=new Deferred();
Loop::addTimer(0.1,function()use($b,$next,$raceId){
    $b->post(API.'/supplier/source',['Content-Type'=>'application/json'],json_encode(['url'=>SUPPLIER.'/alternate']))
        ->then(function($r)use($b,$raceId){
            if($r->getStatusCode()!==200)throw new RuntimeException('Source change failed');
            return $b->get(API.'/hotels/'.$raceId);
        })->then(static fn($r)=>$next->resolve($r),static fn($e)=>$next->reject($e));
});
[$first,$second]=waitAll([$old,$next->promise()]);
check($second->getStatusCode()===200 && body($second)['price_minor']===680025,'New source used during old request');
$r=get($b,API.'/hotels/'.$raceId);
check(body($r)['price_minor']===680025,'Old source cannot overwrite newer response');

post($b,'/supplier/source',['url'=>SUPPLIER]);
$remaining=max(0,56-(microtime(true)-$cachedAt));
echo "Waiting for real TTL: ".round($remaining,2)." s\n";
usleep((int)ceil($remaining*1000000));
$r=get($b,API.'/hotels/'.$id);
$age=microtime(true)-$cachedAt;
check($age<=60 && $r->getHeaderLine('X-Source')==='SUPPLIER' && body($r)['price_minor']===680025,'Real TTL refresh after '.round($age,3).' s');
check(body(get($b,SUPPLIER.'/calls?id='.$id))['calls']===2,'Exactly two supplier calls across TTL');
check(get($b,API.'/health')->getStatusCode()===200,'Health after real TTL test');
echo "ALL REAL TTL CHECKS PASSED\n";
