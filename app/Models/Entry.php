<?php

namespace App\Models;

use App\Enums\EntryKind;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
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

    protected $fillable = ['kind', 'date', 'payee', 'notes'];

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
        $postings = $this->relationLoaded('postings') ? $this->postings : $this->postings()->get();

        return (int) $postings->whereNotNull('account_id')->sum('amount')
            - (int) $postings->whereNotNull('envelope_id')->where('bucket', 'cash')->sum('amount');
    }
}
