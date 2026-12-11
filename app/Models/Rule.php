<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Places a new transaction on its own: when the payee contains `match` (any
 * case), on `account` if one is named, in `direction` (in, out or any), the
 * whole amount goes to `envelope`, with `category` and the payee renamed to
 * `payee` if those are set. App\Support\Rules picks which one applies.
 */
class Rule extends Model
{
    use HasFactory;

    protected $fillable = ['account_id', 'match', 'direction', 'envelope_id', 'category_id', 'payee'];

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<Envelope, $this> */
    public function envelope(): BelongsTo
    {
        return $this->belongsTo(Envelope::class);
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** Whether this rule takes a transaction on this account, payee and amount. */
    public function matches(int $accountId, ?string $payee, int $amount): bool
    {
        if ($this->account_id !== null && $this->account_id !== $accountId) {
            return false;
        }

        if ($this->direction === 'in' && $amount <= 0) {
            return false;
        }

        if ($this->direction === 'out' && $amount >= 0) {
            return false;
        }

        return $payee !== null && str_contains(mb_strtolower($payee), mb_strtolower($this->match));
    }
}
