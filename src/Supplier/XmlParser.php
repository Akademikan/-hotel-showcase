<?php
declare(strict_types=1);

namespace App\Supplier;

use App\Domain\Hotel;
use App\Validation\HotelValidator;
use InvalidArgumentException;
use stdClass;

final class XmlParser
{
    /** Returns null only for an explicit HOTEL_NOT_FOUND response. */
    public function parse(string $body, string $id, ?Hotel $previous, int $timestamp): ?Hotel
    {
        if (stripos($body, '<!DOCTYPE') !== false) {
            throw new InvalidArgumentException('DTD is not allowed');
        }
        $xml = simplexml_load_string($body, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if ($xml === false || $xml->getName() !== 'HotelResponse') {
            throw new InvalidArgumentException('Invalid supplier XML');
        }
        if (isset($xml->Error)) {
            if ((string) $xml->Error['code'] === 'HOTEL_NOT_FOUND') {
                return null;
            }
            throw new InvalidArgumentException('Unexpected supplier error');
        }
        if (!isset($xml->Hotel) || count($xml->Hotel) !== 1) {
            throw new InvalidArgumentException('Missing hotel');
        }
        $node = $xml->Hotel;
        if ((string) $node['id'] !== $id || !isset($node->Name, $node->Price)) {
            throw new InvalidArgumentException('Invalid supplier hotel');
        }
        $data = new stdClass();
        $data->id = $id;
        $data->city = (string) $node['city'];
        $data->name = (string) $node->Name;
        $data->price = (string) $node->Price;
        if (isset($node['stars'])) {
            $stars = (string) $node['stars'];
            if (!preg_match('/\A[0-5]\z/', $stars)) {
                throw new InvalidArgumentException('Invalid stars');
            }
            $data->stars = (int) $stars;
        } elseif ($previous?->stars !== null) {
            $data->stars = $previous->stars;
        }
        if (isset($node->Address)) {
            $data->address = (string) $node->Address;
        } elseif ($previous?->address !== null) {
            $data->address = $previous->address;
        }
        if (isset($node->Amenities)) {
            $data->amenities = [];
            foreach ($node->Amenities->Amenity as $amenity) {
                $data->amenities[] = (string) $amenity;
            }
        } elseif ($previous !== null) {
            $data->amenities = $previous->amenities;
        }
        return HotelValidator::supplier($data, $timestamp);
    }
}
