<?php

namespace App\Models;

use App\Enums\EntityKind;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Personal, a business, or the charity. Each account belongs to one. */
class Entity extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'kind'];

    protected function casts(): array
    {
        return ['kind' => EntityKind::class];
    }

    /** @return HasMany<Account, $this> */
    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }
}
