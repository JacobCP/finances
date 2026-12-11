<?php

namespace App\Support;

use App\Enums\Bucket;
use App\Enums\Currency;
use App\Enums\EntryKind;
use App\Models\Account;
use App\Models\Entry;
use App\Models\Envelope;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The one way entries are written. It keeps an entry's two sides in the same
 * currency, and writes every entry in one database transaction so a half
 * written one never exists.
 */
class Ledger
{
    /**
     * A bank, card or cash transaction: the account moves by $amount, and each
     * split places part of it in an envelope. Splits that add up to less leave
     * the rest to place; no splits leave all of it.
     *
     * @param  list<array{envelope_id: int, amount: int, category_id?: int|null, description?: string|null, tags?: list<int>}>  $splits
     */
    public static function recordTransaction(
        Account $account,
        CarbonInterface $date,
        ?string $payee,
        int $amount,
        array $splits = [],
        ?string $notes = null,
    ): Entry {
        return DB::transaction(function () use ($account, $date, $payee, $amount, $splits, $notes) {
            $entry = Entry::create([
                'kind' => EntryKind::Transaction,
                'date' => $date->toDateString(),
                'payee' => $payee,
                'notes' => $notes,
            ]);

            static::writeSides($entry, $account, $amount, $splits);

            return $entry;
        });
    }

    /**
     * Replace a transaction's fields and both its sides at once.
     *
     * @param  list<array{envelope_id: int, amount: int, category_id?: int|null, description?: string|null, tags?: list<int>}>  $splits
     */
    public static function updateTransaction(
        Entry $entry,
        Account $account,
        CarbonInterface $date,
        ?string $payee,
        int $amount,
        array $splits = [],
        ?string $notes = null,
    ): Entry {
        if ($entry->kind !== EntryKind::Transaction) {
            throw new InvalidArgumentException('Only a transaction is edited this way.');
        }

        return DB::transaction(function () use ($entry, $account, $date, $payee, $amount, $splits, $notes) {
            $entry->update([
                'date' => $date->toDateString(),
                'payee' => $payee,
                'notes' => $notes,
            ]);

            $entry->postings()->delete();
            static::writeSides($entry, $account, $amount, $splits);

            return $entry->refresh();
        });
    }

    /**
     * Set the opening balance of an account, or of an envelope's Cash in one
     * currency, dated when it held that amount. There is one per account and
     * one per envelope and currency: setting it again replaces it, and zero
     * removes it. It is never income.
     */
    public static function setOpening(Account|Envelope $target, Currency $currency, int $amount, CarbonInterface $date): ?Entry
    {
        if ($target instanceof Account && $target->currency !== $currency) {
            throw new InvalidArgumentException("{$target->name} is kept in {$target->currency->value}.");
        }

        return DB::transaction(function () use ($target, $currency, $amount, $date) {
            $existing = static::opening($target, $currency);

            if ($amount === 0) {
                $existing?->delete();

                return null;
            }

            // Changed in place, so the entry keeps its id, its links and
            // anything attached to it.
            if ($existing) {
                $existing->update(['date' => $date->toDateString()]);
                $existing->postings()->update(['amount' => $amount]);

                return $existing->refresh();
            }

            $entry = Entry::create([
                'kind' => EntryKind::Opening,
                'date' => $date->toDateString(),
                'payee' => null,
            ]);

            $entry->postings()->create([
                'account_id' => $target instanceof Account ? $target->id : null,
                'envelope_id' => $target instanceof Envelope ? $target->id : null,
                'bucket' => Bucket::Cash,
                'currency' => $currency,
                'amount' => $amount,
            ]);

            return $entry;
        });
    }

    /** The opening balance entry of an account, or of an envelope in one currency. */
    public static function opening(Account|Envelope $target, Currency $currency): ?Entry
    {
        $column = $target instanceof Account ? 'account_id' : 'envelope_id';

        return Entry::query()
            ->where('kind', EntryKind::Opening)
            ->whereHas('postings', fn ($query) => $query
                ->where($column, $target->id)
                ->where('currency', $currency)
                ->where('bucket', Bucket::Cash))
            ->with('postings')
            ->first();
    }

    /** @param  list<array{envelope_id: int, amount: int, category_id?: int|null, description?: string|null, tags?: list<int>}>  $splits */
    private static function writeSides(Entry $entry, Account $account, int $amount, array $splits): void
    {
        $entry->postings()->create([
            'account_id' => $account->id,
            'bucket' => Bucket::Cash,
            'currency' => $account->currency,
            'amount' => $amount,
        ]);

        foreach ($splits as $split) {
            // An envelope takes the account's currency here; changing
            // currency is an exchange, which is its own entry.
            $posting = $entry->postings()->create([
                'envelope_id' => $split['envelope_id'],
                'bucket' => Bucket::Cash,
                'currency' => $account->currency,
                'amount' => $split['amount'],
                'category_id' => $split['category_id'] ?? null,
                'description' => $split['description'] ?? null,
            ]);

            $posting->tags()->sync($split['tags'] ?? []);
        }
    }
}
