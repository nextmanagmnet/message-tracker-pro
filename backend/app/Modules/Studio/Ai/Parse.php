<?php

namespace App\Modules\Studio\Ai;

use InvalidArgumentException;

// Shared helpers for the strict validators of model output.
class Parse
{
    public static function fail(string $what, string $m): never
    {
        throw new InvalidArgumentException("Invalid $what: $m");
    }

    public static function obj(string $raw, string $what): array
    {
        $o = json_decode($raw, true);

        return is_array($o) ? $o : self::fail($what, 'not valid JSON');
    }

    public static function text(mixed $v, string $name, string $what, ?int $max = null): string
    {
        if (! is_string($v) || trim($v) === '') {
            self::fail($what, "\"$name\" must be a non-empty text");
        }
        $v = trim($v);
        if ($max !== null && mb_strlen($v) > $max) {
            self::fail($what, "\"$name\" is longer than $max characters");
        }

        return $v;
    }

    public static function prompt(?string $tone, ?string $notes, string $name, string ...$more): string
    {
        return implode("\n\n", array_filter(["Brand: $name", $tone ? "Tone: $tone" : '', $notes ? "Notes: $notes" : '', ...$more]));
    }
}
