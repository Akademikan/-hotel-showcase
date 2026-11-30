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
        public array $amenities,
        public string $source,
        public ?int $priceUpdatedAt = null
    ) {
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
            'amenities' => $this->amenities,
            'source' => $this->source
        ];
    }
}