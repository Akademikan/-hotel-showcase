<?php
declare(strict_types=1);

namespace App\Validation;

use InvalidArgumentException;

final class SearchValidator
{
    private static function integer(array $query, string $key, int $min, int $max, ?int $default = null, bool $saturate = false): ?int
    {
        if (!array_key_exists($key, $query)) {
            return $default;
        }
        $value = $query[$key];
        if (!is_string($value) || !preg_match('/\A[0-9]+\z/', $value)) {
            throw new InvalidArgumentException('Invalid ' . $key);
        }
        $digits = ltrim($value, '0') ?: '0';
        $upper = (string) $max;
        if (strlen($digits) > strlen($upper) || (strlen($digits) === strlen($upper) && strcmp($digits, $upper) > 0)) {
            if ($saturate) {
                return $max;
            }
            throw new InvalidArgumentException('Invalid ' . $key);
        }
        $number = (int) $digits;
        if ($number < $min) {
            throw new InvalidArgumentException('Invalid ' . $key);
        }
        return $number;
    }

    public static function parse(array $query): array
    {
        if (!HotelValidator::isCity($query['city'] ?? null)) {
            throw new InvalidArgumentException('Invalid city');
        }
        return [
            $query['city'],
            self::integer($query, 'max_price', 1, PHP_INT_MAX, null, true),
            self::integer($query, 'stars_min', 0, 5),
            self::integer($query, 'limit', 1, 100, 20),
            self::integer($query, 'offset', 0, PHP_INT_MAX, 0, true)
        ];
    }
}
