<?php
declare(strict_types=1);

namespace App\Infrastructure;

use App\Repository\HotelRepository;

final class Stats
{
    private int $servedLocal = 0;
    private int $servedFromSupplier = 0;
    private int $supplierRequests = 0;

    public function incrementLocal(): void
    {
        $this->servedLocal++;
    }

    public function incrementFromSupplier(): void
    {
        $this->servedFromSupplier++;
    }

    public function incrementSupplierRequests(): void
    {
        $this->supplierRequests++;
    }

    public function snapshot(HotelRepository $repository): array
    {
        return [
            'served_local' => $this->servedLocal,
            'served_from_supplier' => $this->servedFromSupplier,
            'supplier_requests' => $this->supplierRequests,
            'hotels' => $repository->count()
        ];
    }
}