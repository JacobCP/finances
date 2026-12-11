<?php

namespace App\Support\Import;

use Carbon\CarbonImmutable;

/**
 * Reads a bank's CSV. Banks disagree on everything, so the file is first cut
 * into rows, then a layout says which column is which: guessed from the
 * header and the values, shown to Jacob, changed if wrong, and remembered on
 * the account for next time.
 *
 * A layout: delimiter, header (whether row one names the columns), date,
 * payee, memo, amount, or debit and credit (column numbers from 0, null
 * when absent), date_format, and flip (for card files that write a
 * purchase as a positive number).
 */
final class CsvFile
{
    /** Formats tried in order; the first that reads every date in the column wins. */
    public const DATE_FORMATS = [
        'Y-m-d' => '2026-12-04',
        'm/d/Y' => '12/04/2026',
        'd/m/Y' => '04/12/2026',
        'm/d/y' => '12/04/26',
        'd/m/y' => '04/12/26',
        'Y/m/d' => '2026/12/04',
        'm-d-Y' => '12-04-2026',
        'd-m-Y' => '04-12-2026',
        'd.m.Y' => '04.12.2026',
        'Ymd' => '20261204',
        'M j, Y' => 'Dec 4, 2026',
        'j M Y' => '4 Dec 2026',
        'd-M-Y' => '04-Dec-2026',
        'd-M-y' => '04-Dec-26',
    ];

    /** @param  list<list<string>>  $rows */
    private function __construct(public readonly array $rows, public readonly string $delimiter) {}

    /** Text into rows, after the delimiter that cuts the first lines most evenly. */
    public static function parse(string $text): self
    {
        $text = self::utf8($text);
        $best = ',';
        $bestScore = -1;

        foreach ([',', ';', "\t", '|'] as $delimiter) {
            $counts = array_map(
                fn (string $line) => count(str_getcsv($line, $delimiter, '"', '')),
                array_slice(array_values(array_filter(preg_split('/\r\n|\r|\n/', $text), fn ($l) => trim($l) !== '')), 0, 10),
            );
            if ($counts === [] || max($counts) < 2) {
                continue;
            }
            // Most columns, held steadily across rows.
            $score = min($counts) * 10 - (max($counts) - min($counts));
            if ($score > $bestScore) {
                [$best, $bestScore] = [$delimiter, $score];
            }
        }

        $rows = [];
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $text);
        rewind($handle);
        while (($row = fgetcsv($handle, null, $best, '"', '')) !== false) {
            $row = array_map(fn ($cell) => trim((string) $cell), $row);
            if (array_filter($row, fn ($cell) => $cell !== '') !== []) {
                $rows[] = $row;
            }
        }
        fclose($handle);

        return new self($rows, $best);
    }

    /** The column count of the widest row. */
    public function width(): int
    {
        return $this->rows === [] ? 0 : max(array_map('count', $this->rows));
    }

    /** @return list<string> The header's names, or "Column 1", "Column 2"... */
    public function columnNames(bool $header): array
    {
        $names = [];
        for ($i = 0; $i < $this->width(); $i++) {
            $named = $header ? ($this->rows[0][$i] ?? '') : '';
            $names[] = $named !== '' ? $named : 'Column '.($i + 1);
        }

        return $names;
    }

    /**
     * A first guess at the layout, from the header's words and, failing
     * those, from what the values look like.
     *
     * @return array<string, mixed>
     */
    public function guess(): array
    {
        $first = $this->rows[0] ?? [];
        $header = $first !== [] && collect($first)->every(fn ($cell) => Amount::parse($cell) === null && self::anyDate($cell) === null);

        $find = function (array $words) use ($first, $header): ?int {
            if (! $header) {
                return null;
            }
            foreach ($words as $word) {
                foreach ($first as $i => $name) {
                    if (str_contains(mb_strtolower($name), $word)) {
                        return $i;
                    }
                }
            }

            return null;
        };

        $layout = [
            'delimiter' => $this->delimiter,
            'header' => $header,
            'date' => $find(['posted', 'transaction date', 'date']),
            'payee' => $find(['payee', 'merchant', 'description', 'name', 'details', 'narrative', 'transaction']),
            'memo' => $find(['memo', 'note']),
            'amount' => $find(['amount', 'value']),
            'debit' => $find(['debit', 'withdrawal', 'paid out', 'money out']),
            'credit' => $find(['credit', 'deposit', 'paid in', 'money in']),
            'date_format' => null,
            'flip' => false,
        ];

        $data = array_slice($this->rows, $header ? 1 : 0, 50);

        // Without a header: the first column of dates, the first of text,
        // and amount columns after them (TD writes date, description,
        // withdrawal, deposit, balance).
        if ($layout['date'] === null) {
            $layout['date'] = $this->firstColumn($data, fn ($v) => self::anyDate($v) !== null);
        }
        if ($layout['payee'] === null || $layout['payee'] === $layout['date']) {
            $layout['payee'] = $this->firstColumn($data, fn ($v) => $v !== '' && Amount::parse($v) === null && self::anyDate($v) === null);
        }
        if ($layout['amount'] === null && ($layout['debit'] === null || $layout['credit'] === null)) {
            $numeric = [];
            for ($i = 0; $i < $this->width(); $i++) {
                if (in_array($i, [$layout['date'], $layout['payee']], true)) {
                    continue;
                }
                $values = array_filter(array_map(fn ($r) => $r[$i] ?? '', $data), fn ($v) => $v !== '');
                if ($values !== [] && collect($values)->every(fn ($v) => Amount::parse($v) !== null)) {
                    $numeric[$i] = count($values) < count($data);
                }
            }
            $sparse = array_keys(array_filter($numeric));
            if (count($sparse) >= 2) {
                [$layout['debit'], $layout['credit']] = [$sparse[0], $sparse[1]];
            } elseif ($numeric !== []) {
                $layout['amount'] = array_key_first($numeric);
            }
        }
        if ($layout['amount'] !== null) {
            [$layout['debit'], $layout['credit']] = [null, null];
        }

        $layout['date_format'] = $layout['date'] !== null
            ? $this->dateFormat(array_map(fn ($r) => $r[$layout['date']] ?? '', $data))
            : 'Y-m-d';

        return $layout;
    }

    /**
     * The lines a layout reads, and a sentence for each row it cannot.
     *
     * @param  array<string, mixed>  $layout
     * @return array{lines: list<StatementLine>, errors: list<string>}
     */
    public function read(array $layout): array
    {
        $lines = [];
        $errors = [];
        $rows = array_slice($this->rows, $layout['header'] ? 1 : 0);
        $offset = $layout['header'] ? 2 : 1;

        foreach ($rows as $index => $row) {
            $cell = fn ($key) => isset($layout[$key]) && $layout[$key] !== null && $layout[$key] !== '' ? ($row[(int) $layout[$key]] ?? '') : '';

            $date = self::date($cell('date'), (string) $layout['date_format']);

            if (($layout['amount'] ?? null) !== null && $layout['amount'] !== '') {
                $amount = Amount::parse($cell('amount'));
            } else {
                $debit = Amount::parse($cell('debit'));
                $credit = Amount::parse($cell('credit'));
                $amount = $debit === null && $credit === null ? null : abs($credit ?? 0) - abs($debit ?? 0);
            }

            if ($date === null || $amount === null) {
                $errors[] = 'Row '.($index + $offset).' has no date or amount in the columns picked, so it is left out.';

                continue;
            }

            if (! empty($layout['flip'])) {
                $amount = -$amount;
            }

            $payee = trim($cell('payee').' '.($cell('memo') !== $cell('payee') ? $cell('memo') : ''));
            $lines[] = new StatementLine($date, $amount, $payee === '' ? null : mb_substr(preg_replace('/\s+/', ' ', $payee), 0, 200));
        }

        return ['lines' => $lines, 'errors' => $errors];
    }

    /** @param  list<string>  $values */
    private function dateFormat(array $values): string
    {
        $values = array_values(array_filter($values, fn ($v) => $v !== ''));
        foreach (array_keys(self::DATE_FORMATS) as $format) {
            if ($values !== [] && collect($values)->every(fn ($v) => self::date($v, $format) !== null)) {
                return $format;
            }
        }

        return 'Y-m-d';
    }

    /** @param  list<list<string>>  $data */
    private function firstColumn(array $data, callable $test): ?int
    {
        for ($i = 0; $i < $this->width(); $i++) {
            $values = array_filter(array_map(fn ($r) => $r[$i] ?? '', $data), fn ($v) => $v !== '');
            if ($values !== [] && collect($values)->every($test)) {
                return $i;
            }
        }

        return null;
    }

    private static function anyDate(string $value): ?CarbonImmutable
    {
        foreach (array_keys(self::DATE_FORMATS) as $format) {
            if ($date = self::date($value, $format)) {
                return $date;
            }
        }

        return null;
    }

    /** A date in exactly this format, or null; "2026-12-04 10:30" keeps its day. */
    public static function date(string $value, string $format): ?CarbonImmutable
    {
        $value = trim(preg_replace('/[ T]\d{1,2}:\d{2}(:\d{2})?.*$/', '', trim($value)));
        if ($value === '') {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!'.$format, $value);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        $year = (int) $date->format('Y');
        if ($year < 1990 || $year > 2100) {
            return null;
        }

        return CarbonImmutable::instance($date);
    }

    /** UTF-8 without a byte-order mark; Windows-1252 files are converted. */
    private static function utf8(string $text): string
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);

        return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    }
}
