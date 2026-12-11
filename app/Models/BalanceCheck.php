<?php

namespace App\Models;

use App\Enums\BalanceSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What an account held at the end of a day, by the bank's feed or by Jacob
 * from a statement. Compared with the books by App\Support\Reconciliation;
 * never used as a balance itself.
 */
class BalanceCheck extends Model
{
    protected $fillable = ['account_id', 'date', 'amount', 'source'];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'amount' => 'integer',
            'source' => BalanceSource::class,
        ];
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
