<?php

namespace App\Support;

use App\Enums\Currency;
use App\Models\Entry;
use App\Models\ExchangeRate;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The day's real rate, CAD per USD, for combined CAD/USD views only
 * (.specs/finances.md: a view, at the day's real rate, never a fixed one).
 * Taken from the Bank of Canada's daily average, which needs no key. A day
 * with no published rate (a weekend, a holiday) uses the latest before it.
 *
 * Integrations degrade: if the bank can't be reached, nothing is written
 * and combined views say they have no rate yet; the books never depend on
 * it.
 */
class Rates
{
    public const SOURCE = 'https://www.bankofcanada.ca/valet/observations/FXUSDCAD/json';

    /**
     * Ask for every published day from $from (by default the day after the
     * latest kept, or the first entry's day) and keep them. Returns how many
     * days were written; zero when the bank could not be reached.
     */
    public static function fetch(?CarbonInterface $from = null): int
    {
        $from ??= static::nextNeeded();

        try {
            $response = Http::timeout(20)->acceptJson()->get(self::SOURCE, ['start_date' => $from->toDateString()]);
        } catch (Throwable $e) {
            Log::warning('Exchange rates not fetched: '.$e->getMessage());

            return 0;
        }

        if (! $response->successful()) {
            Log::warning('Exchange rates not fetched: the Bank of Canada answered '.$response->status().'.');

            return 0;
        }

        $written = 0;
        foreach ((array) $response->json('observations', []) as $row) {
            $date = $row['d'] ?? null;
            $rate = Rate::parse((string) ($row['FXUSDCAD']['v'] ?? ''));
            if (! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $rate === null) {
                continue;
            }
            // Matched by day, since the column comes back with a time on
            // some databases and an exact match would insert a second row.
            $kept = ExchangeRate::query()->whereDate('date', $date)->first();
            $kept ? $kept->update(['rate' => $rate]) : ExchangeRate::query()->create(['date' => $date, 'rate' => $rate]);
            $written++;
        }

        return $written;
    }

    /** The day to start from: after the latest rate kept, else the first entry's day, else a year ago. */
    public static function nextNeeded(): Carbon
    {
        $latest = ExchangeRate::query()->max('date');
        if ($latest) {
            return Carbon::parse(substr((string) $latest, 0, 10))->addDay();
        }

        $first = Entry::query()->min('date');

        return $first ? Carbon::parse(substr((string) $first, 0, 10)) : now()->subYear()->startOfDay();
    }

    /** The rate for a day: that day's, else the latest before it. Null when none is kept. */
    public static function on(CarbonInterface $date): ?int
    {
        return ExchangeRate::query()->whereDate('date', '<=', $date)->orderByDesc('date')->value('rate');
    }

    /**
     * Rates for many days at once, each the latest on or before it.
     *
     * @param  list<CarbonInterface>  $dates  in any order
     * @return array<string, int|null> keyed by Y-m-d
     */
    public static function onEach(array $dates): array
    {
        if ($dates === []) {
            return [];
        }

        $last = max(array_map(fn ($d) => $d->toDateString(), $dates));
        $kept = ExchangeRate::query()->whereDate('date', '<=', $last)->orderBy('date')
            ->get(['date', 'rate'])
            ->map(fn ($r) => [$r->date->toDateString(), $r->rate])->all();

        $out = [];
        foreach ($dates as $date) {
            $day = $date->toDateString();
            $found = null;
            foreach ($kept as [$keptDay, $rate]) {
                if ($keptDay > $day) {
                    break;
                }
                $found = $rate;
            }
            $out[$day] = $found;
        }

        return $out;
    }

    /** CAD and USD cents as one CAD figure at a rate. */
    public static function inCad(int $cad, int $usd, int $rate): int
    {
        return $cad + Rate::convert($usd, Currency::USD, $rate);
    }
}
