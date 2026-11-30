<?php
declare(strict_types=1);

namespace App\Domain;

use InvalidArgumentException;

final class Money
{
    public static function toMinor(string $price): int
    {
        if (!preg_match(
            '/\A[0-9]+(?:\.[0-9]{1,2})?\z/',
            $price
        )) {
            throw new InvalidArgumentException(
                'Invalid price format'
            );
        }

        $parts = explode('.', $price, 2);

        $rubles = $parts[0];

        $kopecks = str_pad(
            $parts[1] ?? '',
            2,
            '0',
            STR_PAD_RIGHT
        );

        $minor = ltrim($rubles . $kopecks, '0');

        if ($minor === '') {
            throw new InvalidArgumentException(
                'Price must be positive'
            );
        }

        $max = (string) PHP_INT_MAX;

        if (
            strlen($minor) > strlen($max)
            || (
                strlen($minor) === strlen($max)
                && strcmp($minor, $max) > 0
            )
        ) {
            throw new InvalidArgumentException(
                'Price exceeds integer range'
            );
        }

        return (int) $minor;
    }

    public static function toRubles(int $minor): string
    {
        if ($minor < 1) {
            throw new InvalidArgumentException(
                'Price must be positive'
            );
        }

        return intdiv($minor, 100)
            . '.'
            . str_pad(
                (string) ($minor % 100),
                2,
                '0',
                STR_PAD_LEFT
            );
    }
}