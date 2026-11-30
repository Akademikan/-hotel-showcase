<?php
declare(strict_types=1);

namespace App\Validation;

use Generator;
use InvalidArgumentException;

/**
 * Validate the entire JSON before changing the database, then decode records
 * individually. The scanner only locates values in already validated JSON.
 */
final class ImportPayload
{
    private int $start;
    private int $end;

    public function __construct(private readonly string $json)
    {
        if (!json_validate($json, 512)) {
            throw new InvalidArgumentException('Invalid JSON');
        }
        $i = $this->whitespace(0);
        if (($json[$i] ?? '') !== '{') {
            throw new InvalidArgumentException('Expected JSON object');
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

    public function records(): Generator
    {
        $i = $this->whitespace($this->start);
        while ($i < $this->end) {
            $end = $this->valueEnd($i);
            // Non-objects cannot be valid hotel records. No need to allocate them.
            yield $this->json[$i] === '{'
                ? json_decode(substr($this->json, $i, $end - $i), false, 512, JSON_THROW_ON_ERROR)
                : null;
            $i = $this->whitespace($end);
            if ($i < $this->end) {
                $i = $this->whitespace($i + 1);
            }
        }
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
