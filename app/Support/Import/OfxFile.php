<?php

namespace App\Support\Import;

use Carbon\CarbonImmutable;

/**
 * Reads an OFX, QFX or QBO file: the SGML of version 1 and the XML of
 * version 2 alike. It looks only at each STMTTRN block and the statement's
 * currency, by pattern rather than by an XML parser, so the file's own
 * declarations are never acted on.
 */
final class OfxFile
{
    /** Whether the text looks like OFX at all. */
    public static function looksLike(string $text): bool
    {
        return (bool) preg_match('/<OFX>|OFXHEADER/i', $text);
    }

    /**
     * @return array{currency: string|null, lines: list<StatementLine>, errors: list<string>}
     */
    public static function read(string $text): array
    {
        $currency = preg_match('/<CURDEF>\s*([A-Z]{3})/i', $text, $m) ? strtoupper($m[1]) : null;

        preg_match_all('/<STMTTRN>(.*?)(?=<\/STMTTRN>|<STMTTRN>|<\/BANKTRANLIST>)/is', $text, $blocks);

        $lines = [];
        $errors = [];

        foreach ($blocks[1] as $index => $block) {
            $date = self::date(self::field($block, 'DTPOSTED'));
            $amount = Amount::parse(self::field($block, 'TRNAMT'));

            if ($date === null || $amount === null) {
                $errors[] = 'Transaction '.($index + 1).' has no date or amount the app can read, so it was left out.';

                continue;
            }

            $name = self::field($block, 'NAME') ?? self::field($block, 'PAYEE');
            $memo = self::field($block, 'MEMO');
            $payee = $name ?? $memo;

            $lines[] = new StatementLine($date, $amount, $payee, self::field($block, 'FITID'));
        }

        return ['currency' => $currency, 'lines' => $lines, 'errors' => $errors];
    }

    /** A leaf value: `<NAME>Kroger` (SGML) or `<NAME>Kroger</NAME>` (XML). */
    private static function field(string $block, string $tag): ?string
    {
        if (! preg_match('/<'.$tag.'>([^<\r\n]*)/i', $block, $m)) {
            return null;
        }

        $value = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8'));

        return $value === '' ? null : $value;
    }

    /** `20261204`, `20261204120000`, `20261204120000.000[-5:EST]`: the day as written. */
    private static function date(?string $value): ?CarbonImmutable
    {
        if ($value === null || ! preg_match('/^(\d{4})(\d{2})(\d{2})/', $value, $m)) {
            return null;
        }

        if (! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return CarbonImmutable::create((int) $m[1], (int) $m[2], (int) $m[3]);
    }
}
