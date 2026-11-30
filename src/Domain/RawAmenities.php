<?php
declare(strict_types=1);

namespace App\Domain;

use InvalidArgumentException;

/** A validated JSON array of strings, retained without expanding its elements. */
final readonly class RawAmenities
{
    private function __construct(public string $json) {}

    public static function parse(string $json): self
    {
        if (!json_validate($json) || $json[0] !== '[') {
            throw new InvalidArgumentException('Invalid amenities');
        }
        // Consume strings in bounded batches to avoid a PHP array or PCRE stack
        // proportional to the number of array elements.
        $i = 1;
        $n = strlen($json);
        $i += strspn($json, " \t\r\n", $i);
        if ($json[$i] === ']') {
            return new self($json);
        }
        while ($i < $n) {
            // JSON syntax and escape validity have already been checked.
            $matched = preg_match('~\G(?:"(?:[^"\\\\]++|\\\\.)*+"[ \t\r\n]*,[ \t\r\n]*){1,128}~s', $json, $m, 0, $i);
            if ($matched === 1) {
                $i += strlen($m[0]);
                unset($m);
                continue;
            }
            if ($json[$i] !== '"') {
                throw new InvalidArgumentException('Amenity must be a string');
            }
            ++$i;
            while (true) {
                $i += strcspn($json, "\"\\", $i);
                if ($json[$i] === '"') {
                    ++$i;
                    break;
                }
                $i += 2;
            }
            $i += strspn($json, " \t\r\n", $i);
            if ($json[$i] === ']') {
                return new self($json);
            }
            if ($json[$i] !== ',') {
                throw new InvalidArgumentException('Invalid amenities');
            }
            ++$i;
            $i += strspn($json, " \t\r\n", $i);
        }
        throw new InvalidArgumentException('Invalid amenities');
    }

    /** Only call for trusted values already validated before persistence. */
    public static function stored(string $json): self
    {
        return new self($json);
    }
}
