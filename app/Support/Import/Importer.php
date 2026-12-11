<?php

namespace App\Support\Import;

use App\Models\Account;
use App\Models\Entry;
use App\Models\FileImport;
use App\Support\Ledger;
use App\Support\Rules;
use Illuminate\Support\Facades\DB;

/**
 * Writes the lines of one bank file into one account, once. Every line gets
 * a key: the bank's own transaction id when the file has one (OFX), else a
 * hash of the day, amount and payee with a count for identical lines in the
 * same file, so a file imported twice, or two files that overlap, add each
 * line only once. Rules place what they match; the rest waits in review.
 */
final class Importer
{
    /**
     * Each line's key, in order.
     *
     * @param  list<StatementLine>  $lines
     * @return list<string>
     */
    public static function keys(Account $account, array $lines): array
    {
        $seen = [];
        $keys = [];

        foreach ($lines as $line) {
            if ($line->bankId !== null) {
                $keys[] = self::bankKey($account, $line->bankId);

                continue;
            }

            $hash = sha1($line->date->toDateString().'|'.$line->amount.'|'.mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $line->payee))));
            $seen[$hash] = ($seen[$hash] ?? 0) + 1;
            $keys[] = $account->id.':h:'.$hash.':'.$seen[$hash];
        }

        return $keys;
    }

    /** The key of a line the bank gave its own id: the same for a file and a feed. */
    public static function bankKey(Account $account, string $bankId): string
    {
        return $account->id.':id:'.mb_substr($bankId, 0, 120);
    }

    /**
     * Which of these keys are already in the books, or were deleted by hand.
     *
     * @param  list<string>  $keys
     * @return array<string, true>
     */
    public static function existing(array $keys): array
    {
        $found = [];
        foreach (array_chunk(array_unique($keys), 500) as $chunk) {
            foreach (Entry::query()->whereIn('external_id', $chunk)->pluck('external_id') as $key) {
                $found[$key] = true;
            }
            // Deleted by hand: never brought back by a feed or a file.
            foreach (DB::table('kept_out_lines')->whereIn('external_id', $chunk)->pluck('external_id') as $key) {
                $found[$key] = true;
            }
        }

        return $found;
    }

    /**
     * Write one new line through the rules: placed when one matches, else
     * waiting in review. The bank feeds write through here too, so a line
     * lands the same way whether it came in a file or from Plaid. Returns
     * whether a rule placed it.
     */
    public static function record(Account $account, StatementLine $line, string $key, Rules $rules, ?int $fileImportId = null): bool
    {
        $rule = $rules->for($account, $line->payee, $line->amount);

        Ledger::recordTransaction(
            account: $account,
            date: $line->date,
            payee: $rule?->payee ?: $line->payee,
            amount: $line->amount,
            splits: Rules::splits($rule, $line->amount),
            externalId: $key,
            fileImportId: $fileImportId,
        );

        return $rule !== null;
    }

    /** @param  list<StatementLine>  $lines */
    public static function run(Account $account, string $name, string $format, array $lines): FileImport
    {
        $keys = self::keys($account, $lines);

        return DB::transaction(function () use ($account, $name, $format, $lines, $keys) {
            $existing = self::existing($keys);
            $rules = new Rules;

            $import = FileImport::create([
                'account_id' => $account->id,
                'name' => mb_substr($name, 0, 200),
                'format' => $format,
            ]);

            $added = 0;
            $placed = 0;

            foreach ($lines as $i => $line) {
                if (isset($existing[$keys[$i]])) {
                    continue;
                }
                $existing[$keys[$i]] = true;

                $added++;
                $placed += self::record($account, $line, $keys[$i], $rules, $import->id) ? 1 : 0;
            }

            $import->update([
                'added' => $added,
                'skipped' => count($lines) - $added,
                'placed' => $placed,
            ]);

            return $import;
        });
    }
}
