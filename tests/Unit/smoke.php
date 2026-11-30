<?php
declare(strict_types=1);

require '/app/vendor/autoload.php';

use App\Domain\Money;
use App\Infrastructure\Database;
use App\Repository\HotelRepository;
use App\Validation\HotelValidator;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }

    echo "[PASS] $message" . PHP_EOL;
}

check(Money::toMinor('5400.55') === 540055, 'Money conversion');
check(Money::toMinor('5400.5') === 540050, 'One decimal digit');
check(Money::toMinor('5400') === 540000, 'Integer rubles');
check(Money::toMinor('0.01') === 1, 'Minimum price');
check(Money::toRubles(540055) === '5400.55', 'Reverse conversion');

foreach (['0', '-1', '12.345', 'abc'] as $invalid) {
    $rejected = false;

    try {
        Money::toMinor($invalid);
    } catch (InvalidArgumentException $e) {
        $rejected = true;
    }

    check($rejected, 'Reject invalid price: ' . $invalid);
}

$database = new Database();
$repository = new HotelRepository($database->connection());

check($repository->count() === 0, 'Empty database');

$data = json_decode('{
    "id": "h-0000123",
    "name": "Test Hotel",
    "city": "SVX",
    "price": "5400.55",
    "stars": 4,
    "amenities": ["wifi", "parking"]
}');

$hotel = HotelValidator::supplier($data);

$repository->save($hotel);

check($repository->count() === 1, 'Insert hotel');

$saved = $repository->find('h-0000123');

check($saved !== null, 'Find hotel');
check($saved->priceMinor === 540055, 'Stored price');
check($saved->stars === 4, 'Stored stars');
check($saved->address === null, 'Optional address');
check($saved->amenities === ['wifi', 'parking'], 'Amenities');

$data->price = '6000';

$repository->save(
    HotelValidator::supplier($data)
);

check($repository->count() === 1, 'No duplicates');
check(
    $repository->find('h-0000123')->priceMinor === 600000,
    'Update hotel price'
);

$contract = HotelValidator::contract(
    'c-17',
    json_decode('{
        "name": "Contract Hotel",
        "city": "SVX",
        "price_minor": 450000
    }')
);

$repository->save($contract);

check($repository->count() === 2, 'Contract hotel inserted');
check(
    $repository->find('c-17')->source === 'contract',
    'Contract hotel source'
);

$data->stars = "4";
$rejected = false;

try {
    HotelValidator::supplier($data);
} catch (InvalidArgumentException $e) {
    $rejected = true;
}

check($rejected, 'Reject stars as string');

echo PHP_EOL . 'ALL TESTS PASSED' . PHP_EOL;