<?php

namespace App\Support;

use App\Enums\Bucket;
use App\Enums\Currency;
use App\Enums\EntryKind;
use App\Enums\InvestmentRole;
use App\Models\Commitment;
use App\Models\Entry;
use App\Models\Investment;
use App\Models\Posting;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What an investment is worth and what it has returned, summed from its
 * entries at the moment it is asked (.specs/finances.md, Investments).
 *
 *   value         = its Assets: opening value + capital in − capital
 *                   returned + every change in value
 *   put in        = opening value + capital in
 *   cash flow     = income − expenses
 *   appreciation  = value + capital returned − put in
 *   profit        = cash flow + appreciation
 *
 * Each % is of what was put in. The annualized return is the XIRR of the
 * money out and back, with the value as if taken out on the day asked
 * (the sale day once sold). Its cash-flow part is the XIRR with the value
 * held at what is still in (put in − returned), so no appreciation; the
 * appreciation part is the rest. An opening value counts as money put in
 * on its date: it is where the return starts, never part of it.
 */
class Investments
{
    /** An investment's value, as of the end of a day if one is given. */
    public static function value(Investment $investment, ?CarbonInterface $asOf = null): int
    {
        return (int) Posting::query()
            ->where('bucket', Bucket::Assets)
            ->whereHas('entry', fn ($entry) => $entry
                ->where('investment_id', $investment->id)
                ->when($asOf, fn ($q) => $q->whereDate('date', '<=', $asOf)))
            ->sum('amount');
    }

    /**
     * Every investment's value now, keyed by investment id.
     *
     * @return Collection<int, int>
     */
    public static function values(): Collection
    {
        return Posting::query()
            ->join('entries', 'entries.id', '=', 'postings.entry_id')
            ->whereNotNull('entries.investment_id')
            ->where('postings.bucket', Bucket::Assets)
            ->selectRaw('entries.investment_id as investment_id, sum(postings.amount) as total')
            ->groupBy('entries.investment_id')
            ->pluck('total', 'investment_id')
            ->map(fn ($total) => (int) $total);
    }

    /**
     * The return so far (or at sale), with the itemized lines under it.
     *
     * @return array{asOf: Carbon, sold: bool, value: int, putIn: int, opening: int, capitalIn: int, returned: int, income: int, expenses: int, cashFlow: int, appreciation: int, profit: int, totalPct: float|null, cashFlowPct: float|null, appreciationPct: float|null, xirr: float|null, cashFlowXirr: float|null, appreciationXirr: float|null, lines: Collection<int, array{entry: Entry, what: string, amount: int}>}
     */
    public static function returns(Investment $investment, ?CarbonInterface $today = null): array
    {
        $today = Carbon::parse(($today ?? now(config('finances.timezone')))->toDateString());
        $sold = $investment->sold_on !== null && $investment->sold_on->lte($today);
        // Once sold, the return runs to the sale's valuation, which stays
        // after any proceeds that came in after the day of sale.
        $saleDate = $sold ? Entry::query()->where('investment_id', $investment->id)
            ->where('kind', EntryKind::Revaluation)->where('payee', Ledger::SOLD)->max('date') : null;
        $asOf = $sold ? Carbon::parse(max($investment->sold_on->toDateString(), $saleDate ? substr((string) $saleDate, 0, 10) : '')) : $today;

        $entries = Entry::query()
            ->where('investment_id', $investment->id)
            ->whereDate('date', '<=', $asOf)
            ->with('postings')
            ->orderBy('date')->orderBy('id')
            ->get();

        $lines = collect();
        $flows = [];
        $totals = ['opening' => 0, 'capitalIn' => 0, 'returned' => 0, 'income' => 0, 'expenses' => 0];
        $value = 0;

        foreach ($entries as $entry) {
            $value += (int) $entry->postings->where('bucket', Bucket::Assets)->sum('amount');

            if ($entry->kind === EntryKind::Opening) {
                $amount = (int) $entry->postings->sum('amount');
                $totals['opening'] += $amount;
                $flows[] = [$entry->date, -$amount];
                $lines->push(['entry' => $entry, 'what' => 'Where the return starts', 'amount' => $amount]);

                continue;
            }

            if ($entry->kind === EntryKind::Revaluation) {
                $lines->push(['entry' => $entry, 'what' => $entry->payee === Ledger::SOLD ? 'What was left of its value, at the sale' : 'Change in value', 'amount' => (int) $entry->postings->sum('amount')]);

                continue;
            }

            // The money as it moved on the account: out negative.
            $money = (int) $entry->postings->whereNotNull('account_id')->sum('amount');
            match ($entry->investment_role) {
                InvestmentRole::CapitalIn => $totals['capitalIn'] -= $money,
                InvestmentRole::CapitalReturned => $totals['returned'] += $money,
                InvestmentRole::Income => $totals['income'] += $money,
                InvestmentRole::Expense => $totals['expenses'] -= $money,
                default => null,
            };
            $flows[] = [$entry->date, $money];
            $lines->push(['entry' => $entry, 'what' => $entry->investment_role?->getLabel() ?? 'Linked', 'amount' => $money]);
        }

        $putIn = $totals['opening'] + $totals['capitalIn'];
        $cashFlow = $totals['income'] - $totals['expenses'];
        $appreciation = $value + $totals['returned'] - $putIn;
        $profit = $cashFlow + $appreciation;
        $pct = fn (int $part) => $putIn > 0 ? $part / $putIn * 100 : null;

        $xirr = static::xirr([...$flows, [$asOf, $value]]);
        $cashFlowXirr = static::xirr([...$flows, [$asOf, $putIn - $totals['returned']]]);

        return [
            'asOf' => $asOf,
            'sold' => $sold,
            'value' => $value,
            'putIn' => $putIn,
            ...$totals,
            'cashFlow' => $cashFlow,
            'appreciation' => $appreciation,
            'profit' => $profit,
            'totalPct' => $pct($profit),
            'cashFlowPct' => $pct($cashFlow),
            'appreciationPct' => $pct($appreciation),
            'xirr' => $xirr,
            'cashFlowXirr' => $cashFlowXirr,
            'appreciationXirr' => $xirr !== null && $cashFlowXirr !== null ? $xirr - $cashFlowXirr : null,
            'lines' => $lines->reverse()->values(),
        ];
    }

    /**
     * The annualized return of dated money out (negative) and back
     * (positive), as a fraction: 0.08 is 8% a year. Null when there is
     * no money both ways, it spans less than a day, or no rate fits.
     *
     * @param  list<array{0: CarbonInterface, 1: int}>  $flows
     */
    public static function xirr(array $flows): ?float
    {
        $flows = array_values(array_filter($flows, fn (array $f) => $f[1] !== 0));
        if ($flows === []) {
            return null;
        }

        $amounts = array_column($flows, 1);
        if (min($amounts) >= 0 || max($amounts) <= 0) {
            return null;
        }

        $start = min(array_map(fn (array $f) => $f[0]->getTimestamp(), $flows));
        $years = array_map(fn (array $f) => ($f[0]->getTimestamp() - $start) / 86400 / 365, $flows);
        if (max($years) * 365 < 1) {
            return null;
        }

        $npv = function (float $rate) use ($amounts, $years): float {
            $sum = 0.0;
            foreach ($amounts as $i => $amount) {
                $sum += $amount / (1 + $rate) ** $years[$i];
            }

            return $sum;
        };

        // Bisection between a near-total loss and a thousandfold gain: slow
        // beside Newton's method, but it never wanders off.
        $low = -0.999999;
        $high = 1000.0;
        $atLow = $npv($low);
        if ($atLow * $npv($high) > 0) {
            return null;
        }

        for ($i = 0; $i < 200 && $high - $low > 1e-10; $i++) {
            $mid = ($low + $high) / 2;
            $atMid = $npv($mid);
            if ($atMid === 0.0) {
                return $mid;
            }
            if (($atMid < 0) === ($atLow < 0)) {
                [$low, $atLow] = [$mid, $atMid];
            } else {
                $high = $mid;
            }
        }

        return ($low + $high) / 2;
    }

    /**
     * What is promised and not yet paid, per envelope and currency.
     *
     * @return array<int, array<string, int>>
     */
    public static function promised(): array
    {
        $promised = [];

        Commitment::query()
            ->whereNull('entry_id')->whereNull('settled_on')
            ->join('investments', 'investments.id', '=', 'commitments.investment_id')
            ->selectRaw('investments.envelope_id as envelope_id, investments.currency as currency, sum(commitments.amount) as total')
            ->groupBy('investments.envelope_id', 'investments.currency')
            ->get()
            ->each(function ($row) use (&$promised) {
                $promised[$row->envelope_id][$row->currency] = (int) $row->total;
            });

        return $promised;
    }

    /**
     * The investment's earnings that are income for ma'aser (its income
     * transactions and valuations in an income category), each with what
     * is due, taken and still to take, and the sums.
     *
     * @return array{rows: Collection<int, array{entry: Entry, due: int, taken: int, left: int, income: int}>, income: int, due: int, taken: int, left: int}
     */
    public static function maaser(Investment $investment): array
    {
        $postings = Posting::query()->income()
            ->whereHas('entry', fn ($entry) => $entry->where('investment_id', $investment->id))
            ->with('category.parent')
            ->get()
            ->groupBy('entry_id');

        $rows = Entry::query()->whereIn('id', $postings->keys())->orderByDesc('date')->orderByDesc('id')->get()
            ->map(function (Entry $entry) use ($postings) {
                $figure = Maaser::figure($entry, $postings[$entry->id]);
                $taken = Maaser::taken($entry);

                return ['entry' => $entry, 'income' => $figure['income'], 'due' => $figure['due'], 'taken' => $taken, 'left' => $figure['due'] - $taken];
            });

        return [
            'rows' => $rows,
            'income' => (int) $rows->sum('income'),
            'due' => (int) $rows->sum('due'),
            'taken' => (int) $rows->sum('taken'),
            'left' => (int) $rows->sum(fn (array $row) => max(0, $row['left'])),
        ];
    }

    /** A fraction as "8.4%", or "–" when there is none. */
    public static function percent(?float $fraction, bool $alreadyPercent = false): string
    {
        if ($fraction === null) {
            return '–';
        }
        // Rounded first, so a rate a hair below zero reads 0.0%, not −0.0%.
        $value = round($alreadyPercent ? $fraction : $fraction * 100, 1);

        return ($value < 0 ? '−' : '').number_format(abs($value), 1).'%';
    }

    /**
     * What the loans linked to an investment still owe, in its currency, as
     * a positive amount; and its equity, value less that.
     *
     * @return array{owed: int, equity: int}
     */
    public static function equity(Investment $investment, int $value): array
    {
        $owed = -Loans::balanceOf($investment->loans()->where('currency', $investment->currency)->pluck('id')->all());

        return ['owed' => $owed, 'equity' => $value - $owed];
    }

    /** The currency every investment in the list shares, or null. */
    public static function sharedCurrency(Collection $investments): ?Currency
    {
        $currencies = $investments->pluck('currency')->unique();

        return $currencies->count() === 1 ? $currencies->first() : null;
    }
}
