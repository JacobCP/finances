<?php

namespace App\Support\Import;

use App\Support\Money;

/**
 * An amount as banks write it into cents: "-84.20", "$1,234.56", "(84.20)",
 * "84.20-", "84.20 DR". Null when it is blank or not an amount.
 */
final class Amount
{
    public static function parse(?string $text): ?int
    {
        $text = trim(str_replace(['$', 'CAD', 'USD', "\u{00A0}", ' '], '', (string) $text));
        if ($text === '') {
            return null;
        }

        $negative = false;

        if (preg_match('/^\((.*)\)$/', $text, $m)) {
            [$text, $negative] = [$m[1], true];
        } elseif (preg_match('/^(.*)(DR|CR)$/i', $text, $m)) {
            [$text, $negative] = [$m[1], strtoupper($m[2]) === 'DR'];
        } elseif (str_ends_with($text, '-')) {
            [$text, $negative] = [substr($text, 0, -1), true];
        }

        // "84.200" from some exports: trailing zeros past the cents.
        $text = preg_replace('/(\.\d{2})0+$/', '$1', $text);

        $cents = Money::parse($text);
        if ($cents === null) {
            return null;
        }

        return $negative ? -abs($cents) : $cents;
    }
}
