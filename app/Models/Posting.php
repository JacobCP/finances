<?php

namespace App\Models;

use App\Enums\Bucket;
use App\Enums\CategoryKind;
use App\Enums\Currency;
use App\Enums\EntryKind;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * One side of an entry: an amount on a real account, or on an envelope's
 * Cash (Assets, Loans). Whole cents, negative for money out. A split is one
 * envelope posting, with its own category, description and tags.
 */
class Posting extends Model
{
    use HasFactory;

    protected $fillable = ['entry_id', 'account_id', 'envelope_id', 'bucket', 'currency', 'amount', 'category_id', 'description'];

    protected function casts(): array
    {
        return [
            'bucket' => Bucket::class,
            'currency' => Currency::class,
            'amount' => 'integer',
        ];
    }

    /** @return BelongsTo<Entry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(Entry::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<Envelope, $this> */
    public function envelope(): BelongsTo
    {
        return $this->belongsTo(Envelope::class);
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** @return BelongsToMany<Tag, $this> */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->orderBy('name');
    }

    /**
     * Envelope postings that count as income: an income category, on an
     * ordinary transaction, a combined line or an investment's valuation
     * (virtual income or loss). An opening balance never does, so it never
     * triggers ma'aser and never counts toward a return.
     *
     * @param  Builder<Posting>  $query
     */
    public function scopeIncome(Builder $query): void
    {
        $query->whereNotNull('envelope_id')
            ->whereHas('entry', fn (Builder $entry) => $entry->whereIn('kind', [EntryKind::Transaction, EntryKind::Combined, EntryKind::Revaluation]))
            ->whereHas('category', fn (Builder $category) => $category->where('kind', CategoryKind::Income));
    }
}
