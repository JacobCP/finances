<?php

namespace App\Support;

use App\Enums\Bucket;
use App\Models\Loan;
use App\Models\Posting;
use Illuminate\Support\Collection;

/**
 * What loans still owe, summed from their entries' Loans postings when
 * asked, never stored: positive for money lent (owed to Jacob), negative
 * for money owed (by him). A loan with entries and nothing left is Closed.
 */
class Loans
{
    /** One loan's balance. */
    public static function balance(Loan $loan): int
    {
        return static::balanceOf([$loan->id]);
    }

    /** @param  list<int>  $ids */
    public static function balanceOf(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        return (int) Posting::query()
            ->where('bucket', Bucket::Loans)
            ->whereHas('entry', fn ($entry) => $entry->whereIn('loan_id', $ids))
            ->sum('amount');
    }

    /**
     * Every loan's balance, keyed by loan id.
     *
     * @return Collection<int, int>
     */
    public static function balances(): Collection
    {
        return Posting::query()
            ->join('entries', 'entries.id', '=', 'postings.entry_id')
            ->whereNotNull('entries.loan_id')
            ->where('postings.bucket', Bucket::Loans)
            ->selectRaw('entries.loan_id as loan_id, sum(postings.amount) as total')
            ->groupBy('entries.loan_id')
            ->pluck('total', 'loan_id')
            ->map(fn ($total) => (int) $total);
    }

    /** Whether a loan has been paid off: it has entries, and nothing is left. */
    public static function isClosed(Loan $loan, ?int $balance = null): bool
    {
        return ($balance ?? static::balance($loan)) === 0 && $loan->entries()->exists();
    }
}
