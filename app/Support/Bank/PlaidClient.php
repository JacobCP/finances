<?php

namespace App\Support\Bank;

use App\Support\Import\StatementLine;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Plaid's API, the few calls this app makes: a link token to open Plaid
 * Link, the exchange of Link's public token for an access token, the item's
 * accounts and balances, the transactions since a cursor, and removing an
 * item. The client id and secret come from config (PLAID_CLIENT_ID,
 * PLAID_SECRET); the access tokens are stored encrypted on BankConnection.
 *
 * Plaid signs amounts the other way round from the books: positive is money
 * out. Every amount is turned here, so nothing past this class sees Plaid's
 * sign.
 */
class PlaidClient
{
    public static function configured(): bool
    {
        return filled(config('services.plaid.client_id')) && filled(config('services.plaid.secret'));
    }

    /**
     * A token to open Plaid Link with: for a new bank, or with an access
     * token to sign an existing one in again (update mode).
     */
    public function linkToken(string $userId, ?string $accessToken = null): string
    {
        $body = [
            'client_name' => config('app.name'),
            'user' => ['client_user_id' => $userId],
            'country_codes' => config('services.plaid.country_codes'),
            'language' => 'en',
        ];

        if ($accessToken !== null) {
            $body['access_token'] = $accessToken;
        } else {
            $body['products'] = ['transactions'];
            $body['transactions'] = ['days_requested' => 90];
        }

        if (filled(config('services.plaid.redirect_uri'))) {
            $body['redirect_uri'] = config('services.plaid.redirect_uri');
        }

        return (string) $this->post('/link/token/create', $body)['link_token'];
    }

    /** @return array{access_token: string, item_id: string} */
    public function exchange(string $publicToken): array
    {
        $response = $this->post('/item/public_token/exchange', ['public_token' => $publicToken]);

        return ['access_token' => (string) $response['access_token'], 'item_id' => (string) $response['item_id']];
    }

    /** @return list<array{id: string, name: string, mask: string|null, currency: string|null, type: string|null, balance: int|null}> */
    public function accounts(string $accessToken): array
    {
        return array_map(
            fn (array $account) => self::feedAccount($account),
            $this->post('/accounts/get', ['access_token' => $accessToken])['accounts'] ?? [],
        );
    }

    /**
     * Every change since the cursor, all pages, then the balances. If the
     * bank changes mid-way, Plaid says so and the pages are read again from
     * the same cursor, as Plaid asks.
     */
    public function sync(string $accessToken, ?string $cursor): FeedResult
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->syncOnce($accessToken, $cursor);
            } catch (BankError $error) {
                if ($error->code_ !== 'TRANSACTIONS_SYNC_MUTATION_DURING_PAGINATION' || $attempt >= 3) {
                    throw $error;
                }
            }
        }
    }

    private function syncOnce(string $accessToken, ?string $cursor): FeedResult
    {
        $added = [];
        $modified = [];
        $removed = [];
        $next = $cursor;

        do {
            $page = $this->post('/transactions/sync', array_filter([
                'access_token' => $accessToken,
                'cursor' => $next,
                'count' => 500,
            ], fn ($value) => $value !== null && $value !== ''));

            foreach ($page['added'] ?? [] as $transaction) {
                if ($line = self::line($transaction)) {
                    $added[$transaction['account_id']][] = $line;
                }
            }
            foreach ($page['modified'] ?? [] as $transaction) {
                if ($line = self::line($transaction)) {
                    $modified[$transaction['account_id']][] = $line;
                }
            }
            foreach ($page['removed'] ?? [] as $transaction) {
                $removed[(string) $transaction['account_id']][] = (string) $transaction['transaction_id'];
            }

            // Before Plaid has the first pull ready it answers with nothing
            // and an empty cursor; keep the old one until it does.
            $next = ($page['next_cursor'] ?? '') !== '' ? (string) $page['next_cursor'] : $next;
        } while (! empty($page['has_more']));

        return new FeedResult($this->accounts($accessToken), $added, $modified, $removed, $next);
    }

    public function remove(string $accessToken): void
    {
        $this->post('/item/remove', ['access_token' => $accessToken]);
    }

    /**
     * A posted transaction as a statement line. Pending ones are left out:
     * when one posts, Plaid sends it again under a new id, and taking both
     * would count it twice.
     *
     * @param  array<string, mixed>  $transaction
     */
    private static function line(array $transaction): ?StatementLine
    {
        if (! empty($transaction['pending']) || ! isset($transaction['amount'], $transaction['date'])) {
            return null;
        }

        $payee = trim((string) ($transaction['merchant_name'] ?? '') ?: (string) ($transaction['name'] ?? ''));

        return new StatementLine(
            date: CarbonImmutable::parse($transaction['date']),
            amount: -self::cents($transaction['amount']),
            payee: $payee === '' ? null : mb_substr(preg_replace('/\s+/', ' ', $payee), 0, 200),
            bankId: (string) $transaction['transaction_id'],
        );
    }

    /**
     * @param  array<string, mixed>  $account
     * @return array{id: string, name: string, mask: string|null, currency: string|null, type: string|null, balance: int|null}
     */
    private static function feedAccount(array $account): array
    {
        $current = $account['balances']['current'] ?? null;
        $type = $account['type'] ?? null;
        // A card or loan reports what is owed as a positive number.
        $owes = in_array($type, ['credit', 'loan'], true);

        return [
            'id' => (string) $account['account_id'],
            'name' => mb_substr((string) ($account['name'] ?? $account['official_name'] ?? 'Account'), 0, 100),
            'mask' => isset($account['mask']) ? mb_substr((string) $account['mask'], 0, 8) : null,
            'currency' => $account['balances']['iso_currency_code'] ?? null,
            'type' => $type,
            'balance' => $current === null ? null : ($owes ? -self::cents($current) : self::cents($current)),
        ];
    }

    /** Plaid's amounts are JSON numbers; round them to whole cents once. */
    private static function cents(int|float|string $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function post(string $path, array $body): array
    {
        if (! static::configured()) {
            throw new BankError('Plaid is not set up yet. Add PLAID_CLIENT_ID and PLAID_SECRET to the environment, or connect through SimpleFIN instead.');
        }

        $base = config('services.plaid.env') === 'production' ? 'https://production.plaid.com' : 'https://sandbox.plaid.com';

        try {
            $response = Http::baseUrl($base)->acceptJson()->asJson()->timeout(60)->post($path, [
                'client_id' => config('services.plaid.client_id'),
                'secret' => config('services.plaid.secret'),
            ] + $body);
        } catch (ConnectionException) {
            throw new BankError('Plaid could not be reached. It will try again at the next sync.');
        }

        if ($response->failed()) {
            $code = (string) $response->json('error_code', '');

            throw new BankError(self::say($code, $response->json('display_message')), in_array($code, ['ITEM_LOGIN_REQUIRED', 'PENDING_EXPIRATION', 'PENDING_DISCONNECT'], true), $code);
        }

        return (array) $response->json();
    }

    private static function say(string $code, mixed $display): string
    {
        return match ($code) {
            'ITEM_LOGIN_REQUIRED', 'PENDING_EXPIRATION', 'PENDING_DISCONNECT' => 'The bank wants you to sign in again. Press Sign in again.',
            'INVALID_API_KEYS' => 'Plaid refused the keys. Check PLAID_CLIENT_ID, PLAID_SECRET and PLAID_ENV.',
            'INSTITUTION_DOWN', 'INSTITUTION_NOT_RESPONDING' => 'The bank is not answering Plaid right now. It will try again at the next sync.',
            'PRODUCT_NOT_READY' => 'Plaid is still gathering the first transactions. They arrive at a later sync.',
            default => 'Plaid said: '.(is_string($display) && $display !== '' ? $display : ($code !== '' ? $code : 'something went wrong')).'. It will try again at the next sync.',
        };
    }
}
