<?php

namespace App\Models;

use App\Enums\AccountKind;
use App\Enums\Currency;
use App\Enums\Standing;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A real bank, card, cash or brokerage account, in one currency. */
class Account extends Model
{
    use HasFactory;

    protected $fillable = ['entity_id', 'name', 'kind', 'currency', 'usual_envelope_id', 'standing', 'csv_layout', 'bank_connection_id', 'feed_account_id', 'feed_from'];

    protected function casts(): array
    {
        return [
            'kind' => AccountKind::class,
            'currency' => Currency::class,
            'standing' => Standing::class,
            'csv_layout' => 'array',
            'feed_from' => 'date',
        ];
    }

    /** @return BelongsTo<Entity, $this> */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    /** @return BelongsTo<Envelope, $this> */
    public function usualEnvelope(): BelongsTo
    {
        return $this->belongsTo(Envelope::class, 'usual_envelope_id');
    }

    /** @return HasMany<Posting, $this> */
    public function postings(): HasMany
    {
        return $this->hasMany(Posting::class);
    }

    /** @return BelongsTo<BankConnection, $this> */
    public function bankConnection(): BelongsTo
    {
        return $this->belongsTo(BankConnection::class);
    }

    /** @return HasMany<BalanceCheck, $this> */
    public function balanceChecks(): HasMany
    {
        return $this->hasMany(BalanceCheck::class);
    }

    /** Whether a bank feed fills this account, so the bank's balance is the check. */
    public function isFed(): bool
    {
        return $this->bank_connection_id !== null;
    }
}
