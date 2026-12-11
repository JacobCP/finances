<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** A group Jacob names; an investment can be in several. */
class InvestmentGroup extends Model
{
    protected $fillable = ['name'];

    /** @return BelongsToMany<Investment, $this> */
    public function investments(): BelongsToMany
    {
        return $this->belongsToMany(Investment::class)->orderBy('name');
    }
}
