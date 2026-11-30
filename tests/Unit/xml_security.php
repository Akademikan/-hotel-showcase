<?php
declare(strict_types=1);

require '/app/vendor/autoload.php';

use App\Supplier\XmlParser;
use App\Validation\HotelValidator;
use App\Validation\SearchValidator;

function check(bool $ok,string $label): void {
    if(!$ok)throw new RuntimeException('FAIL: '.$label);
    echo "[PASS] $label\n";
}
$parser=new XmlParser();
$id='h-0000001';
$xml='<HotelResponse><Hotel id="'.$id.'" city="SVX"><Name>A &amp; B</Name><Price>1.01</Price></Hotel></HotelResponse>';
$h=$parser->parse($xml,$id,null,time());
check($h->name==='A & B' && $h->priceMinor===101,'Valid escaped XML');
foreach ([
    'DOCTYPE/XXE'=>'<!DOCTYPE HotelResponse [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><HotelResponse><Hotel id="'.$id.'" city="SVX"><Name>&xxe;</Name><Price>1</Price></Hotel></HotelResponse>',
    'malformed XML'=>'<HotelResponse><Hotel>',
    'HTML gateway'=>'<html>bad gateway</html>',
    'wrong ID'=>str_replace($id,'h-0000002',$xml),
    'negative price'=>str_replace('1.01','-1',$xml),
    'unexpected supplier error'=>'<HotelResponse><Error code="UNKNOWN">Error</Error></HotelResponse>'
] as $label=>$bad) {
    $rejected=false;
    try{$parser->parse($bad,$id,null,time());}catch(InvalidArgumentException $e){$rejected=true;}
    check($rejected,'Reject '.$label);
}
check($parser->parse('<HotelResponse><Error code="HOTEL_NOT_FOUND">No hotel</Error></HotelResponse>',$id,null,time())===null,'Explicit not found');
foreach (["SVX' OR 1=1 --",['SVX']] as $city) {
    $rejected=false;
    try{SearchValidator::parse(['city'=>$city]);}catch(InvalidArgumentException $e){$rejected=true;}
    check($rejected,'Reject invalid city query');
}
check(!HotelValidator::isSupplierId("h-0000001\n") && !HotelValidator::isContractId("c-1\n"),'ID validation rejects trailing newline');
echo "ALL SECURITY SMOKE CHECKS PASSED\n";
