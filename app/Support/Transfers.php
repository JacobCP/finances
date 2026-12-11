<?php

namespace App\Support;

use App\Enums\EntryKind;
use App\Models\Entry;
use App\Models\Posting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Transfers between Jacob's own accounts arrive as two bank transactions
 * that he matches (.specs/finances.md). This finds the pairs worth offering:
 * money out of one account and the same amount into another, in the same
 * currency, a few days apart, neither already in a line or a transfer, and
 * at least one still waiting in review. Two placed sides are left alone:
 * Jacob already said where that money went.
 */
class Transfers
{
    /** How far apart in days the two sides of a transfer may post. */
    public const DAYS = 5;

    /**
     * The pairs to offer, each money out first, closest dates first.
     *
     * @return list<array{out: Entry, in: Entry}>
     */
    public static function suggestions(int $limit = 20): array
    {
        $since = now(config('finances.timezone'))->subDays(120)->toDateString();
        $entries = self::loose()->whereDate('date', '>=', $since)->get();

        $pairs = [];
        foreach ($entries->groupBy(fn (Entry $e) => self::side($e)->currency->value.'|'.abs(self::side($e)->amount)) as $group) {
            $outs = $group->filter(fn (Entry $e) => self::side($e)->amount < 0);
            $ins = $group->filter(fn (Entry $e) => self::side($e)->amount > 0);

            foreach ($outs as $out) {
                $candidates = $ins->filter(fn (Entry $in) => self::side($in)->account_id !== self::side($out)->account_id
                    && abs($in->date->diffInDays($out->date)) <= self::DAYS
                    && ($in->toPlace() !== 0 || $out->toPlace() !== 0));
                $in = $candidates->sortBy(fn (Entry $in) => abs($in->date->diffInDays($out->date)))->first();
                if ($in) {
                    $pairs[] = ['out' => $out, 'in' => $in, 'gap' => abs($in->date->diffInDays($out->date))];
                    $ins = $ins->reject(fn (Entry $e) => $e->is($in));
                }
            }
        }

        usort($pairs, fn ($a, $b) => [$a['gap'], $b['out']->date] <=> [$b['gap'], $a['out']->date]);

        return array_map(fn ($pair) => ['out' => $pair['out'], 'in' => $pair['in']], array_slice($pairs, 0, $limit));
    }

    /**
     * What one transaction could be matched with by hand: the opposite
     * direction on another account in the same currency, within a month,
     * nearest amount and date first. Amounts may differ, for a fee.
     *
     * @return Collection<int, Entry>
     */
    public static function candidatesFor(Entry $entry, int $limit = 10): Collection
    {
        $side = $entry->accountPostings()->first();
        if (! $side || $entry->kind !== EntryKind::Transaction || $entry->combined_id !== null) {
            return collect();
        }

        return self::loose()
            ->whereKeyNot($entry->id)
            ->whereBetween('date', [$entry->date->copy()->subDays(30)->toDateString(), $entry->date->copy()->addDays(30)->toDateString()])
            ->whereHas('postings', fn ($q) => $q->whereNotNull('account_id')
                ->where('account_id', '!=', $side->account_id)
                ->where('currency', $side->currency)
                ->where('amount', $side->amount < 0 ? '>' : '<', 0))
            ->get()
            ->sortBy(fn (Entry $e) => [abs(abs(self::side($e)->amount) - abs($side->amount)), abs($e->date->diffInDays($entry->date))])
            ->take($limit)
            ->values();
    }

    /** @return Builder<Entry> */
    private static function loose()
    {
        return Entry::query()
            ->where('kind', EntryKind::Transaction)
            ->whereNull('combined_id')
            ->whereHas('postings', fn ($q) => $q->whereNotNull('account_id'))
            ->with('postings.account', 'postings.envelope');
    }

    private static function side(Entry $entry): Posting
    {
        return $entry->postings->whereNotNull('account_id')->first();
    }
}
