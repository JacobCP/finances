<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One CSV or OFX file brought into one account: how many lines it added,
 * how many were already here, and how many rules placed. Its entries point
 * back at it, so a wrong import can be taken back whole.
 */
class FileImport extends Model
{
    protected $fillable = ['account_id', 'name', 'format', 'added', 'skipped', 'placed'];

    protected function casts(): array
    {
        return [
            'added' => 'integer',
            'skipped' => 'integer',
            'placed' => 'integer',
        ];
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return HasMany<Entry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(Entry::class);
    }
}
