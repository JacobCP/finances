<?php

namespace App\Support;

/**
 * A name as it is kept: trimmed, with runs of spaces made one. The command
 * bar reads words split on spaces, so "Month  Money " could never be typed;
 * and two names that differ only in spaces or case read as the same name
 * there, so they are refused as the same (App\Rules\UniqueName).
 */
class Name
{
    public static function clean(?string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $name));
    }

    /** The form two names are compared in. */
    public static function key(?string $name): string
    {
        return mb_strtolower(static::clean($name));
    }
}
