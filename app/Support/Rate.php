<?php

namespace App\Support;

use App\Enums\Currency;

/**
 * An exchange rate, always Canadian dollars per US dollar ("1.37"), the way
 * a Canadian bank quotes it and the way the Access form asked for it. Below
 * the screen it is a whole number of millionths, so converting cents never
 * goes through a float.
 */
class Rate
{
    /** The most a rate may be: CAD per USD has never been near it. */
    public const MAX = 10_000_000;

    /** The most cents converted at once, so cents × rate fits in an integer. */
    public const MAX_CENTS = 100_000_000_000;

    /** "1.37", "1.3725" into millionths. Null when not a rate, zero, too big or past six decimals. */
    public static function parse(?string $text): ?int
    {
        $text = str_replace([',', ' '], ['.', ''], trim((string) $text));

        if (! preg_match('/^(\d{1,2})(?:\.(\d{1,6}))?$/', $text, $m)) {
            return null;
        }

        $micro = (int) $m[1] * 1_000_000 + (int) str_pad($m[2] ?? '0', 6, '0');

        return $micro > 0 && $micro <= static::MAX ? $micro : null;
    }

    /** Millionths as "1.37": no trailing zeros beyond two decimals. */
    public static function format(int $micro): string
    {
        $text = rtrim(rtrim(sprintf('%d.%06d', intdiv($micro, 1_000_000), $micro % 1_000_000), '0'), '.');
        [$whole, $decimals] = array_pad(explode('.', $text), 2, '');

        return $whole.'.'.str_pad($decimals, 2, '0');
    }

    /** Millionths as the database keeps them: "1.370000". */
    public static function decimal(int $micro): string
    {
        return sprintf('%d.%06d', intdiv($micro, 1_000_000), $micro % 1_000_000);
    }

    /**
     * What $cents in $from come to in the other currency, rounded half away
     * from zero to the cent: × rate from USD, ÷ rate from CAD.
     */
    public static function convert(int $cents, Currency $from, int $micro): int
    {
        $abs = abs($cents);

        $converted = $from === Currency::USD
            ? intdiv($abs * $micro * 2 + 1_000_000, 2_000_000)
            : intdiv($abs * 2_000_000 + $micro, $micro * 2);

        return $cents < 0 ? -$converted : $converted;
    }
}
