<?php

namespace App\Support\Reports;

use App\Enums\EntryKind;
use App\Enums\InvestmentRole;
use App\Models\InvestmentGroup;
use App\Models\Posting;
use Illuminate\Support\Carbon;

/**
 * The investment cash-flow report (.specs/finances.md): the money that
 * moved through investments' linked transactions, by month, quarter or
 * year, for one investment, a group or all of them. Each figure is the
 * money as it moved on the account, the way Investments::returns reads it:
 * capital in and expenses are money out, capital returned and income money
 * back. Valuations and openings move no money and are left out.
 */
class CashFlow
{
    public const PERIODS = ['month' => 'Month', 'quarter' => 'Quarter', 'year' => 'Year'];

    /**
     * Per currency, latest period first.
     *
     * @return array<string, array{rows: list<array{period: string, capitalIn: int, returned: int, income: int, expenses: int, net: int}>, total: array{capitalIn: int, returned: int, income: int, expenses: int, net: int}}>
     */
    public static function report(string $period = 'month', ?int $investmentId = null, ?int $groupId = null): array
    {
        $period = array_key_exists($period, self::PERIODS) ? $period : 'month';

        $query = Posting::query()
            ->join('entries', 'entries.id', '=', 'postings.entry_id')
            ->whereNotNull('postings.account_id')
            ->whereNotNull('entries.investment_id')
            ->whereNotNull('entries.investment_role')
            ->whereNotIn('entries.kind', [EntryKind::Opening->value, EntryKind::Revaluation->value])
            ->selectRaw('entries.date as day, entries.investment_role as role, postings.currency as code, sum(postings.amount) as total')
            ->groupBy('entries.date', 'entries.investment_role', 'postings.currency');

        if ($investmentId !== null) {
            $query->where('entries.investment_id', $investmentId);
        } elseif ($groupId !== null) {
            $ids = InvestmentGroup::find($groupId)?->investments()->pluck('investments.id')->all() ?? [];
            $query->whereIn('entries.investment_id', $ids);
        }

        $blank = ['capitalIn' => 0, 'returned' => 0, 'income' => 0, 'expenses' => 0, 'net' => 0];
        $out = [];

        foreach ($query->toBase()->get() as $row) {
            $date = Carbon::parse(substr((string) $row->day, 0, 10));
            $key = static::key($date, $period);
            $code = (string) $row->code;
            $money = (int) $row->total;

            $out[$code]['rows'][$key] ??= ['period' => static::label($date, $period)] + $blank;
            $out[$code]['total'] ??= $blank;

            $column = match (InvestmentRole::tryFrom((string) $row->role)) {
                InvestmentRole::CapitalIn => ['capitalIn', -$money],
                InvestmentRole::CapitalReturned => ['returned', $money],
                InvestmentRole::Income => ['income', $money],
                InvestmentRole::Expense => ['expenses', -$money],
                default => null,
            };
            if ($column === null) {
                continue;
            }

            foreach (['rows', 'total'] as $where) {
                $target = &$out[$code][$where];
                if ($where === 'rows') {
                    $target = &$target[$key];
                }
                $target[$column[0]] += $column[1];
                $target['net'] += $money;
                unset($target);
            }
        }

        ksort($out);
        foreach ($out as $code => $data) {
            krsort($data['rows']);
            $out[$code]['rows'] = array_values($data['rows']);
        }

        return $out;
    }

    /** A sortable key for the period a day falls in. */
    public static function key(Carbon $date, string $period): string
    {
        return match ($period) {
            'year' => $date->format('Y'),
            'quarter' => $date->format('Y').'-Q'.$date->quarter,
            default => $date->format('Y-m'),
        };
    }

    /** "Dec 2026", "Q4 2026", "2026". */
    public static function label(Carbon $date, string $period): string
    {
        return match ($period) {
            'year' => $date->format('Y'),
            'quarter' => 'Q'.$date->quarter.' '.$date->format('Y'),
            default => $date->format('M Y'),
        };
    }
}
