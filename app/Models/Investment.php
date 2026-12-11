<?php

namespace App\Models;

use App\Enums\Currency;
use App\Enums\Standing;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One stock, one property or a whole brokerage account: whatever suits the
 * case. It belongs to one envelope, in one currency, and counts as that
 * envelope's Assets. Its value is never stored: it is the sum of the Assets
 * postings of its entries (App\Support\Investments). Write its entries
 * through App\Support\Ledger.
 */
class Investment extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'envelope_id', 'currency', 'standing', 'sold_on', 'notes'];

    protected function casts(): array
    {
        return [
            'currency' => Currency::class,
            'standing' => Standing::class,
            'sold_on' => 'date',
        ];
    }

    /** @return BelongsTo<Envelope, $this> */
    public function envelope(): BelongsTo
    {
        return $this->belongsTo(Envelope::class);
    }

    /** @return BelongsToMany<InvestmentGroup, $this> */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(InvestmentGroup::class)->orderBy('name');
    }

    /** @return HasMany<Entry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(Entry::class);
    }

    /** @return HasMany<Commitment, $this> */
    public function commitments(): HasMany
    {
        return $this->hasMany(Commitment::class)->orderByRaw('due_on is null')->orderBy('due_on')->orderBy('id');
    }

    /** Mortgages and lines of credit on it: loans taken, linked to it. @return HasMany<Loan, $this> */
    public function loans(): HasMany
    {
        return $this->hasMany(Loan::class);
    }
}
