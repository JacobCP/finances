<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Tag extends Model
{
    use HasFactory;

    protected $fillable = ['name'];

    /** @return BelongsToMany<Posting, $this> */
    public function postings(): BelongsToMany
    {
        return $this->belongsToMany(Posting::class);
    }
}
