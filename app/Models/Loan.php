<?php

namespace App\Models;

use App\Enums\Currency;
use App\Enums\LoanDirection;
use App\Enums\Standing;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A loan given or taken: who (`name`), which way, in one currency, tied to
 * one envelope. A loan given moves money from the envelope's Cash into its
 * Loans and each payment moves it back; a loan taken is the reverse. What
 * is still owed is summed from its entries' Loans postings, never stored,
 * and the loan reads Closed at zero (App\Support\Loans). A loan taken on a
 * property (a mortgage, a line of credit) links to the investment.
 */
class Loan extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'direction', 'currency', 'envelope_id', 'investment_id', 'standing', 'notes'];

    protected function casts(): array
    {
        return [
            'direction' => LoanDirection::class,
            'currency' => Currency::class,
            'standing' => Standing::class,
        ];
    }

    /** @return BelongsTo<Envelope, $this> */
    public function envelope(): BelongsTo
    {
        return $this->belongsTo(Envelope::class);
    }

    /** @return BelongsTo<Investment, $this> */
    public function investment(): BelongsTo
    {
        return $this->belongsTo(Investment::class);
    }

    /** @return HasMany<Entry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(Entry::class);
    }
}
