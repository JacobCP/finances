<?php

namespace App\Support;

use App\Enums\Currency;
use App\Models\Category;
use App\Models\Entry;
use App\Models\Envelope;
use App\Models\Posting;
use Illuminate\Support\Collection;

/**
 * Ma'aser, as .specs/finances.md decides it. The app computes; which income
 * counts and at what rate is always Jacob's choice.
 *
 * An income is an entry with envelope postings in an income category
 * (Posting::income(), so opening balances, corrections, moves and
 * exchanges never count). For each:
 *
 *   due = rate × (income − deduction), rounded half up to the cent,
 *
 * where the rate is the entry's own if it has one, else each posting's
 * category rate (a subcategory without one takes its parent's, a top one
 * without one takes DEFAULT_RATE). A custom amount on the entry replaces the
 * figure. Taken is what moves tied to the income (Ledger::setAsideMaaser)
 * put into a ma'aser envelope; still to take is due − taken.
 */
class Maaser
{
    /** Basis points: 1000 is 10%. Used where no category says otherwise. */
    public const DEFAULT_RATE = 1000;

    /** "10", "10%", "12.5" into basis points. Null unless 0–100% with at most two decimals. */
    public static function parseRate(?string $text): ?int
    {
        $text = str_replace([' ', '%', ','], ['', '', '.'], trim((string) $text));

        if (! preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/', $text, $m)) {
            return null;
        }

        $points = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');

        return $points <= 10000 ? $points : null;
    }

    /** Basis points as "10%", "12.5%". */
    public static function formatRate(int $points): string
    {
        return rtrim(rtrim(sprintf('%d.%02d', intdiv($points, 100), $points % 100), '0'), '.').'%';
    }

    /** A category's rate: its own, else its parent's, else the default. */
    public static function rateOf(?Category $category): int
    {
        return $category?->maaser_rate ?? $category?->parent?->maaser_rate ?? static::DEFAULT_RATE;
    }

    /** Whether the entry is an income: it has envelope postings in an income category. */
    public static function isIncome(Entry $entry): bool
    {
        return Posting::query()->income()->where('entry_id', $entry->id)->exists();
    }

    /**
     * How an income's ma'aser comes out: the income, the deduction, the
     * rate (null when its parts carry different rates), the figure the
     * rate gives, and what is due (the custom amount when there is one).
     *
     * @param  Collection<int, Posting>|null  $postings  its income postings, with category.parent
     * @return array{income: int, deduction: int, rate: int|null, figured: int, due: int, custom: bool}
     */
    public static function figure(Entry $entry, ?Collection $postings = null): array
    {
        $postings ??= Posting::query()->income()->where('entry_id', $entry->id)->with('category.parent')->get();

        $income = (int) $postings->sum('amount');
        $deduction = (int) $entry->maaser_deduction;
        $base = $income - $deduction;
        $rates = $postings->map(fn (Posting $p) => $entry->maaser_rate ?? static::rateOf($p->category));
        $uniform = $rates->unique()->count() <= 1;
        $rate = $uniform ? ($rates->first() ?? $entry->maaser_rate ?? static::DEFAULT_RATE) : null;

        if ($uniform) {
            $figured = static::divide($rate * $base, 10000);
        } else {
            // Each part at its own rate, the deduction spread across them
            // in proportion to their amounts.
            $weighted = $postings->values()->reduce(fn (int $sum, Posting $p, int $i) => $sum + $rates->values()[$i] * $p->amount, 0);
            $figured = $income === 0 ? 0 : (int) round($weighted / 10000 * $base / $income);
        }

        $figured = max(0, $figured);
        $custom = $entry->maaser_amount !== null;

        return [
            'income' => $income,
            'deduction' => $deduction,
            'rate' => $rate,
            'figured' => $figured,
            'due' => $custom ? $entry->maaser_amount : $figured,
            'custom' => $custom,
        ];
    }

    /** What the moves tied to an income have set aside for it. */
    public static function taken(Entry $entry): int
    {
        return (int) Posting::query()
            ->whereIn('entry_id', $entry->setAsides()->select('id'))
            ->where('amount', '>', 0)
            ->sum('amount');
    }

    /**
     * Every income, latest first, with its figures. `$owing` keeps only
     * those with something still to take.
     *
     * @return Collection<int, array{entry: Entry, currency: Currency, income: int, deduction: int, rate: int|null, due: int, custom: bool, taken: int, left: int}>
     */
    public static function incomes(bool $owing = false): Collection
    {
        $postings = Posting::query()->income()->with('category.parent')->get()->groupBy('entry_id');
        if ($postings->isEmpty()) {
            return collect();
        }

        $taken = Posting::query()
            ->join('entries', 'entries.id', '=', 'postings.entry_id')
            ->whereIn('entries.maaser_for_id', $postings->keys())
            ->where('postings.amount', '>', 0)
            ->selectRaw('entries.maaser_for_id as income_id, sum(postings.amount) as total')
            ->groupBy('entries.maaser_for_id')
            ->pluck('total', 'income_id');

        return Entry::query()
            ->whereIn('id', $postings->keys())
            ->orderByDesc('date')->orderByDesc('id')
            ->get()
            ->map(function (Entry $entry) use ($postings, $taken) {
                $parts = $postings[$entry->id];
                $figure = static::figure($entry, $parts);
                $took = (int) ($taken[$entry->id] ?? 0);

                return ['entry' => $entry, 'currency' => $parts->first()->currency] + $figure + ['taken' => $took, 'left' => $figure['due'] - $took];
            })
            ->when($owing, fn (Collection $rows) => $rows->filter(fn (array $row) => $row['left'] > 0))
            ->values();
    }

    /** How many incomes have ma'aser still to take: the nav count. */
    public static function owingCount(): int
    {
        return static::incomes(owing: true)->count();
    }

    /**
     * Due, taken and still to take per currency. Still to take counts only
     * incomes short of their due; one taken past it does not make up for
     * another.
     *
     * @return array<string, array{currency: Currency, due: int, taken: int, left: int}>
     */
    public static function totals(?Collection $incomes = null): array
    {
        $incomes ??= static::incomes();
        $totals = [];

        foreach (Currency::cases() as $currency) {
            $rows = $incomes->where('currency', $currency);
            $totals[$currency->value] = [
                'currency' => $currency,
                'due' => (int) $rows->sum('due'),
                'taken' => (int) $rows->sum('taken'),
                'left' => (int) $rows->sum(fn (array $row) => max(0, $row['left'])),
            ];
        }

        return $totals;
    }

    /**
     * The ma'aser envelopes, each with, per currency, what was set aside
     * into it and what it holds now.
     *
     * @return Collection<int, array{envelope: Envelope, currencies: array<string, array{setAside: int, holds: int}>}>
     */
    public static function envelopes(): Collection
    {
        $envelopes = Envelope::query()->where('is_maaser', true)->orderBy('name')->get();
        $cash = Balances::envelopeCash();

        $setAside = Posting::query()
            ->join('entries', 'entries.id', '=', 'postings.entry_id')
            ->whereNotNull('entries.maaser_for_id')
            ->whereIn('postings.envelope_id', $envelopes->pluck('id'))
            ->where('postings.amount', '>', 0)
            ->selectRaw('postings.envelope_id, postings.currency, sum(postings.amount) as total')
            ->groupBy('postings.envelope_id', 'postings.currency')
            ->get();

        return $envelopes->map(fn (Envelope $envelope) => [
            'envelope' => $envelope,
            'currencies' => collect(Currency::cases())->mapWithKeys(fn (Currency $currency) => [$currency->value => [
                'setAside' => (int) $setAside->where('envelope_id', $envelope->id)->where('currency', $currency)->sum('total'),
                'holds' => $cash[$envelope->id][$currency->value] ?? 0,
            ]])->all(),
        ]);
    }

    /** The envelope an income's ma'aser leaves by default: the one that got most of it. */
    public static function sourceOf(Entry $entry): ?int
    {
        return Posting::query()->income()->where('entry_id', $entry->id)
            ->selectRaw('envelope_id, sum(amount) as total')
            ->groupBy('envelope_id')
            ->orderByDesc('total')
            ->value('envelope_id');
    }

    /** The ma'aser envelope the latest set-aside went into, to fill in the next. */
    public static function lastEnvelope(): ?int
    {
        $last = Posting::query()
            ->whereHas('entry', fn ($entry) => $entry->whereNotNull('maaser_for_id'))
            ->where('amount', '>', 0)
            ->latest('id')
            ->value('envelope_id');

        return $last && Envelope::query()->whereKey($last)->where('is_maaser', true)->exists()
            ? $last
            : Envelope::query()->where('is_maaser', true)->orderBy('name')->value('id');
    }

    /** The envelope the latest covering move came from, to fill in the next. */
    public static function lastCoverEnvelope(): ?int
    {
        return Posting::query()
            ->whereHas('entry', fn ($entry) => $entry->whereNotNull('covers_id'))
            ->where('amount', '<', 0)
            ->latest('id')
            ->value('envelope_id');
    }

    /**
     * What to cover of a payment: "25%" of it, or an amount such as "40".
     * Null when it is neither, or comes to nothing or more than was paid.
     */
    public static function coverAmount(?string $text, int $paid): ?int
    {
        $text = trim((string) $text);
        $paid = abs($paid);

        if (str_ends_with($text, '%')) {
            $points = static::parseRate($text);
            $amount = $points === null ? null : static::divide($paid * $points, 10000);
        } else {
            $amount = Money::parse($text);
        }

        return $amount !== null && $amount > 0 && $amount <= $paid ? $amount : null;
    }

    /** $n / $d rounded half away from zero, in whole numbers. */
    private static function divide(int $n, int $d): int
    {
        return $n >= 0 ? intdiv(2 * $n + $d, 2 * $d) : -intdiv(-2 * $n + $d, 2 * $d);
    }
}
