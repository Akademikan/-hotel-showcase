<?php
declare(strict_types=1);

// Verify the previously failing 14.7 MB single-record case without
// materializing the huge response array in the test client either.
const API = 'http://hotels-test-api:8000';
function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo "[PASS] $label\n";
}
function call(string $method, string $path, string $payload = ''): array {
    $context = stream_context_create(['http' => [
        'method' => $method, 'timeout' => 25, 'ignore_errors' => true,
        'header' => "Content-Type: application/json\r\nConnection: close\r\n",
        'content' => $payload
    ]]);
    $start = microtime(true);
    $response = file_get_contents(API . $path, false, $context);
    if ($response === false) throw new RuntimeException('No HTTP response');
    return [(int) explode(' ', $http_response_header[0])[1], $response, microtime(true)-$start];
}
$amenities = '[' . str_repeat('"",', 4900000) . '""]';
$payload = '{"hotels":[{"id":"h-9999999","name":"Large","city":"BIG","price":"1","amenities":' . $amenities . '}]}';
check(strlen($payload)<15000000, 'Large single record within 15 MB');
$r=call('POST','/import',$payload);
check($r[0]===200 && json_decode($r[1],true)['imported']===1,'Extreme record imported in '.round($r[2],3).' s');
unset($payload,$r);
$r=call('GET','/hotels/h-9999999');
check($r[0]===200 && json_validate($r[1]) && str_contains($r[1],$amenities) && $r[2]<3,'Extreme card preserves all amenities in '.round($r[2],3).' s');
unset($r);
$r=call('GET','/hotels?city=BIG&limit=1');
check($r[0]===200 && json_validate($r[1]) && str_contains($r[1],$amenities) && $r[2]<3,'Extreme search preserves all amenities in '.round($r[2],3).' s');
unset($r);
check(call('DELETE','/hotels/h-9999999')[0]===200,'Delete extreme supplier record');
$payload='{"name":"Large contract","city":"BIG","price_minor":100,"amenities":'.$amenities.'}';
$r=call('PUT','/hotels/c-9999999',$payload);
check($r[0]===200 && json_validate($r[1]) && str_contains($r[1],$amenities),'Extreme contract record accepted');
unset($r,$payload);
$r=call('GET','/hotels/c-9999999');
check($r[0]===200 && json_validate($r[1]) && str_contains($r[1],$amenities) && $r[2]<3,'Extreme contract card preserves amenities');
unset($r,$amenities);
check(call('GET','/health')[0]===200,'Health after extreme records');
echo "ALL LARGE RECORD CHECKS PASSED\n";
