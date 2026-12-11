<?php

namespace App\Support\Reports;

use App\Enums\Bucket;
use App\Enums\Currency;
use App\Models\InvestmentGroup;
use App\Models\Posting;
use App\Support\Rates;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Balances over time for the charts (.specs/finances.md: envelopes,
 * accounts, investments and net worth). Each point is the balance at the
 * end of a month, the last one today, summed from postings like every
 * balance here. CAD and USD stay apart; combined, USD is turned into CAD at
 * each day's real rate (Rates), a view only.
 *
 * A subject is "networth", "accounts", "account:ID", "envelope:ID",
 * "investments", "group:ID" or "investment:ID". Net worth is every
 * account's balance (Cash) plus the envelopes' Assets and Loans; buckets
 * pick which of the three count, for net worth and an envelope. Net worth
 * for one entity is its accounts only: Assets and Loans are no one's.
 */
class Series
{
    public const RANGES = ['12m' => '12 months', '3y' => '3 years', 'all' => 'All'];

    /**
     * Month-end points, per currency.
     *
     * @param  list<string>  $buckets  of 'cash', 'assets', 'loans'
     * @return array{dates: list<Carbon>, values: array<string, list<int>>}
     */
    public static function monthly(string $subject, array $buckets = ['cash', 'assets', 'loans'], string $range = '12m', ?int $entityId = null, ?Carbon $today = null): array
    {
        $today = $today ?? Carbon::parse(now(config('finances.timezone'))->toDateString());
        $daily = static::dailyChanges($subject, $buckets, $entityId);

        $start = match ($range) {
            '3y' => $today->copy()->subMonthsNoOverflow(35)->startOfMonth(),
            'all' => $daily === [] ? $today->copy()->startOfMonth() : Carbon::parse(min(array_keys($daily)))->startOfMonth(),
            default => $today->copy()->subMonthsNoOverflow(11)->startOfMonth(),
        };

        $dates = [];
        for ($month = $start->copy(); $month->lte($today); $month->addMonthNoOverflow()) {
            $end = $month->copy()->endOfMonth()->startOfDay();
            $dates[] = $end->gt($today) ? $today->copy() : $end;
        }

        ksort($daily);
        $values = [];
        $running = [];
        $days = array_keys($daily);
        $i = 0;
        foreach ($dates as $date) {
            $limit = $date->toDateString();
            while ($i < count($days) && $days[$i] <= $limit) {
                foreach ($daily[$days[$i]] as $code => $amount) {
                    $running[$code] = ($running[$code] ?? 0) + $amount;
                }
                $i++;
            }
            foreach (Currency::cases() as $currency) {
                $values[$currency->value][] = $running[$currency->value] ?? 0;
            }
        }

        // A currency that never moved for this subject has no chart.
        $seen = [];
        foreach ($daily as $changes) {
            $seen += array_fill_keys(array_keys($changes), true);
        }
        $values = array_filter($values, fn (string $code) => isset($seen[$code]), ARRAY_FILTER_USE_KEY);

        return ['dates' => $dates, 'values' => $values];
    }

    /**
     * The same points as one CAD figure each, at that day's rate. A point
     * with no rate kept on or before it is null.
     *
     * @param  array{dates: list<Carbon>, values: array<string, list<int>>}  $series
     * @return list<int|null>
     */
    public static function combined(array $series): array
    {
        $rates = Rates::onEach($series['dates']);
        $out = [];
        foreach ($series['dates'] as $i => $date) {
            $usd = $series['values']['USD'][$i] ?? 0;
            $cad = $series['values']['CAD'][$i] ?? 0;
            $rate = $rates[$date->toDateString()] ?? null;
            $out[] = $usd === 0 ? $cad : ($rate === null ? null : Rates::inCad($cad, $usd, $rate));
        }

        return $out;
    }

    /**
     * Net change per day and currency for the subject.
     *
     * @param  list<string>  $buckets
     * @return array<string, array<string, int>> day => code => cents
     */
    public static function dailyChanges(string $subject, array $buckets, ?int $entityId = null): array
    {
        [$type, $id] = array_pad(explode(':', $subject, 2), 2, null);
        $id = is_numeric($id) ? (int) $id : null;
        $buckets = array_values(array_intersect(['cash', 'assets', 'loans'], $buckets));

        $query = Posting::query()->join('entries', 'entries.id', '=', 'postings.entry_id');

        $ok = match ($type) {
            'networth' => $query->where(function (Builder $q) use ($buckets, $entityId) {
                $q->whereRaw('1 = 0');
                if (in_array('cash', $buckets, true)) {
                    $q->orWhere(fn (Builder $a) => $a->whereNotNull('postings.account_id')
                        ->when($entityId, fn ($w) => $w->whereIn('postings.account_id', fn ($s) => $s->select('id')->from('accounts')->where('entity_id', $entityId))));
                }
                // Assets and Loans belong to envelopes, not to anyone's
                // accounts, so one entity's net worth is its accounts alone.
                $holding = $entityId ? [] : array_values(array_intersect(['assets', 'loans'], $buckets));
                if ($holding !== []) {
                    $q->orWhere(fn (Builder $e) => $e->whereNotNull('postings.envelope_id')->whereIn('postings.bucket', $holding));
                }
            }),
            'accounts' => $query->whereNotNull('postings.account_id')
                ->when($entityId, fn ($w) => $w->whereIn('postings.account_id', fn ($s) => $s->select('id')->from('accounts')->where('entity_id', $entityId))),
            'account' => $id ? $query->where('postings.account_id', $id) : null,
            'envelope' => $id ? $query->where('postings.envelope_id', $id)->whereIn('postings.bucket', $buckets === [] ? ['none'] : $buckets) : null,
            'investments' => $query->whereNotNull('entries.investment_id')->where('postings.bucket', Bucket::Assets->value),
            'group' => $id ? $query->where('postings.bucket', Bucket::Assets->value)
                ->whereIn('entries.investment_id', InvestmentGroup::find($id)?->investments()->pluck('investments.id')->all() ?? []) : null,
            'investment' => $id ? $query->where('entries.investment_id', $id)->where('postings.bucket', Bucket::Assets->value) : null,
            default => null,
        };
        if ($ok === null) {
            return [];
        }

        $out = [];
        foreach ($query->selectRaw('entries.date as day, postings.currency as code, sum(postings.amount) as total')
            ->groupBy('entries.date', 'postings.currency')->toBase()->get() as $row) {
            $day = substr((string) $row->day, 0, 10);
            $out[$day][(string) $row->code] = ($out[$day][(string) $row->code] ?? 0) + (int) $row->total;
        }

        return $out;
    }
}
