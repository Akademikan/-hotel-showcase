<?php
declare(strict_types=1);

namespace App\Validation;

use Generator;
use App\Domain\RawAmenities;
use stdClass;
use InvalidArgumentException;

/**
 * Validate the entire JSON before changing the database, then decode records
 * individually. The scanner only locates values in already validated JSON.
 */
final class ImportPayload
{
    private int $start;
    private int $end;

    public function __construct(private readonly string $json, bool $singleObject = false)
    {
        if (!json_validate($json, 512)) {
            throw new InvalidArgumentException('Invalid JSON');
        }
        $i = $this->whitespace(0);
        if (($json[$i] ?? '') !== '{') {
            throw new InvalidArgumentException('Expected JSON object');
        }
        if ($singleObject) {
            $this->start = $i;
            $this->end = $this->valueEnd($i);
            return;
        }
        $i = $this->whitespace($i + 1);
        $start = null;
        $end = null;
        while ($json[$i] !== '}') {
            $keyEnd = $this->stringEnd($i);
            $key = json_decode(substr($json, $i, $keyEnd - $i), false, 512, JSON_THROW_ON_ERROR);
            $i = $this->whitespace($this->whitespace($keyEnd) + 1);
            $valueEnd = $this->valueEnd($i);
            if ($key === 'hotels') {
                $start = $json[$i] === '[' ? $i + 1 : null;
                $end = $valueEnd - 1;
            }
            $i = $this->whitespace($valueEnd);
            if ($json[$i] === '}') {
                break;
            }
            $i = $this->whitespace($i + 1);
        }
        if ($start === null || $end === null) {
            throw new InvalidArgumentException('hotels must be an array');
        }
        $this->start = $start;
        $this->end = $end;
    }

    public static function decodeObject(string $json): stdClass
    {
        $payload = new self($json, true);
        return $payload->record($payload->start, $payload->end);
    }

    public function records(): Generator
    {
        $i = $this->whitespace($this->start);
        while ($i < $this->end) {
            $end = $this->valueEnd($i);
            // Non-objects cannot be valid hotel records. No need to allocate them.
            yield $this->json[$i] === '{'
                ? $this->record($i, $end)
                : null;
            $i = $this->whitespace($end);
            if ($i < $this->end) {
                $i = $this->whitespace($i + 1);
            }
        }
    }

    private function record(int $start, int $end): stdClass
    {
        if ($end - $start <= 65536) {
            return json_decode(substr($this->json, $start, $end - $start), false, 512, JSON_THROW_ON_ERROR);
        }

        // Decode only the known scalar fields. Huge arrays must never be
        // materialized as millions of individual PHP values.
        $record = new stdClass();
        $i = $this->whitespace($start + 1);
        while ($i < $end - 1) {
            $keyEnd = $this->stringEnd($i);
            $key = json_decode(substr($this->json, $i, $keyEnd - $i), false, 512, JSON_THROW_ON_ERROR);
            $i = $this->whitespace($this->whitespace($keyEnd) + 1);
            $valueEnd = $this->valueEnd($i);
            $type = $this->json[$i];
            if (in_array($key, ['id', 'name', 'city', 'stars', 'address', 'price', 'price_minor', 'amenities', 'url'], true)) {
                if ($key === 'amenities' && $type === '[' && $valueEnd - $i > 65536) {
                    try {
                        $record->$key = RawAmenities::parse(substr($this->json, $i, $valueEnd - $i));
                    } catch (InvalidArgumentException $e) {
                        $record->$key = null;
                    }
                } elseif ($valueEnd - $i > 65536 && ($type === '[' || $type === '{')) {
                    $record->$key = null;
                } else {
                    $record->$key = json_decode(substr($this->json, $i, $valueEnd - $i), false, 512, JSON_THROW_ON_ERROR);
                }
            }
            $i = $this->whitespace($valueEnd);
            if ($this->json[$i] === '}') {
                break;
            }
            $i = $this->whitespace($i + 1);
        }
        return $record;
    }

    private function whitespace(int $i): int
    {
        return $i + strspn($this->json, " \t\r\n", $i);
    }

    private function stringEnd(int $i): int
    {
        ++$i;
        while (true) {
            $i += strcspn($this->json, "\"\\", $i);
            if ($this->json[$i] === '"') {
                return $i + 1;
            }
            $i += 2; // JSON escape: skip the escaped byte.
        }
    }

    private function valueEnd(int $i): int
    {
        $c = $this->json[$i];
        if ($c === '"') {
            return $this->stringEnd($i);
        }
        if ($c !== '[' && $c !== '{') {
            return $i + strcspn($this->json, ",]} \t\r\n", $i);
        }
        $depth = 1;
        ++$i;
        while ($depth > 0) {
            $i += strcspn($this->json, "\"[]{}", $i);
            $c = $this->json[$i];
            if ($c === '"') {
                $i = $this->stringEnd($i);
                continue;
            }
            if ($c === '[' || $c === '{') {
                ++$depth;
            } else {
                --$depth;
            }
            ++$i;
        }
        return $i;
    }
}
