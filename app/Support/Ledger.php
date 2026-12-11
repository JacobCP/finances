<?php

namespace App\Support;

use App\Enums\Bucket;
use App\Enums\Currency;
use App\Enums\EntryKind;
use App\Models\Account;
use App\Models\Entry;
use App\Models\Envelope;
use App\Models\Posting;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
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
        ?string $externalId = null,
        ?int $fileImportId = null,
    ): Entry {
        return DB::transaction(function () use ($account, $date, $payee, $amount, $splits, $notes, $externalId, $fileImportId) {
            $entry = Entry::create([
                'kind' => EntryKind::Transaction,
                'date' => $date->toDateString(),
                'payee' => $payee,
                'notes' => $notes,
                'external_id' => $externalId,
                'file_import_id' => $fileImportId,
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

        // An original inside a combined line is placed through the line, and
        // keeps the line's currency.
        if ($entry->combined_id !== null) {
            if ($splits !== []) {
                throw new InvalidArgumentException('This transaction is placed through its combined line.');
            }
            if ($account->currency !== static::currencyOf($entry->combinedLine)) {
                throw new InvalidArgumentException('A combined line keeps one currency.');
            }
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
     * Place what a transaction or combined line still has to place, all of
     * it, in one envelope: the review list's Confirm. Splits already made
     * stay as they are.
     */
    public static function place(Entry $entry, int $envelopeId, ?int $categoryId = null, ?string $payee = null): Entry
    {
        if (! in_array($entry->kind, [EntryKind::Transaction, EntryKind::Combined], true) || $entry->combined_id !== null) {
            throw new InvalidArgumentException('Only a transaction or a combined line is placed.');
        }

        return DB::transaction(function () use ($entry, $envelopeId, $categoryId, $payee) {
            if ($payee !== null) {
                $entry->update(['payee' => $payee]);
            }

            $left = $entry->toPlace();
            if ($left === 0) {
                return $entry;
            }

            $entry->postings()->create([
                'envelope_id' => $envelopeId,
                'bucket' => Bucket::Cash,
                'currency' => static::currencyOf($entry),
                'amount' => $left,
                'category_id' => $categoryId,
            ]);

            return $entry->refresh();
        });
    }

    /**
     * Combine several bank transactions into one line, placed as one. The
     * originals keep their account side, so every account balance stays as
     * the bank has it; any envelope side they had moves onto the line.
     *
     * @param  iterable<Entry>  $originals
     */
    public static function combine(iterable $originals, ?string $payee = null): Entry
    {
        $originals = collect($originals)->values();

        if ($originals->count() < 2) {
            throw new InvalidArgumentException('Combine two or more transactions.');
        }

        foreach ($originals as $original) {
            if ($original->kind !== EntryKind::Transaction || $original->combined_id !== null) {
                throw new InvalidArgumentException('Only transactions not yet in a line are combined.');
            }
        }

        $currencies = $originals->map(fn (Entry $e) => static::currencyOf($e))->unique();
        if ($currencies->count() !== 1) {
            throw new InvalidArgumentException('A combined line keeps one currency.');
        }

        return DB::transaction(function () use ($originals, $payee) {
            $line = Entry::create([
                'kind' => EntryKind::Combined,
                'date' => $originals->max(fn (Entry $e) => $e->date->toDateString()),
                'payee' => $payee ?? static::commonPayee($originals),
            ]);

            $ids = $originals->pluck('id');
            Entry::query()->whereIn('id', $ids)->update(['combined_id' => $line->id]);
            Posting::query()->whereIn('entry_id', $ids)->whereNotNull('envelope_id')->update(['entry_id' => $line->id]);

            return $line->refresh();
        });
    }

    /**
     * Take a combined line apart. When the line went to one envelope, each
     * original goes there whole; otherwise they wait in review again.
     */
    public static function uncombine(Entry $line): void
    {
        if ($line->kind !== EntryKind::Combined) {
            throw new InvalidArgumentException('Only a combined line is taken apart.');
        }

        DB::transaction(function () use ($line) {
            $sides = $line->envelopePostings()->get();
            $originals = $line->originals()->with('postings')->get();
            $single = $sides->pluck('envelope_id')->unique()->count() === 1 && $line->toPlace() === 0 ? $sides->first() : null;

            Entry::query()->whereIn('id', $originals->pluck('id'))->update(['combined_id' => null]);

            if ($single) {
                foreach ($originals as $original) {
                    $original->postings()->create([
                        'envelope_id' => $single->envelope_id,
                        'bucket' => Bucket::Cash,
                        'currency' => $single->currency,
                        'amount' => $original->realAmount(),
                        'category_id' => $single->category_id,
                        'description' => $single->description,
                    ])->tags()->sync($single->tags()->pluck('tags.id'));
                }
            }

            $line->delete();
        });
    }

    /**
     * Replace a combined line's description, notes and envelope side.
     *
     * @param  list<array{envelope_id: int, amount: int, category_id?: int|null, description?: string|null, tags?: list<int>}>  $splits
     */
    public static function updateCombined(Entry $line, ?string $payee, array $splits = [], ?string $notes = null): Entry
    {
        if ($line->kind !== EntryKind::Combined) {
            throw new InvalidArgumentException('Only a combined line is edited this way.');
        }

        return DB::transaction(function () use ($line, $payee, $splits, $notes) {
            $line->update(['payee' => $payee, 'notes' => $notes]);
            $line->envelopePostings()->delete();
            static::writeSplits($line, static::currencyOf($line), $splits);

            return $line->refresh();
        });
    }

    /**
     * Take one original out of its combined line; it waits in review again.
     * The line's envelope side counted that original's money, so it is
     * cleared and the line waits to be placed again for what is left.
     */
    public static function takeOut(Entry $original): void
    {
        $line = $original->combinedLine;
        if (! $line) {
            return;
        }

        DB::transaction(function () use ($original, $line) {
            $original->update(['combined_id' => null]);
            static::afterLosingAnOriginal($line);
        });
    }

    /**
     * Delete a transaction. One inside a combined line takes its money out of
     * the line the same way taking it out does.
     */
    public static function deleteTransaction(Entry $entry): void
    {
        if ($entry->kind !== EntryKind::Transaction) {
            throw new InvalidArgumentException('Only a transaction is deleted this way.');
        }

        DB::transaction(function () use ($entry) {
            $line = $entry->combinedLine;
            $entry->delete();

            if ($line) {
                static::afterLosingAnOriginal($line);
            }
        });
    }

    private static function afterLosingAnOriginal(Entry $line): void
    {
        if (! $line->originals()->exists()) {
            $line->delete();

            return;
        }

        $line->envelopePostings()->delete();
    }

    /** The currency an entry's money is in: its account side, or its originals'. */
    public static function currencyOf(Entry $entry): Currency
    {
        $posting = $entry->kind === EntryKind::Combined
            ? Posting::query()->whereIn('entry_id', $entry->originals()->select('id'))->whereNotNull('account_id')->first()
            : $entry->postings()->whereNotNull('account_id')->first();

        if (! $posting) {
            throw new InvalidArgumentException('This entry has no account side.');
        }

        return $posting->currency;
    }

    /** The payee every original shares, or "Kroger and 3 more". */
    private static function commonPayee(Collection $originals): ?string
    {
        $payees = $originals->pluck('payee')->filter()->unique()->values();

        return match ($payees->count()) {
            0 => null,
            1 => $payees->first(),
            default => $payees->first().' and '.($payees->count() - 1).' more',
        };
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

        // An envelope takes the account's currency here; changing currency
        // is an exchange, which is its own entry.
        static::writeSplits($entry, $account->currency, $splits);
    }

    /** @param  list<array{envelope_id: int, amount: int, category_id?: int|null, description?: string|null, tags?: list<int>}>  $splits */
    private static function writeSplits(Entry $entry, Currency $currency, array $splits): void
    {
        foreach ($splits as $split) {
            $posting = $entry->postings()->create([
                'envelope_id' => $split['envelope_id'],
                'bucket' => Bucket::Cash,
                'currency' => $currency,
                'amount' => $split['amount'],
                'category_id' => $split['category_id'] ?? null,
                'description' => $split['description'] ?? null,
            ]);

            $posting->tags()->sync($split['tags'] ?? []);
        }
    }
}
