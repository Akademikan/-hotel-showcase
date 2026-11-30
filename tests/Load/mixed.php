<?php
declare(strict_types=1);

require '/app/vendor/autoload.php';

use React\EventLoop\Loop;
use React\Http\Browser;
use React\Promise\Deferred;
use function React\Promise\all;

const API = 'http://hotels-test-api:8000';
const SUPPLIER = 'http://hotels-test-supplier:9000';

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
function check(bool $ok,string $label): void {
    if(!$ok)throw new RuntimeException('FAIL: '.$label);
    echo "[PASS] $label\n";
}
function payload(string $price): string {
    $body='{"hotels":[';
    $amenities=array_fill(0,40,'a');
    for($i=1;$i<=50000;$i++){
        $body.=($i===1?'':',').json_encode(['id'=>sprintf('h-%07d',$i+4000000),'name'=>'Hotel '.$i,'city'=>'MIX',
            'price'=>$price,'stars'=>$i%6,'address'=>str_repeat('A',12),'amenities'=>$amenities],JSON_THROW_ON_ERROR);
    }
    return $body.']}';
}

$b=(new Browser())->withTimeout(12)->withRejectErrorResponse(false);
$source=waitAll([$b->post(API.'/supplier/source',['Content-Type'=>'application/json'],json_encode(['url'=>SUPPLIER]))])[0];
check($source->getStatusCode()===200,'Set source');
$ids=[];$setup=[];
for($i=0;$i<30;$i++){
    $id=sprintf('h-%07d',5000000+$i);
    $ids[]=$id;$setup[]=$b->get(SUPPLIER.'/set?id='.$id.'&mode=hang');
}
waitAll($setup);
$bodyA=payload('4000');
$bodyB=payload('5000');
$jobs=[];$latencies=[];$statuses=[];
foreach($ids as $id){
    $sent=microtime(true);
    $jobs[]=$b->get(API.'/hotels/'.$id)->then(function($r)use(&$latencies,&$statuses,$sent){
        $latencies[]=microtime(true)-$sent;
        $statuses[]=$r->getStatusCode();
    });
}
$importResults=[];
foreach([$bodyA,$bodyB] as $i=>$payload){
    $d=new Deferred();$jobs[]=$d->promise();
    Loop::addTimer(1.05+0.02*$i,function()use($b,$d,$payload,&$importResults){
        $b->post(API.'/import',['Content-Type'=>'application/json'],$payload)->then(function($r)use($d,&$importResults){
            $importResults[]=$r->getStatusCode()===200 && body($r)['imported']===50000;
            $d->resolve(true);
        })->then(null,static fn($e)=>$d->reject($e));
    });
}
unset($bodyA,$bodyB);
waitAll($jobs);
check(count($importResults)===2 && !in_array(false,$importResults,true),'Both imports complete');
echo 'Mixed card max seconds: '.round(max($latencies),3).PHP_EOL;
echo 'Mixed status counts: '.json_encode(array_count_values($statuses)).PHP_EOL;
check(count($statuses)===30 && max($latencies)<3,'Mixed supplier timeout and import deadline');
check(count(array_filter($statuses,static fn($s)=>$s===503))===30,'Unknown hotels during unavailable supplier return 503');
check(waitAll([$b->get(API.'/health')])[0]->getStatusCode()===200,'Health after mixed stress');
echo "ALL MIXED CHECKS PASSED\n";
