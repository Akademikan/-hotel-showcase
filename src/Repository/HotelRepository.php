<?php
declare(strict_types=1);

namespace App\Repository;

use App\Domain\Hotel;
use App\Domain\RawAmenities;
use App\Validation\HotelValidator;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use Throwable;

final class HotelRepository
{
    private PDOStatement $upsert;
    private PDOStatement $stageUpsert;

    private const COLUMNS = 'id, name, city, stars, address, price_minor, amenities, source, price_updated_at';
    private const UPDATE = 'name = excluded.name, city = excluded.city,
        stars = excluded.stars, address = excluded.address,
        price_minor = excluded.price_minor, amenities = excluded.amenities,
        source = excluded.source, price_updated_at = excluded.price_updated_at';

    public function __construct(private readonly PDO $pdo)
    {
        $pdo->exec("CREATE TEMP TABLE import_stage (
            id TEXT PRIMARY KEY NOT NULL, name TEXT NOT NULL, city TEXT NOT NULL,
            stars INTEGER, address TEXT, price_minor INTEGER NOT NULL,
            amenities TEXT NOT NULL, source TEXT NOT NULL, price_updated_at INTEGER
        )");
        $values = ':id, :name, :city, :stars, :address, :price_minor, :amenities, :source, :price_updated_at';
        $this->upsert = $pdo->prepare('INSERT INTO hotels (' . self::COLUMNS . ') VALUES (' .
            $values . ') ON CONFLICT(id) DO UPDATE SET ' . self::UPDATE);
        $this->stageUpsert = $pdo->prepare('INSERT INTO import_stage (' . self::COLUMNS . ') VALUES (' .
            $values . ') ON CONFLICT(id) DO UPDATE SET ' . self::UPDATE);
    }

    private function persist(PDOStatement $stmt, Hotel $hotel): void
    {
        $stmt->execute([
            'id' => $hotel->id,
            'name' => $hotel->name,
            'city' => $hotel->city,
            'stars' => $hotel->stars,
            'address' => $hotel->address,
            'price_minor' => $hotel->priceMinor,
            'amenities' => $hotel->amenities instanceof RawAmenities
                ? $hotel->amenities->json
                : json_encode($hotel->amenities, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'source' => $hotel->source,
            'price_updated_at' => $hotel->priceUpdatedAt
        ]);
    }

    public function save(Hotel $hotel): void
    {
        $this->persist($this->upsert, $hotel);
    }

    private function hydrate(array $row): Hotel
    {
        return new Hotel(
            $row['id'], $row['name'], $row['city'], $row['stars'],
            $row['address'], $row['price_minor'],
            strlen($row['amenities']) > 65536
                ? RawAmenities::stored($row['amenities'])
                : json_decode($row['amenities'], true, 512, JSON_THROW_ON_ERROR),
            $row['source'], $row['price_updated_at']
        );
    }

    public function find(string $id): ?Hotel
    {
        $stmt = $this->pdo->prepare('SELECT * FROM hotels WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? null : $this->hydrate($row);
    }

    public function count(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM hotels')->fetchColumn();
    }

    // Only the import service owns the staging table. No transaction spans
    // an event-loop yield; regular reads/writes operate on hotels as usual.
    public function clearStage(): void
    {
        $this->pdo->exec('DELETE FROM import_stage');
    }

    public function stageRecords(iterable $records, int $timestamp): int
    {
        $skipped = 0;
        $this->pdo->beginTransaction();
        try {
            foreach ($records as $record) {
                try {
                    $hotel = HotelValidator::supplier($record, $timestamp);
                } catch (InvalidArgumentException $e) {
                    ++$skipped;
                    continue;
                }
                $this->persist($this->stageUpsert, $hotel);
            }
            $this->pdo->commit();
            return $skipped;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function publishStage(int $skipped): array
    {
        $this->pdo->beginTransaction();
        try {
            $imported = (int) $this->pdo->query('SELECT COUNT(*) FROM import_stage')->fetchColumn();
            $dropped = $this->pdo->exec("
                DELETE FROM hotels WHERE source = 'supplier'
                AND id NOT IN (SELECT id FROM import_stage)
            ");
            $this->pdo->exec('INSERT INTO hotels (' . self::COLUMNS . ') SELECT ' .
                self::COLUMNS . ' FROM import_stage WHERE 1 ON CONFLICT(id) DO UPDATE SET ' . self::UPDATE);
            $this->pdo->exec('DELETE FROM supplier_hidden WHERE id IN (SELECT id FROM import_stage)');
            $this->pdo->exec('DELETE FROM import_stage');
            $this->pdo->commit();
            return ['imported' => $imported, 'skipped' => $skipped, 'dropped' => $dropped];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    // Synchronous entry point for focused repository tests.
    public function replaceSupplier(iterable $records, int $timestamp): array
    {
        $this->clearStage();
        try {
            return $this->publishStage($this->stageRecords($records, $timestamp));
        } finally {
            $this->clearStage();
        }
    }

    public function forgetSupplier(string $id): void
    {
        $stmt = $this->pdo->prepare("DELETE FROM hotels WHERE id = ? AND source = 'supplier'");
        $stmt->execute([$id]);
    }

    public function isHidden(string $id): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM supplier_hidden WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetchColumn() !== false;
    }

    public function delete(string $id): bool
    {
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('DELETE FROM hotels WHERE id = ?');
            $stmt->execute([$id]);
            $deleted = $stmt->rowCount() > 0;
            if ($deleted && HotelValidator::isSupplierId($id)) {
                $stmt = $this->pdo->prepare('INSERT OR IGNORE INTO supplier_hidden (id) VALUES (?)');
                $stmt->execute([$id]);
            }
            $this->pdo->commit();
            return $deleted;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function search(
        string $city, ?int $maxPrice, ?int $starsMin, int $limit, int $offset, bool $encoded = false
    ): array {
        $where = 'city = :city';
        $params = ['city' => $city];
        if ($maxPrice !== null) {
            $where .= ' AND price_minor <= :max_price';
            $params['max_price'] = $maxPrice;
        }
        if ($starsMin !== null && $starsMin > 0) {
            $where .= ' AND stars >= :stars_min';
            $params['stars_min'] = $starsMin;
        }
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM hotels WHERE ' . $where);
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        if ($offset >= $total) {
            return ['total' => $total, 'items' => []];
        }
        $stmt = $this->pdo->prepare(
            'SELECT * FROM hotels WHERE ' . $where .
            ' ORDER BY price_minor ASC, id ASC LIMIT :limit OFFSET :offset'
        );
        foreach ($params as $key => $value) {
            $stmt->bindValue(':' . $key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $items = [];
        while ($row = $stmt->fetch()) {
            $hotel = $this->hydrate($row);
            $items[] = $encoded ? $hotel->toJson() : $hotel->toArray();
        }
        return ['total' => $total, 'items' => $items];
    }
}
