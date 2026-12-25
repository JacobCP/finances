<?php

namespace App\Models;

use App\Enums\BankProvider;
use App\Enums\ConnectionStatus;
use App\Enums\InvestmentAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One Plaid item or one SimpleFIN access URL: a login at one bank, which can
 * feed several of Jacob's accounts. `credentials` is encrypted with the app
 * key (.specs/finances.md: Plaid's keys and tokens are stored encrypted), and
 * hidden so it never reaches a page, a log line or a JSON response.
 *
 * `feed_accounts` is what the bank last said it holds, each as
 * {id, name, mask, currency, type, balance}; `ignored` lists the ids Jacob
 * chose not to bring in. An investment account's balance there is its cash,
 * null when the bank does not say, never the value of what it holds.
 */
class BankConnection extends Model
{
    protected $fillable = ['provider', 'institution', 'credentials', 'item_id', 'cursor', 'feed_accounts', 'ignored', 'status', 'last_error', 'last_synced_at', 'resets', 'investments', 'investments_synced_at'];

    protected $hidden = ['credentials', 'cursor'];

    protected function casts(): array
    {
        return [
            'provider' => BankProvider::class,
            'status' => ConnectionStatus::class,
            'credentials' => 'encrypted',
            'feed_accounts' => 'array',
            'ignored' => 'array',
            'last_synced_at' => 'datetime',
            'investments' => InvestmentAccess::class,
            'investments_synced_at' => 'datetime',
        ];
    }

    /** @return HasMany<Account, $this> */
    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    /**
     * The bank's accounts that are neither tied to one of Jacob's nor ignored.
     *
     * @return list<array{id: string, name: string, mask: string|null, currency: string|null, type: string|null, balance: int|null}>
     */
    public function unmapped(): array
    {
        $taken = $this->accounts()->pluck('feed_account_id')->all();
        $ignored = $this->ignored ?? [];

        return array_values(array_filter(
            $this->feed_accounts ?? [],
            fn (array $feed) => ! in_array($feed['id'], $taken, true) && ! in_array($feed['id'], $ignored, true),
        ));
    }

    /** Whether an investment account is brought in and Jacob has yet to allow its transactions. */
    public function wantsInvestmentAccess(): bool
    {
        return $this->investments === InvestmentAccess::Needed
            && $this->accounts->contains(fn (Account $account) => ($this->feedAccount((string) $account->feed_account_id)['type'] ?? null) === 'investment');
    }

    /** @return array{id: string, name: string, mask: string|null, currency: string|null, type: string|null, balance: int|null}|null */
    public function feedAccount(string $id): ?array
    {
        foreach ($this->feed_accounts ?? [] as $feed) {
            if ($feed['id'] === $id) {
                return $feed;
            }
        }

        return null;
    }
}
