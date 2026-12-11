<?php

namespace App\Support;

use App\Enums\Currency;
use App\Models\Account;
use App\Models\Commitment;
use App\Models\Entry;
use App\Models\Envelope;
use App\Models\Todo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The main screen's figures (.specs/design.md, the Overview): every
 * envelope's balances for the table, and the Needs you rows. A row exists
 * only while something is owed.
 */
class Overview
{
    /** Days ahead a promised payment shows in Needs you. */
    public const COMMITMENT_DAYS = 30;

    /**
     * Every envelope with its Cash per currency, Assets and Loans, and the
     * totals, as the envelopes table shows them.
     *
     * @return array{envelopes: Collection<int, Envelope>, cash: array<int, array<string, int>>, holdings: array<int, array<string, array<string, int>>>, totals: array<string, int>, assetTotals: array<string, int>, hasAssets: bool, hasLoans: bool}
     */
    public static function envelopes(): array
    {
        $cash = Balances::envelopeCash();
        $holdings = Balances::envelopeHoldings();

        $totals = [];
        foreach (Currency::cases() as $currency) {
            $totals[$currency->value] = array_sum(array_map(fn ($row) => $row[$currency->value] ?? 0, $cash));
        }

        $assetTotals = [];
        foreach ($holdings as $row) {
            foreach ($row['assets'] ?? [] as $code => $amount) {
                $assetTotals[$code] = ($assetTotals[$code] ?? 0) + $amount;
            }
        }
        ksort($assetTotals);

        return [
            'envelopes' => Envelope::query()->orderBy('name')->get(),
            'cash' => $cash,
            'holdings' => $holdings,
            'totals' => $totals,
            'assetTotals' => $assetTotals,
            'hasAssets' => collect($holdings)->contains(fn ($row) => isset($row['assets'])),
            'hasLoans' => collect($holdings)->contains(fn ($row) => isset($row['loans'])),
        ];
    }

    /**
     * What needs Jacob, most pressing first: transactions to place,
     * accounts the books disagree with, ma'aser still to take, overspent
     * envelopes, promised payments falling due, and to-dos due this week.
     *
     * `amounts` are [cents, currency code, tone]: tone is 'flag' for an
     * imbalance, 'alert' for a negative, null otherwise. `when` replaces the
     * amount with a day. `key` is the keycap shown on the row, if any.
     *
     * @return list<array{id: string, title: string, reason: string, amounts: list<array{0: int, 1: string, 2: string|null}>, when: string|null, key: string|null, url: string}>
     */
    public static function needsYou(): array
    {
        $rows = [];
        $today = Carbon::parse(now(config('finances.timezone'))->toDateString());

        // Transactions waiting for an envelope, and what they leave unplaced.
        $waiting = Entry::query()->waiting()->with('postings')->get();
        if ($waiting->isNotEmpty()) {
            $byCurrency = [];
            foreach ($waiting as $entry) {
                $code = rescue(fn () => Ledger::currencyOf($entry)->value, null, false);
                if ($code !== null) {
                    $byCurrency[$code] = ($byCurrency[$code] ?? 0) + $entry->toPlace();
                }
            }
            ksort($byCurrency);
            $codes = array_keys(array_filter($byCurrency));
            $n = $waiting->count();
            $rows[] = [
                'id' => 'review',
                'title' => 'Place '.$n.' '.($n === 1 ? 'transaction' : 'new transactions'),
                'reason' => $codes === []
                    ? 'Pick an envelope for each'
                    : implode(' and ', $codes).' won’t balance until '.($n === 1 ? 'it is' : 'these are').' placed',
                'amounts' => array_map(fn ($code) => [$byCurrency[$code], $code, 'flag'], $codes),
                'when' => null,
                'key' => 'r',
                'url' => route('review'),
            ];
        }

        // Accounts whose books disagree with the bank or a counted balance.
        $off = Reconciliation::differences();
        if ($off !== []) {
            $accounts = Account::query()->whereIn('id', array_keys($off))->orderBy('name')->get();
            foreach ($accounts as $account) {
                $rows[] = [
                    'id' => 'account-'.$account->id,
                    'title' => $account->name.' doesn’t match its balance',
                    'reason' => 'Find the missing entry, or record a correction',
                    'amounts' => [[$off[$account->id], $account->currency->value, 'flag']],
                    'when' => null,
                    'key' => null,
                    'url' => route('accounts.show', $account),
                ];
            }
        }

        // Ma'aser still to take.
        $owing = Maaser::incomes(owing: true);
        if ($owing->isNotEmpty()) {
            $left = array_filter(array_map(fn ($t) => $t['left'], Maaser::totals($owing)));
            $months = $owing->map(fn ($row) => $row['entry']->date->format('Y-m'))->unique();
            $n = $owing->count();
            $rows[] = [
                'id' => 'maaser',
                'title' => 'Take ma’aser',
                'reason' => 'From '.$n.' '.($months->count() === 1 ? $owing->first()['entry']->date->format('F').' ' : '').($n === 1 ? 'income' : 'incomes'),
                'amounts' => array_map(fn ($code) => [$left[$code], $code, null], array_keys($left)),
                'when' => null,
                'key' => 't',
                'url' => route('maaser'),
            ];
        }

        // Overspent envelopes: Cash below zero in a currency.
        $cash = Balances::envelopeCash();
        $negative = Envelope::query()->orderBy('name')->get()
            ->filter(fn (Envelope $e) => collect($cash[$e->id] ?? [])->contains(fn ($c) => $c < 0));
        foreach ($negative as $envelope) {
            foreach ($cash[$envelope->id] as $code => $amount) {
                if ($amount >= 0) {
                    continue;
                }
                $rows[] = [
                    'id' => 'overspent-'.$envelope->id.'-'.$code,
                    'title' => $envelope->name.' is overspent',
                    'reason' => 'Move money in, or leave it negative',
                    'amounts' => [[$amount, $code, 'alert']],
                    'when' => null,
                    'key' => 'm',
                    'url' => route('moves.create', ['to' => $envelope->id, 'currency' => $code, 'amount' => Money::input(-$amount)]),
                ];
            }
        }

        // Promised payments falling due within the month, or past due.
        $commitments = Commitment::query()
            ->whereNull('entry_id')->whereNull('settled_on')->whereNotNull('due_on')
            ->whereDate('due_on', '<=', $today->copy()->addDays(self::COMMITMENT_DAYS))
            ->with('investment')->orderBy('due_on')->get();
        foreach ($commitments as $commitment) {
            $past = $commitment->due_on->lt($today);
            $rows[] = [
                'id' => 'commitment-'.$commitment->id,
                'title' => $commitment->investment->name.': '.($commitment->description ?: 'a promised payment').($past ? ' is past due' : ' is due'),
                'reason' => ($past ? 'Was due ' : 'Due ').$commitment->due_on->format('M j').'. Record the payment, or mark it settled',
                'amounts' => [[$commitment->amount, $commitment->investment->currency->value, null]],
                'when' => null,
                'key' => null,
                'url' => route('investments.show', $commitment->investment_id),
            ];
        }

        // To-dos due this week, overdue included.
        $todos = Todo::query()->dueSoon()->orderBy('due_on')->orderBy('id')->get();
        if ($todos->isNotEmpty()) {
            $n = $todos->count();
            $overdue = $todos->filter(fn (Todo $t) => $t->due_on->lt($today))->count();
            $rows[] = [
                'id' => 'todos',
                'title' => $n.' '.($n === 1 ? 'to-do' : 'to-dos').' due this week'.($overdue ? ', '.$overdue.' overdue' : ''),
                'reason' => $todos->take(3)->pluck('title')->implode('; ').($n > 3 ? '; and '.($n - 3).' more' : ''),
                'amounts' => [],
                'when' => $todos->first()->due_on->format('M j'),
                'key' => 'd',
                'url' => route('todos'),
            ];
        }

        return $rows;
    }
}
