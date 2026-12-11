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
        if (! $entry->kind->isPlacedLikeATransaction()) {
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
            // A transfer side keeps its account and direction, or the pair
            // would stop being money out of one account into another.
            $side = $entry->accountPostings()->first();
            if ($entry->combinedLine->kind === EntryKind::Transfer && $side
                && ($side->account_id !== $account->id || ($side->amount < 0) !== ($amount < 0))) {
                throw new InvalidArgumentException('This is one side of a transfer. Unmatch the transfer first to change its account or direction.');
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
        if (! ($entry->kind->isPlacedLikeATransaction() || $entry->kind->holdsOriginals()) || $entry->combined_id !== null) {
            throw new InvalidArgumentException('Only a transaction, a correction, a combined line or a transfer is placed.');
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
            // The income and its envelope side are on the line now, so is
            // what was set aside or covered for the originals.
            Entry::query()->whereIn('maaser_for_id', $ids)->update(['maaser_for_id' => $line->id]);
            Entry::query()->whereIn('covers_id', $ids)->update(['covers_id' => $line->id]);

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

            // When the originals go where the line went, what was set aside
            // or covered for the line stays counted, against the first of
            // them. Otherwise they wait in Review, no longer income or a
            // payment, and those moves go with the line.
            if ($single) {
                Entry::query()->where('maaser_for_id', $line->id)->update(['maaser_for_id' => $originals->first()->id]);
                Entry::query()->where('covers_id', $line->id)->update(['covers_id' => $originals->first()->id]);
            }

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
     * the line the same way taking it out does. `keepOut` is for Jacob
     * deleting a bank line by hand: its key is remembered, so the next sync
     * or file does not bring it back. Taking an import back, or the bank
     * removing a line, does not keep it out.
     */
    public static function deleteTransaction(Entry $entry, bool $keepOut = false): void
    {
        if (! $entry->kind->isPlacedLikeATransaction()) {
            throw new InvalidArgumentException('Only a transaction is deleted this way.');
        }

        DB::transaction(function () use ($entry, $keepOut) {
            $line = $entry->combinedLine;
            if ($keepOut && $entry->external_id !== null) {
                DB::table('kept_out_lines')->insertOrIgnore(['external_id' => $entry->external_id, 'created_at' => now(), 'updated_at' => now()]);
            }
            $entry->delete();

            if ($line) {
                static::afterLosingAnOriginal($line);
            }
        });
    }

    private static function afterLosingAnOriginal(Entry $line): void
    {
        // A transfer with one side gone is no transfer: the side left goes
        // back to waiting on its own.
        if ($line->kind === EntryKind::Transfer) {
            $line->originals()->update(['combined_id' => null]);
            $line->delete();

            return;
        }

        if (! $line->originals()->exists()) {
            $line->delete();

            return;
        }

        $line->envelopePostings()->delete();
    }

    /**
     * Pair two bank transactions between Jacob's own accounts as one
     * transfer: money out of one account, money into another, in one
     * currency. Neither keeps an envelope side of its own: equal amounts
     * need none, since Cash in envelopes is unchanged when money only moves
     * between accounts. A difference (a fee) waits in review on the
     * transfer. An envelope move can be made at the same time: the smaller
     * of the two amounts leaves one envelope for another.
     */
    public static function matchTransfer(Entry $first, Entry $second, ?int $fromEnvelopeId = null, ?int $toEnvelopeId = null): Entry
    {
        [$out, $in] = static::transferSides($first, $second);

        return DB::transaction(function () use ($out, $in, $fromEnvelopeId, $toEnvelopeId) {
            $outSide = $out->accountPostings()->with('account')->first();
            $inSide = $in->accountPostings()->with('account')->first();

            $transfer = Entry::create([
                'kind' => EntryKind::Transfer,
                'date' => max($out->date->toDateString(), $in->date->toDateString()),
                'payee' => $outSide->account->name.' to '.$inSide->account->name,
            ]);

            $ids = [$out->id, $in->id];
            Entry::query()->whereIn('id', $ids)->update(['combined_id' => $transfer->id]);
            // What each side had placed is replaced by the transfer: money
            // moving between accounts leaves the envelopes as they were.
            Posting::query()->whereIn('entry_id', $ids)->whereNotNull('envelope_id')->delete();

            static::writeMove($transfer, $outSide->currency, min(abs($outSide->amount), abs($inSide->amount)), $fromEnvelopeId, $toEnvelopeId);

            return $transfer->refresh();
        });
    }

    /** Replace the envelope move made with a transfer, or take it off with nulls. */
    public static function updateTransferMove(Entry $transfer, ?int $fromEnvelopeId, ?int $toEnvelopeId): Entry
    {
        if ($transfer->kind !== EntryKind::Transfer) {
            throw new InvalidArgumentException('Only a transfer carries a move this way.');
        }

        return DB::transaction(function () use ($transfer, $fromEnvelopeId, $toEnvelopeId) {
            $sides = Posting::query()->whereIn('entry_id', $transfer->originals()->select('id'))->whereNotNull('account_id')->get();
            $currency = $sides->first()->currency;

            // The fee's placement stays; only the move is replaced.
            $transfer->envelopePostings()->where('description', static::MOVE)->delete();
            static::writeMove($transfer, $currency, (int) $sides->map(fn (Posting $p) => abs($p->amount))->min(), $fromEnvelopeId, $toEnvelopeId);

            return $transfer->refresh();
        });
    }

    /** Take a transfer apart; each side waits in review on its own again. */
    public static function unmatch(Entry $transfer): void
    {
        if ($transfer->kind !== EntryKind::Transfer) {
            throw new InvalidArgumentException('Only a transfer is unmatched.');
        }

        DB::transaction(function () use ($transfer) {
            $transfer->originals()->update(['combined_id' => null]);
            $transfer->delete();
        });
    }

    /**
     * The two sides of a would-be transfer, money out first, or why they
     * are not one.
     *
     * @return array{0: Entry, 1: Entry}
     */
    public static function transferSides(Entry $first, Entry $second): array
    {
        foreach ([$first, $second] as $entry) {
            if ($entry->kind !== EntryKind::Transaction || $entry->combined_id !== null) {
                throw new InvalidArgumentException('Only bank transactions not already in a line or a transfer can be matched.');
            }
        }
        if ($first->is($second)) {
            throw new InvalidArgumentException('Pick two different transactions.');
        }

        $a = $first->accountPostings()->first();
        $b = $second->accountPostings()->first();
        if (! $a || ! $b) {
            throw new InvalidArgumentException('Both sides need an account.');
        }
        if ($a->account_id === $b->account_id) {
            throw new InvalidArgumentException('A transfer is between two different accounts.');
        }
        if ($a->currency !== $b->currency) {
            throw new InvalidArgumentException('A transfer stays in one currency. Money between CAD and USD accounts stays as two transactions, each placed.');
        }
        if ($a->amount * $b->amount >= 0) {
            throw new InvalidArgumentException('A transfer is money out of one account and into the other.');
        }
        if (Entry::query()->whereIn('maaser_for_id', [$first->id, $second->id])->orWhereIn('covers_id', [$first->id, $second->id])->exists()) {
            throw new InvalidArgumentException('Ma\'aser was set aside or covered for one of these. Delete those moves first, since a transfer is not income or a payment.');
        }

        return $a->amount < 0 ? [$first, $second] : [$second, $first];
    }

    /** The description that marks the two postings of a transfer's envelope move. */
    public const MOVE = 'Moved with the transfer';

    private static function writeMove(Entry $transfer, Currency $currency, int $amount, ?int $fromEnvelopeId, ?int $toEnvelopeId): void
    {
        if (! $fromEnvelopeId || ! $toEnvelopeId || $fromEnvelopeId === $toEnvelopeId || $amount === 0) {
            return;
        }

        foreach ([[$fromEnvelopeId, -$amount], [$toEnvelopeId, $amount]] as [$envelopeId, $part]) {
            $transfer->postings()->create([
                'envelope_id' => $envelopeId,
                'bucket' => Bucket::Cash,
                'currency' => $currency,
                'amount' => $part,
                'description' => static::MOVE,
            ]);
        }
    }

    /**
     * Move Cash from one envelope to another in one currency: one entry, two
     * sides. No account changes, so the balance check is unchanged.
     */
    public static function recordMove(Envelope $from, Envelope $to, Currency $currency, int $amount, CarbonInterface $date, ?string $description = null, ?string $notes = null): Entry
    {
        static::checkMove($from, $to, $amount);

        return DB::transaction(function () use ($from, $to, $currency, $amount, $date, $description, $notes) {
            $entry = Entry::create([
                'kind' => EntryKind::Move,
                'date' => $date->toDateString(),
                'payee' => $description,
                'notes' => $notes,
            ]);

            static::writeMoveSides($entry, $from, $to, $currency, $amount);

            return $entry;
        });
    }

    /**
     * Set ma'aser aside for an income: a move of $amount from $from (the
     * envelope the income went to, as a rule) into the ma'aser envelope
     * $into, in the income's currency, tied to the income so it counts as
     * taken. It goes with the income if the income is deleted.
     */
    public static function setAsideMaaser(Entry $income, Envelope $from, Envelope $into, int $amount, CarbonInterface $date): Entry
    {
        if (! $into->is_maaser) {
            throw new InvalidArgumentException('Set ma\'aser aside into a ma\'aser envelope. Mark one on the Ma\'aser page first.');
        }
        if (! Maaser::isIncome($income)) {
            throw new InvalidArgumentException('Only an income has ma\'aser to set aside.');
        }

        return DB::transaction(function () use ($income, $from, $into, $amount, $date) {
            $move = static::recordMove($from, $into, static::currencyOf($income), $amount, $date, 'Ma\'aser for: '.($income->payee ?? 'income of '.$income->date->format('M j, Y')));
            $move->update(['maaser_for_id' => $income->id]);

            return $move;
        });
    }

    /**
     * Cover part of a payment out of a ma'aser envelope from another
     * envelope: a move of $amount from $from into the ma'aser envelope, in
     * the payment's currency, tied to the payment. It goes with the payment.
     */
    public static function coverMaaser(Entry $payment, Envelope $from, Envelope $maaserEnvelope, int $amount, CarbonInterface $date): Entry
    {
        if (! $maaserEnvelope->is_maaser) {
            throw new InvalidArgumentException('Only a payment out of a ma\'aser envelope is covered.');
        }
        if (! $payment->kind->isPlacedLikeATransaction() && $payment->kind !== EntryKind::Combined) {
            throw new InvalidArgumentException('Only a payment is covered.');
        }

        return DB::transaction(function () use ($payment, $from, $maaserEnvelope, $amount, $date) {
            $move = static::recordMove($from, $maaserEnvelope, static::currencyOf($payment), $amount, $date, 'Covering ma\'aser for: '.($payment->payee ?? 'payment of '.$payment->date->format('M j, Y')));
            $move->update(['covers_id' => $payment->id]);

            return $move;
        });
    }

    /** Replace a move's fields and both its sides at once. */
    public static function updateMove(Entry $entry, Envelope $from, Envelope $to, Currency $currency, int $amount, CarbonInterface $date, ?string $description = null, ?string $notes = null): Entry
    {
        if ($entry->kind !== EntryKind::Move) {
            throw new InvalidArgumentException('Only an envelope move is edited this way.');
        }
        static::checkMove($from, $to, $amount);

        return DB::transaction(function () use ($entry, $from, $to, $currency, $amount, $date, $description, $notes) {
            $entry = static::stillThere($entry, 'move');
            $entry->update(['date' => $date->toDateString(), 'payee' => $description, 'notes' => $notes]);
            $entry->postings()->delete();
            static::writeMoveSides($entry, $from, $to, $currency, $amount);

            return $entry->refresh();
        });
    }

    /**
     * A move read back: from, to, currency and the amount moved.
     *
     * @return array{from: Envelope, to: Envelope, currency: Currency, amount: int}
     */
    public static function readMove(Entry $entry): array
    {
        if ($entry->kind !== EntryKind::Move) {
            throw new InvalidArgumentException('This is not an envelope move.');
        }

        $sides = $entry->envelopePostings()->with('envelope')->get();
        $out = $sides->firstWhere('amount', '<', 0);
        $in = $sides->firstWhere('amount', '>', 0);

        return ['from' => $out->envelope, 'to' => $in->envelope, 'currency' => $in->currency, 'amount' => $in->amount];
    }

    /** The entry as it stands, locked, or why it cannot be saved: it was deleted meanwhile. */
    private static function stillThere(Entry $entry, string $what): Entry
    {
        return Entry::query()->lockForUpdate()->find($entry->id)
            ?? throw new InvalidArgumentException("This {$what} was deleted meanwhile. Start a new one.");
    }

    private static function checkMove(Envelope $from, Envelope $to, int $amount): void
    {
        if ($from->is($to)) {
            throw new InvalidArgumentException('Pick two different envelopes.');
        }
        if ($amount <= 0) {
            throw new InvalidArgumentException('Move an amount above zero.');
        }
    }

    private static function writeMoveSides(Entry $entry, Envelope $from, Envelope $to, Currency $currency, int $amount): void
    {
        foreach ([[$from, -$amount], [$to, $amount]] as [$envelope, $part]) {
            $entry->postings()->create([
                'envelope_id' => $envelope->id,
                'bucket' => Bucket::Cash,
                'currency' => $currency,
                'amount' => $part,
            ]);
        }
    }

    /** The description on the two postings of the envelope that exchanged. */
    public const EXCHANGED = 'Exchanged';

    /** The description on the two postings of the envelope on the other side. */
    public const OTHER_SIDE = 'Other side of an exchange';

    /**
     * A virtual currency exchange: $envelope gives up $amount in $from and
     * takes it at $rate in the other currency; $otherSide does the reverse.
     * Four postings on one entry, shown as one exchange. Each currency's
     * postings sum to zero, so every real balance and the balance check stay
     * as they were. The rate is millionths of a Canadian dollar per US
     * dollar (App\Support\Rate).
     */
    public static function exchange(Envelope $envelope, Currency $from, int $amount, int $rate, Envelope $otherSide, CarbonInterface $date, ?string $notes = null): Entry
    {
        static::checkExchange($envelope, $amount, $rate, $otherSide);

        return DB::transaction(function () use ($envelope, $from, $amount, $rate, $otherSide, $date, $notes) {
            $entry = Entry::create(['kind' => EntryKind::Exchange, 'date' => $date->toDateString()]);
            static::writeExchange($entry, $envelope, $from, $amount, $rate, $otherSide, $notes);

            return $entry;
        });
    }

    /** Replace an exchange's fields and all four postings at once. */
    public static function updateExchange(Entry $entry, Envelope $envelope, Currency $from, int $amount, int $rate, Envelope $otherSide, CarbonInterface $date, ?string $notes = null): Entry
    {
        if ($entry->kind !== EntryKind::Exchange) {
            throw new InvalidArgumentException('Only a currency exchange is edited this way.');
        }
        static::checkExchange($envelope, $amount, $rate, $otherSide);

        return DB::transaction(function () use ($entry, $envelope, $from, $amount, $rate, $otherSide, $date, $notes) {
            $entry = static::stillThere($entry, 'exchange');
            $entry->update(['date' => $date->toDateString()]);
            $entry->postings()->delete();
            static::writeExchange($entry, $envelope, $from, $amount, $rate, $otherSide, $notes);

            return $entry->refresh();
        });
    }

    /**
     * An exchange read back: the envelope, what it gave and got, the rate
     * in millionths, and the envelope on the other side.
     *
     * @return array{envelope: Envelope, from: Currency, to: Currency, amount: int, received: int, rate: int, otherSide: Envelope}
     */
    public static function readExchange(Entry $entry): array
    {
        if ($entry->kind !== EntryKind::Exchange) {
            throw new InvalidArgumentException('This is not a currency exchange.');
        }

        $postings = $entry->relationLoaded('postings') ? $entry->postings : $entry->postings()->get();
        $postings->loadMissing('envelope');
        $gave = $postings->where('description', static::EXCHANGED)->firstWhere('amount', '<', 0);
        $got = $postings->where('description', static::EXCHANGED)->firstWhere('amount', '>', 0);
        $other = $postings->firstWhere('description', static::OTHER_SIDE);

        return [
            'envelope' => $gave->envelope,
            'from' => $gave->currency,
            'to' => $got->currency,
            'amount' => -$gave->amount,
            'received' => $got->amount,
            'rate' => Rate::parse((string) $entry->rate) ?? 0,
            'otherSide' => $other->envelope,
        ];
    }

    /**
     * The envelope that took the other side of the latest exchange, to fill
     * in the next one.
     */
    public static function lastOtherSide(): ?Envelope
    {
        return Posting::query()
            ->where('description', static::OTHER_SIDE)
            ->whereHas('entry', fn ($entry) => $entry->where('kind', EntryKind::Exchange))
            ->latest('id')
            ->first()?->envelope;
    }

    private static function checkExchange(Envelope $envelope, int $amount, int $rate, Envelope $otherSide): void
    {
        if ($envelope->is($otherSide)) {
            throw new InvalidArgumentException('Another envelope has to take the other side of the exchange.');
        }
        if ($amount <= 0 || $amount > Rate::MAX_CENTS) {
            throw new InvalidArgumentException('Exchange an amount above zero and at most 1,000,000,000.00.');
        }
        if ($rate <= 0 || $rate > Rate::MAX) {
            throw new InvalidArgumentException('Give the rate in Canadian dollars per US dollar, such as 1.37.');
        }
    }

    private static function writeExchange(Entry $entry, Envelope $envelope, Currency $from, int $amount, int $rate, Envelope $otherSide, ?string $notes): void
    {
        $to = $from === Currency::USD ? Currency::CAD : Currency::USD;
        $received = Rate::convert($amount, $from, $rate);
        if ($received === 0) {
            throw new InvalidArgumentException('That comes to nothing in '.$to->value.'. Exchange a larger amount.');
        }

        $entry->update([
            'payee' => $from->value.' to '.$to->value.' at '.Rate::format($rate),
            'notes' => $notes,
            'rate' => Rate::decimal($rate),
        ]);

        foreach ([
            [$envelope, $from, -$amount, static::EXCHANGED],
            [$envelope, $to, $received, static::EXCHANGED],
            [$otherSide, $from, $amount, static::OTHER_SIDE],
            [$otherSide, $to, -$received, static::OTHER_SIDE],
        ] as [$target, $currency, $part, $description]) {
            $entry->postings()->create([
                'envelope_id' => $target->id,
                'bucket' => Bucket::Cash,
                'currency' => $currency,
                'amount' => $part,
                'description' => $description,
            ]);
        }
    }

    /** Delete a move or an exchange; envelopes go back to as they were. */
    public static function deleteBetweenEnvelopes(Entry $entry): void
    {
        if (! $entry->kind->isBetweenEnvelopes()) {
            throw new InvalidArgumentException('Only a move or an exchange is deleted this way.');
        }

        $entry->delete();
    }

    /**
     * Fix a difference between the books and a bank or entered balance: a
     * correction entry on the account, dated that day, with a note saying
     * why. With an envelope it is placed there at once; without one it
     * waits in review like any transaction. It is never income.
     */
    public static function correct(Account $account, CarbonInterface $date, int $difference, string $note, ?int $envelopeId = null): Entry
    {
        if ($difference === 0) {
            throw new InvalidArgumentException('There is no difference to correct.');
        }

        return DB::transaction(function () use ($account, $date, $difference, $note, $envelopeId) {
            $entry = Entry::create([
                'kind' => EntryKind::Correction,
                'date' => $date->toDateString(),
                'payee' => 'Correction',
                'notes' => $note,
            ]);

            static::writeSides($entry, $account, $difference, $envelopeId ? [['envelope_id' => $envelopeId, 'amount' => $difference]] : []);

            return $entry;
        });
    }

    /**
     * The bank changed a transaction it had sent: its date or amount. The
     * account side follows the bank; the envelope side stays as Jacob placed
     * it, so a changed amount waits in review for the difference. The payee
     * stays as it is: a rule or Jacob may have renamed it, and the bank's
     * own tidying of its merchant name is not worth undoing that.
     */
    public static function followBank(Entry $entry, CarbonInterface $date, int $amount): void
    {
        DB::transaction(function () use ($entry, $date, $amount) {
            $entry->update(['date' => $date->toDateString()]);
            $side = $entry->accountPostings()->first();
            // Inside a line or a transfer, the line then waits for the
            // difference the same way.
            $side?->update(['amount' => $amount]);
        });
    }

    /** The currency an entry's money is in: its account side, or its originals'. */
    public static function currencyOf(Entry $entry): Currency
    {
        $posting = $entry->kind->holdsOriginals()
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
