<?php

namespace App\Support;

use App\Enums\EntryKind;
use App\Models\Account;
use App\Models\Entry;
use App\Models\Rule;
use Illuminate\Support\Collection;

/**
 * Which rule places a new transaction (.specs/finances.md: only rules assign
 * on their own). When several match, the most particular wins: one naming
 * the account before one for every account, one naming a direction before
 * one for either, then the longest match, then the oldest.
 *
 * Load once per batch: `new Rules` reads every rule, and `for()` only
 * compares, so an import of a thousand lines asks the database once.
 */
class Rules
{
    /** @var Collection<int, Rule> */
    private Collection $rules;

    public function __construct()
    {
        $this->rules = Rule::query()->get()->sortBy([
            fn (Rule $a, Rule $b) => ($a->account_id === null) <=> ($b->account_id === null),
            fn (Rule $a, Rule $b) => ($a->direction === 'any') <=> ($b->direction === 'any'),
            fn (Rule $a, Rule $b) => mb_strlen($b->match) <=> mb_strlen($a->match),
            fn (Rule $a, Rule $b) => $a->id <=> $b->id,
        ])->values();
    }

    public function for(Account $account, ?string $payee, int $amount): ?Rule
    {
        return $this->rules->first(fn (Rule $rule) => $rule->matches($account->id, $payee, $amount));
    }

    /**
     * The splits a rule makes: all of the amount in its envelope.
     *
     * @return list<array{envelope_id: int, amount: int, category_id: int|null}>
     */
    public static function splits(?Rule $rule, int $amount): array
    {
        return $rule ? [['envelope_id' => $rule->envelope_id, 'amount' => $amount, 'category_id' => $rule->category_id]] : [];
    }

    /**
     * Run the rules over everything waiting in review that has no envelope
     * side yet, and place what they match. Returns how many were placed.
     */
    public function applyToWaiting(): int
    {
        $placed = 0;

        Entry::query()->waiting()
            ->where('kind', EntryKind::Transaction)
            ->whereDoesntHave('envelopePostings')
            ->with('postings.account')
            ->get()
            ->each(function (Entry $entry) use (&$placed) {
                $side = $entry->postings->whereNotNull('account_id')->first();
                $rule = $side ? $this->for($side->account, $entry->payee, $side->amount) : null;
                if (! $rule) {
                    return;
                }

                if ($rule->payee) {
                    $entry->update(['payee' => $rule->payee]);
                }
                Ledger::place($entry, $rule->envelope_id, $rule->category_id);
                $placed++;
            });

        return $placed;
    }
}
