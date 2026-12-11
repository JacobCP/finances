<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A future payment an investment promises, such as a pre-construction
 * instalment. `amount` is positive cents. While neither a payment is tied
 * to it nor it is marked settled, it is promised in the investment's
 * envelope, and available = Cash − promised.
 */
class Commitment extends Model
{
    protected $fillable = ['investment_id', 'due_on', 'amount', 'description', 'entry_id', 'settled_on'];

    protected function casts(): array
    {
        return ['due_on' => 'date', 'settled_on' => 'date', 'amount' => 'integer'];
    }

    /** @return BelongsTo<Investment, $this> */
    public function investment(): BelongsTo
    {
        return $this->belongsTo(Investment::class);
    }

    /** @return BelongsTo<Entry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(Entry::class);
    }

    public function isPromised(): bool
    {
        return $this->entry_id === null && $this->settled_on === null;
    }
}
