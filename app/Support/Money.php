<?php

namespace App\Support;

/**
 * Amounts are whole cents everywhere below the screen. This is the one place
 * they turn into text and back.
 */
class Money
{
    /**
     * "1,234.56", "-84.20", "+84.2", "84" into cents. Null when it is not an
     * amount, or has more than two decimals. A comma before the last one or
     * two digits is a decimal comma, as some banks write it: "84,20" and
     * "1.234,56" are 84.20 and 1,234.56. A comma before three digits is a
     * thousands comma: "1,234" is 1,234.00.
     */
    public static function parse(?string $text): ?int
    {
        $text = str_replace([' ', "\u{00A0}", '−', '$'], ['', '', '-', ''], trim((string) $text));

        if (preg_match('/^[+-]?[\d.]*,\d{1,2}$/', $text)) {
            $text = str_replace(['.', ','], ['', '.'], $text);
        }

        $text = str_replace(',', '', $text);

        if (! preg_match('/^([+-]?)(\d{1,12})(?:\.(\d{1,2}))?$/', $text, $m)) {
            return null;
        }

        $cents = (int) $m[2] * 100 + (int) str_pad($m[3] ?? '0', 2, '0');

        return $m[1] === '-' ? -$cents : $cents;
    }

    /** Cents as "1,234.56", negative with a real minus sign: "−120.35". */
    public static function format(int $cents): string
    {
        $text = number_format(abs($cents) / 100, 2, '.', ',');

        return $cents < 0 ? '−'.$text : $text;
    }

    /** Cents as a form field holds them: "-1234.56". */
    public static function input(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
