<?php

namespace App\Models;

use App\Enums\EntryKind;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * One thing that happened to Jacob's money, with two sides: postings on real
 * accounts and postings on envelopes. A bank transaction has one account
 * posting and one envelope posting per split. Write through App\Support\Ledger,
 * which keeps the two sides in the same currency.
 */
class Entry extends Model
{
    use HasFactory;

    protected $fillable = ['kind', 'date', 'payee', 'notes', 'external_id', 'file_import_id', 'combined_id'];

    protected function casts(): array
    {
        return [
            'kind' => EntryKind::class,
            'date' => 'date',
        ];
    }

    protected static function booted(): void
    {
        // The rows cascade in the database; the files they point at do not.
        static::deleting(function (Entry $entry) {
            foreach ($entry->attachments as $attachment) {
                Storage::disk($attachment->disk)->delete($attachment->path);
            }
        });

        // A combined line with no originals left would hold envelope money
        // that no account has, so it goes with its last original.
        static::deleted(function (Entry $entry) {
            if ($entry->combined_id === null) {
                return;
            }

            $line = Entry::find($entry->combined_id);
            if ($line && ! $line->originals()->exists()) {
                $line->delete();
            }
        });
    }

    /**
     * Transactions and combined lines that still wait for an envelope: what
     * the account side moved differs from what the envelope side placed. An
     * original inside a combined line never waits by itself; its line does.
     *
     * @param  Builder<Entry>  $query
     */
    public function scopeWaiting(Builder $query): void
    {
        $query->whereNull('combined_id')
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $t) => $t->where('kind', EntryKind::Transaction)->whereRaw(
                    '(select coalesce(sum(p.amount), 0) from postings p where p.entry_id = entries.id and p.account_id is not null)'
                    .' <> (select coalesce(sum(p.amount), 0) from postings p where p.entry_id = entries.id and p.envelope_id is not null and p.bucket = ?)',
                    ['cash'],
                ))
                ->orWhere(fn (Builder $c) => $c->where('kind', EntryKind::Combined)->whereRaw(
                    '(select coalesce(sum(p.amount), 0) from postings p join entries o on o.id = p.entry_id where o.combined_id = entries.id and p.account_id is not null)'
                    .' <> (select coalesce(sum(p.amount), 0) from postings p where p.entry_id = entries.id and p.envelope_id is not null and p.bucket = ?)',
                    ['cash'],
                )));
    }

    /** @return HasMany<Entry, $this> */
    public function originals(): HasMany
    {
        return $this->hasMany(Entry::class, 'combined_id');
    }

    /** @return BelongsTo<Entry, $this> */
    public function combinedLine(): BelongsTo
    {
        return $this->belongsTo(Entry::class, 'combined_id');
    }

    /** @return BelongsTo<FileImport, $this> */
    public function fileImport(): BelongsTo
    {
        return $this->belongsTo(FileImport::class);
    }

    /** @return HasMany<Posting, $this> */
    public function postings(): HasMany
    {
        return $this->hasMany(Posting::class);
    }

    /** @return HasMany<Posting, $this> */
    public function accountPostings(): HasMany
    {
        return $this->postings()->whereNotNull('account_id');
    }

    /** @return HasMany<Posting, $this> */
    public function envelopePostings(): HasMany
    {
        return $this->postings()->whereNotNull('envelope_id');
    }

    /** @return HasMany<Attachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }

    /**
     * What the real side moved, less what the envelope side has placed: the
     * part of this entry that still waits for an envelope. Zero when placed.
     */
    public function toPlace(): int
    {
        // An original is placed through its combined line.
        if ($this->combined_id !== null) {
            return 0;
        }

        $postings = $this->relationLoaded('postings') ? $this->postings : $this->postings()->get();

        $real = $this->kind === EntryKind::Combined
            ? $this->realAmount()
            : (int) $postings->whereNotNull('account_id')->sum('amount');

        return $real - (int) $postings->whereNotNull('envelope_id')->where('bucket', 'cash')->sum('amount');
    }

    /**
     * What the account side moved: this entry's own, or for a combined line
     * the sum of its originals'.
     */
    public function realAmount(): int
    {
        if ($this->kind !== EntryKind::Combined) {
            $postings = $this->relationLoaded('postings') ? $this->postings : $this->postings()->get();

            return (int) $postings->whereNotNull('account_id')->sum('amount');
        }

        return (int) Posting::query()
            ->whereNotNull('account_id')
            ->whereIn('entry_id', $this->originals()->select('id'))
            ->sum('amount');
    }
}
