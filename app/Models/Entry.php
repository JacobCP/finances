<?php

namespace App\Models;

use App\Enums\EntryKind;
use App\Enums\InvestmentRole;
use App\Support\Ledger;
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

    protected $fillable = [
        'kind', 'date', 'payee', 'notes', 'external_id', 'file_import_id', 'combined_id', 'rate',
        'maaser_rate', 'maaser_amount', 'maaser_deduction', 'maaser_deduction_reason', 'maaser_for_id', 'covers_id',
        'investment_id', 'investment_role', 'valuation', 'loan_id', 'loan_interest',
    ];

    protected function casts(): array
    {
        return [
            'kind' => EntryKind::class,
            'date' => 'date',
            'rate' => 'decimal:6',
            'maaser_rate' => 'integer',
            'maaser_amount' => 'integer',
            'maaser_deduction' => 'integer',
            'investment_role' => InvestmentRole::class,
            'valuation' => 'integer',
            'loan_interest' => 'integer',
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
            // An investment's later valuations are worked out from what
            // came before them, this entry included.
            if ($entry->investment_id !== null && ($investment = Investment::find($entry->investment_id))) {
                Ledger::restate($investment);
            }

            if ($entry->combined_id === null) {
                return;
            }

            $line = Entry::find($entry->combined_id);
            if ($line && ! $line->originals()->exists()) {
                $line->delete();
            } elseif ($line && $line->kind === EntryKind::Transfer) {
                // A transfer is two sides; with one gone it is no transfer.
                $line->originals()->update(['combined_id' => null]);
                $line->delete();
            }
        });
    }

    /**
     * Transactions, corrections, combined lines and transfers that still wait
     * for an envelope: what
     * the account side moved differs from what the envelope side placed. An
     * original inside a combined line never waits by itself; its line does.
     *
     * @param  Builder<Entry>  $query
     */
    public function scopeWaiting(Builder $query): void
    {
        $query->whereNull('combined_id')
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $t) => $t->whereIn('kind', [EntryKind::Transaction, EntryKind::Correction])->whereRaw(
                    '(select coalesce(sum(p.amount), 0) from postings p where p.entry_id = entries.id and p.account_id is not null)'
                    .' <> (select coalesce(sum(p.amount), 0) from postings p where p.entry_id = entries.id and p.envelope_id is not null and p.bucket = ?)',
                    ['cash'],
                ))
                ->orWhere(fn (Builder $c) => $c->whereIn('kind', [EntryKind::Combined, EntryKind::Transfer])->whereRaw(
                    '(select coalesce(sum(p.amount), 0) from postings p join entries o on o.id = p.entry_id where o.combined_id = entries.id and p.account_id is not null)'
                    .' <> (select coalesce(sum(p.amount), 0) from postings p where p.entry_id = entries.id and p.envelope_id is not null and p.bucket = ?)',
                    ['cash'],
                )));
    }

    /** The page that shows this entry, whatever its kind. */
    public function url(): string
    {
        if ($this->kind === EntryKind::Revaluation || ($this->kind === EntryKind::Opening && $this->investment_id !== null)) {
            return route('investments.show', $this->investment_id);
        }
        if ($this->kind === EntryKind::Opening && $this->loan_id !== null) {
            return route('loans.show', $this->loan_id);
        }

        return match ($this->kind) {
            EntryKind::Combined => route('combined.show', $this),
            EntryKind::Transfer => route('transfers.show', $this),
            EntryKind::Move => route('moves.show', $this),
            EntryKind::Exchange => route('exchanges.show', $this),
            default => route('transactions.show', $this),
        };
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

    /**
     * The moves that set ma'aser aside for this income (App\Support\Maaser).
     *
     * @return HasMany<Entry, $this>
     */
    public function setAsides(): HasMany
    {
        return $this->hasMany(Entry::class, 'maaser_for_id');
    }

    /** @return BelongsTo<Entry, $this> */
    public function maaserFor(): BelongsTo
    {
        return $this->belongsTo(Entry::class, 'maaser_for_id');
    }

    /**
     * The moves that cover part of this payment out of a ma'aser envelope
     * from another envelope.
     *
     * @return HasMany<Entry, $this>
     */
    public function covers(): HasMany
    {
        return $this->hasMany(Entry::class, 'covers_id');
    }

    /** @return BelongsTo<Entry, $this> */
    public function covered(): BelongsTo
    {
        return $this->belongsTo(Entry::class, 'covers_id');
    }

    /** @return BelongsTo<Investment, $this> */
    public function investment(): BelongsTo
    {
        return $this->belongsTo(Investment::class);
    }

    /** @return BelongsTo<Loan, $this> */
    public function loan(): BelongsTo
    {
        return $this->belongsTo(Loan::class);
    }

    /** Whether it is tied to an investment or a loan. */
    public function isLinked(): bool
    {
        return $this->investment_id !== null || $this->loan_id !== null;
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

        $real = $this->kind->holdsOriginals()
            ? $this->realAmount()
            : (int) $postings->whereNotNull('account_id')->sum('amount');

        return $real - (int) $postings->whereNotNull('envelope_id')->where('bucket', 'cash')->sum('amount');
    }

    /**
     * What the account side moved: this entry's own, or for a combined line
     * or a transfer the sum of its originals'. A transfer's sum is any fee:
     * zero when the two sides are equal.
     */
    public function realAmount(): int
    {
        if (! $this->kind->holdsOriginals()) {
            $postings = $this->relationLoaded('postings') ? $this->postings : $this->postings()->get();

            return (int) $postings->whereNotNull('account_id')->sum('amount');
        }

        return (int) Posting::query()
            ->whereNotNull('account_id')
            ->whereIn('entry_id', $this->originals()->select('id'))
            ->sum('amount');
    }
}
