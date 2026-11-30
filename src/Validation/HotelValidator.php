<?php
declare(strict_types=1);

namespace App\Validation;

use App\Domain\Hotel;
use App\Domain\Money;
use App\Domain\RawAmenities;
use InvalidArgumentException;
use stdClass;

final class HotelValidator
{
    public static function isSupplierId(string $id): bool
    {
        return preg_match('/\Ah-[0-9]{7}\z/', $id) === 1;
    }

    public static function isContractId(string $id): bool
    {
        return preg_match('/\Ac-[0-9]{1,12}\z/', $id) === 1;
    }

    public static function isCity(mixed $city): bool
    {
        return is_string($city)
            && preg_match('/\A[A-Z]{3}\z/', $city) === 1;
    }

    public static function supplier(
        mixed $data,
        ?int $timestamp = null
    ): Hotel {
        if (!$data instanceof stdClass) {
            throw new InvalidArgumentException(
                'Hotel must be an object'
            );
        }

        if (
            !isset($data->id)
            || !is_string($data->id)
            || !self::isSupplierId($data->id)
        ) {
            throw new InvalidArgumentException('Invalid id');
        }

        self::validateCommon($data, false);

        if (
            !isset($data->price)
            || !is_string($data->price)
        ) {
            throw new InvalidArgumentException(
                'Price must be a string'
            );
        }

        return new Hotel(
            $data->id,
            $data->name,
            $data->city,
            $data->stars ?? null,
            $data->address ?? null,
            Money::toMinor($data->price),
            $data->amenities ?? [],
            'supplier',
            $timestamp ?? time()
        );
    }

    public static function contract(
        string $id,
        mixed $data
    ): Hotel {
        if (!self::isContractId($id)) {
            throw new InvalidArgumentException('Invalid id');
        }

        if (!$data instanceof stdClass) {
            throw new InvalidArgumentException(
                'Hotel must be an object'
            );
        }

        self::validateCommon($data, true);

        if (
            !isset($data->price_minor)
            || !is_int($data->price_minor)
            || $data->price_minor < 1
            || $data->price_minor > 100000000
        ) {
            throw new InvalidArgumentException(
                'Invalid price_minor'
            );
        }

        return new Hotel(
            $id,
            $data->name,
            $data->city,
            $data->stars ?? null,
            $data->address ?? null,
            $data->price_minor,
            $data->amenities ?? [],
            'contract'
        );
    }

    private static function validateCommon(
        stdClass $data,
        bool $contract
    ): void {
        if (
            !isset($data->name)
            || !is_string($data->name)
            || $data->name === ''
        ) {
            throw new InvalidArgumentException('Invalid name');
        }

        if (
            $contract
            && !preg_match('/\A.{1,200}\z/us', $data->name)
        ) {
            throw new InvalidArgumentException(
                'Name is too long'
            );
        }

        if (!self::isCity($data->city ?? null)) {
            throw new InvalidArgumentException('Invalid city');
        }

        if (property_exists($data, 'stars')) {
            if (
                !is_int($data->stars)
                || $data->stars < 0
                || $data->stars > 5
            ) {
                throw new InvalidArgumentException(
                    'Invalid stars'
                );
            }
        }

        if (property_exists($data, 'address')) {
            if (!is_string($data->address)) {
                throw new InvalidArgumentException(
                    'Invalid address'
                );
            }

            if (
                $contract
                && !preg_match(
                    '/\A.{0,500}\z/us',
                    $data->address
                )
            ) {
                throw new InvalidArgumentException(
                    'Address is too long'
                );
            }
        }

        if (property_exists($data, 'amenities') && !$data->amenities instanceof RawAmenities) {
            if (
                !is_array($data->amenities)
                || !array_is_list($data->amenities)
            ) {
                throw new InvalidArgumentException(
                    'Invalid amenities'
                );
            }

            foreach ($data->amenities as $amenity) {
                if (!is_string($amenity)) {
                    throw new InvalidArgumentException(
                        'Amenity must be a string'
                    );
                }
            }
        }
    }
}