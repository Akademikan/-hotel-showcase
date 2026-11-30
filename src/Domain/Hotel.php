<?php
declare(strict_types=1);

namespace App\Domain;

final readonly class Hotel
{
    public function __construct(
        public string $id,
        public string $name,
        public string $city,
        public ?int $stars,
        public ?string $address,
        public int $priceMinor,
        public array|RawAmenities $amenities,
        public string $source,
        public ?int $priceUpdatedAt = null
    ) {
    }

    public function toJson(): string
    {
        if (!$this->amenities instanceof RawAmenities) {
            return json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        $fields = [
            'id' => $this->id,
            'name' => $this->name,
            'city' => $this->city,
            'stars' => $this->stars,
            'address' => $this->address,
            'price_minor' => $this->priceMinor,
            'source' => $this->source
        ];
        return substr(json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 0, -1)
            . ',"amenities":' . $this->amenities->json . '}';
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'city' => $this->city,
            'stars' => $this->stars,
            'address' => $this->address,
            'price_minor' => $this->priceMinor,
            'amenities' => $this->amenities instanceof RawAmenities
                ? json_decode($this->amenities->json, true, 512, JSON_THROW_ON_ERROR)
                : $this->amenities,
            'source' => $this->source
        ];
    }
}