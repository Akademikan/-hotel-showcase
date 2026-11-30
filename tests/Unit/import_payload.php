<?php
declare(strict_types=1);

require '/app/vendor/autoload.php';

use App\Validation\ImportPayload;

function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo "[PASS] $label\n";
}
foreach (['', '{}', '[]', '{"hotels":{}}', '{"hotels":[{}],}', '{"hotels":[{"x":1},]}', '{"hotels":[]}x', '{"hotels":[],"hotels":null}'] as $bad) {
    $rejected = false;
    try { new ImportPayload($bad); } catch (InvalidArgumentException $e) { $rejected = true; }
    check($rejected, 'Reject invalid envelope: ' . $bad);
}
$raw = ' {"before":{"hotels":[9],"str":"} [ \\""}, "h\\u006ftels": [null, 23, [], {"name":"a\\\\b\\"c[{}]", "amenities":["a,b","x"]}], "after":[true,false]} ';
$expected = json_decode($raw);
$result = iterator_to_array((new ImportPayload($raw))->records(), false);
check(count($result) === 4 && $result[0] === null && $result[1] === null && $result[2] === null, 'Skip non-object records');
check($result[3] == $expected->hotels[3], 'Escaped keys, strings and nested values');
$duplicate = iterator_to_array((new ImportPayload('{"hotels":[{"id":"first"}],"hotels":[{"id":"last"}]}'))->records());
check(count($duplicate) === 1 && $duplicate[0]->id === 'last', 'Last duplicate envelope key wins');
check(iterator_to_array((new ImportPayload('{"hotels": [  ]}'))->records()) === [], 'Empty valid array');
$large = '[' . str_repeat('"a\\\\b",', 10000) . '"end"]';
$object = ImportPayload::decodeObject('{"name":"Hotel","city":"SVX","price_minor":1,"amenities":'.$large.'}');
check($object->amenities instanceof \App\Domain\RawAmenities && $object->amenities->json === $large, 'Large escaped string array retained');
$bad = '[' . str_repeat('"a",', 24000) . '123]';
$object = ImportPayload::decodeObject('{"name":"Hotel","city":"SVX","price_minor":1,"amenities":'.$bad.'}');
check($object->amenities === null, 'Large array with non-string element rejected');
echo "ALL IMPORT PAYLOAD TESTS PASSED\n";
