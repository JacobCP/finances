<?php

namespace App\Support;

use App\Models\Category;
use App\Models\Posting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * An envelope's history (.specs/finances.md): every change to its Cash,
 * Assets and Loans, each with the running balance of that bucket in that
 * currency after it. The balance runs over every posting, so a filter
 * (currency, bucket, category, tag, dates) hides rows but never changes
 * the balance shown beside one.
 */
class EnvelopeHistory
{
    /** Rows shown at most; the balance still counts every one before them. */
    public const LIMIT = 500;

    /**
     * Latest first.
     *
     * @param  array{currency?: string|null, bucket?: string|null, category?: int|null, tag?: int|null, from?: string|null, to?: string|null}  $filters
     * @return array{rows: Collection<int, array{posting: Posting, balance: int}>, matched: int}
     */
    public static function rows(int $envelopeId, array $filters = []): array
    {
        $all = Posting::query()
            ->where('postings.envelope_id', $envelopeId)
            ->join('entries', 'entries.id', '=', 'postings.entry_id')
            ->orderBy('entries.date')->orderBy('entries.id')->orderBy('postings.id')
            ->select('postings.*', 'entries.date as entry_date')
            ->get();

        $categoryIds = null;
        if (! empty($filters['category'])) {
            $categoryIds = Category::query()->where('id', $filters['category'])->orWhere('parent_id', $filters['category'])->pluck('id')->all();
        }
        $tagged = null;
        if (! empty($filters['tag'])) {
            $tagged = array_flip(DB::table('posting_tag')->where('tag_id', $filters['tag'])->pluck('posting_id')->all());
        }
        $from = ! empty($filters['from']) ? Carbon::parse($filters['from'])->toDateString() : null;
        $to = ! empty($filters['to']) ? Carbon::parse($filters['to'])->toDateString() : null;

        $running = [];
        $kept = [];
        foreach ($all as $posting) {
            $key = $posting->bucket->value.'|'.$posting->currency->value;
            $running[$key] = ($running[$key] ?? 0) + $posting->amount;
            $day = substr((string) $posting->entry_date, 0, 10);

            if ((! empty($filters['currency']) && $posting->currency->value !== $filters['currency'])
                || (! empty($filters['bucket']) && $posting->bucket->value !== $filters['bucket'])
                || ($categoryIds !== null && ! in_array((int) $posting->category_id, $categoryIds))
                || ($tagged !== null && ! isset($tagged[$posting->id]))
                || ($from !== null && $day < $from)
                || ($to !== null && $day > $to)) {
                continue;
            }

            $kept[] = ['posting' => $posting, 'balance' => $running[$key]];
        }

        $matched = count($kept);
        $rows = collect(array_reverse(array_slice($kept, -self::LIMIT)));

        // Load what the rows show, only for the rows shown.
        $postings = $rows->pluck('posting');
        (new \Illuminate\Database\Eloquent\Collection($postings->all()))
            ->load(['entry.postings.account', 'entry.postings.envelope', 'entry.investment', 'entry.loan', 'category.parent', 'tags']);

        return ['rows' => $rows, 'matched' => $matched];
    }
}
