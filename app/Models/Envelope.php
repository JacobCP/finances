<?php

namespace App\Models;

use App\Enums\Standing;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A virtual pot for Jacob's own plan for his money. It holds Cash (and later
 * Assets and Loans), each apart in CAD and USD, summed from its postings.
 * `is_maaser` marks one that ma'aser is set aside into.
 */
class Envelope extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'standing', 'is_maaser'];

    protected function casts(): array
    {
        return ['standing' => Standing::class, 'is_maaser' => 'boolean'];
    }

    /** @return HasMany<Posting, $this> */
    public function postings(): HasMany
    {
        return $this->hasMany(Posting::class);
    }
}
