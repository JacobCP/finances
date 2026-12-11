<?php

namespace App\Support;

use App\Enums\EntryKind;
use App\Models\Account;
use App\Models\Envelope;
use App\Models\Posting;
use Illuminate\Support\Collection;

/**
 * Reads a line typed in the command bar: `84.20 Kroger Month Money`.
 *
 *   amount    first, always. Money out unless it starts with +.
 *   envelope  the longest run of words at the end that names an envelope.
 *             None named, and the entry waits to be placed.
 *   account   any run of words naming an account ("Amex", or "Cash USD"
 *             when two share a name). None named, and it is the account the
 *             last transaction used.
 *   payee     whatever is left.
 *
 * Names match whole words, ignoring case. Nothing is guessed from part of a
 * word, so a typo is said back rather than filed somewhere wrong.
 */
class EntryLine
{
    public function __construct(
        public readonly int $amount,
        public readonly ?string $payee,
        public readonly Account $account,
        public readonly ?Envelope $envelope,
    ) {}

    /**
     * @return self|string the entry, or what to do about the line
     */
    public static function parse(string $line): self|string
    {
        $words = preg_split('/\s+/', trim($line), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $amount = Money::parse(array_shift($words));
        if ($amount === null) {
            return 'Start with the amount, such as 84.20 Kroger Month Money.';
        }
        if ($amount === 0) {
            return 'The amount is zero. Type what was spent or received.';
        }
        // Money out unless marked in: "84.20 Kroger" is a purchase.
        $sign = str_starts_with(trim($line), '+') ? 1 : -1;
        $amount = $sign * abs($amount);

        $envelope = null;
        // Grouped, not keyed: two names that differ only by case would
        // otherwise leave one of them silently unreachable.
        $envelopes = Envelope::query()->orderBy('id')->get()->groupBy(fn (Envelope $e) => Name::key($e->name));
        for ($take = count($words); $take >= 1; $take--) {
            $name = Name::key(implode(' ', array_slice($words, -$take)));
            if ($envelopes->has($name)) {
                if ($envelopes[$name]->count() > 1) {
                    return "Two envelopes are called {$envelopes[$name]->first()->name}. Rename one under Envelopes, then type the line again.";
                }
                $envelope = $envelopes[$name]->first();
                $words = array_slice($words, 0, -$take);
                break;
            }
        }

        $account = static::findAccount($words);
        if (is_string($account)) {
            return $account;
        }

        $payee = trim(implode(' ', $words));

        return new self($amount, $payee === '' ? null : $payee, $account, $envelope);
    }

    /**
     * Take the account's name out of the words, or fall back to the account
     * the last transaction used.
     *
     * @param  list<string>  $words
     */
    private static function findAccount(array &$words): Account|string
    {
        $accounts = Account::query()->get();

        if ($accounts->isEmpty()) {
            return 'Add an account first, under Accounts. Entries are recorded against one.';
        }

        /** @var Collection<string, Collection<int, Account>> $names */
        $names = collect();
        foreach ($accounts as $account) {
            foreach ([$account->name, $account->name.' '.$account->currency->value] as $name) {
                $key = Name::key($name);
                $names[$key] = ($names[$key] ?? collect())->push($account);
            }
        }

        for ($length = count($words); $length >= 1; $length--) {
            for ($start = 0; $start + $length <= count($words); $start++) {
                $key = Name::key(implode(' ', array_slice($words, $start, $length)));
                if (! $names->has($key)) {
                    continue;
                }
                $matches = $names[$key];
                if ($matches->count() > 1) {
                    $first = $matches->first();

                    return "Two accounts are called {$first->name}. Add the currency, such as {$first->name} {$first->currency->value}.";
                }
                array_splice($words, $start, $length);

                return $matches->first();
            }
        }

        $lastUsed = Posting::query()
            ->whereNotNull('account_id')
            ->whereHas('entry', fn ($entry) => $entry->where('kind', EntryKind::Transaction))
            // By entry, not posting: editing an old transaction rewrites its
            // postings, and that must not make its account the latest.
            ->orderByDesc('entry_id')
            ->value('account_id');

        if ($lastUsed) {
            return $accounts->firstWhere('id', $lastUsed);
        }

        if ($accounts->count() === 1) {
            return $accounts->first();
        }

        return 'Name the account too, such as 84.20 Kroger '.$accounts->first()->name.' Month Money.';
    }
}
