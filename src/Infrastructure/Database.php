<?php
declare(strict_types=1);

namespace App\Infrastructure;

use PDO;

final class Database
{
    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_STRINGIFY_FETCHES => false
        ]);

        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec('PRAGMA temp_store = MEMORY');

        $this->initialize();
    }

    private function initialize(): void
    {
        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS hotels (
                id TEXT PRIMARY KEY NOT NULL,
                name TEXT NOT NULL,
                city TEXT NOT NULL,
                stars INTEGER CHECK (stars BETWEEN 0 AND 5),
                address TEXT,
                price_minor INTEGER NOT NULL
                    CHECK (price_minor > 0),
                amenities TEXT NOT NULL DEFAULT '[]',
                source TEXT NOT NULL
                    CHECK (source IN ('supplier', 'contract')),
                price_updated_at INTEGER
            )
        ");

        $this->pdo->exec("
            CREATE INDEX IF NOT EXISTS idx_hotels_search
            ON hotels (city, price_minor, id)
        ");

        $this->pdo->exec("
            CREATE INDEX IF NOT EXISTS idx_hotels_source
            ON hotels (source)
        ");

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS supplier_hidden (
                id TEXT PRIMARY KEY NOT NULL
            )
        ");
    }

    public function connection(): PDO
    {
        return $this->pdo;
    }
}