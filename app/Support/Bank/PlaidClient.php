<?php

namespace App\Support\Bank;

use App\Enums\InvestmentAccess;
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
 *
 * Investment accounts are read for their cash alone (.specs/finances.md):
 * their transactions come from a product of its own, which Jacob allows once
 * per bank, and their balance is the cash, never the value of the holdings.
 */
class PlaidClient
{
    public static function configured(): bool
    {
        return filled(config('services.plaid.client_id')) && filled(config('services.plaid.secret'));
    }

    /**
     * A token to open Plaid Link with: for a new bank, or with an access
     * token to sign an existing one in again (update mode), or to allow its
     * investment transactions too, which uses up no new Plaid login.
     */
    public function linkToken(string $userId, ?string $accessToken = null, bool $investments = false): string
    {
        $body = [
            'client_name' => config('app.name'),
            'user' => ['client_user_id' => $userId],
            'country_codes' => config('services.plaid.country_codes'),
            'language' => 'en',
        ];

        if ($accessToken !== null) {
            $body['access_token'] = $accessToken;
            if ($investments) {
                $body['additional_consented_products'] = ['investments'];
            }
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
        return $this->look($accessToken)['accounts'];
    }

    /**
     * The item's accounts, and whether its investment transactions may be read.
     *
     * @return array{accounts: list<array{id: string, name: string, mask: string|null, currency: string|null, type: string|null, balance: int|null}>, investments: InvestmentAccess}
     */
    public function look(string $accessToken): array
    {
        $response = $this->post('/accounts/get', ['access_token' => $accessToken]);
        $item = $response['item'] ?? [];

        // Where the bank keeps no list of what was consented to, asking for
        // the transactions is what turns them on; a refusal comes back as Needed.
        $investments = match (true) {
            in_array('investments', [...($item['products'] ?? []), ...($item['consented_products'] ?? [])], true) => InvestmentAccess::Allowed,
            in_array('investments', $item['available_products'] ?? [], true) => isset($item['consented_products']) ? InvestmentAccess::Needed : InvestmentAccess::Allowed,
            default => InvestmentAccess::Unsupported,
        };

        return [
            'accounts' => array_map(fn (array $account) => self::feedAccount($account), $response['accounts'] ?? []),
            'investments' => $investments,
        ];
    }

    /**
     * What moved the cash of the item's investment accounts from a day on, by
     * account. Plaid keeps 24 months and has no cursor for these, so a day
     * read before is read again and its lines are skipped by their keys.
     * `unclear` is what may have moved the cash but can't be told, as date
     * and text by account, so it is said and not guessed at.
     *
     * @return array{lines: array<string, list<StatementLine>>, unclear: array<string, list<array{date: string, text: string}>>}
     */
    public function investmentLines(string $accessToken, CarbonImmutable $from): array
    {
        $today = CarbonImmutable::now(config('finances.timezone'));
        $lines = [];
        $unclear = [];
        $read = 0;
        // The sync writes the bank's other accounts after this, so it must
        // leave the job (SyncBankConnection::$timeout) time to.
        $deadline = microtime(true) + 20;

        do {
            $page = $this->post('/investments/transactions/get', [
                'access_token' => $accessToken,
                'start_date' => $from->max($today->subMonths(24))->min($today)->toDateString(),
                'end_date' => $today->toDateString(),
                // Answer PRODUCT_NOT_READY rather than hold the sync while
                // Plaid gathers the history the first time.
                'options' => ['count' => 500, 'offset' => $read, 'async_update' => true],
            ], timeout: 15);

            $currencies = array_map(fn (array $account) => $account['balances']['iso_currency_code'] ?? null, array_column($page['accounts'] ?? [], null, 'account_id'));
            $securities = array_column($page['securities'] ?? [], null, 'security_id');
            foreach ($page['investment_transactions'] ?? [] as $transaction) {
                if (! isset($transaction['amount'], $transaction['date']) || self::cents($transaction['amount']) === 0) {
                    continue;
                }

                $id = (string) $transaction['account_id'];
                $security = $securities[$transaction['security_id'] ?? ''] ?? null;
                $moved = self::movedCash($transaction, $security);
                $currency = $transaction['iso_currency_code'] ?? $transaction['unofficial_currency_code'] ?? null;
                $payee = self::payee((string) ($transaction['name'] ?? '') ?: (string) ($security['name'] ?? ''));

                if ($moved === null || ($moved && $currency !== null && ($currencies[$id] ?? $currency) !== $currency)) {
                    $unclear[$id][] = ['date' => (string) $transaction['date'], 'text' => ($payee ?? 'a transaction').' '.number_format(abs((float) $transaction['amount']), 2).($currency ? " {$currency}" : '')];
                } elseif ($moved) {
                    $lines[$id][] = new StatementLine(
                        date: CarbonImmutable::parse($transaction['date']),
                        amount: -self::cents($transaction['amount']),
                        payee: $payee,
                        bankId: (string) $transaction['investment_transaction_id'],
                    );
                }
            }

            $count = count($page['investment_transactions'] ?? []);
            $read += $count;
            $more = $count > 0 && $read < (int) ($page['total_investment_transactions'] ?? 0);
            if ($more && microtime(true) > $deadline) {
                throw new BankError('Plaid is answering slowly. It will try again at the next sync.');
            }
        } while ($more);

        return ['lines' => $lines, 'unclear' => $unclear];
    }

    /**
     * Whether an investment transaction moved the account's cash; null when
     * the bank leaves that open. Shares moved in or out and splits did not,
     * nor did money going into and out of the money market fund the cash
     * itself sits in, which the bank counts as cash.
     *
     * @param  array<string, mixed>  $transaction
     * @param  array<string, mixed>|null  $security
     */
    private static function movedCash(array $transaction, ?array $security): ?bool
    {
        // Plaid marks some cryptocurrency as cash equivalent; buying it
        // still spends the cash.
        $isFund = ($security['type'] ?? null) === 'cash'
            || (! empty($security['is_cash_equivalent']) && ($security['type'] ?? null) !== 'cryptocurrency');
        $noSecurity = empty($transaction['security_id']);

        return match ($transaction['type'] ?? null) {
            'buy', 'sell' => ! $isFund,
            'cash', 'fee' => ! in_array($transaction['subtype'] ?? null, ['pending credit', 'pending debit'], true),
            'transfer' => $noSecurity || $isFund ? true : ($security === null ? null : false),
            // The bank gave no type. With no security it can only be cash.
            null => $noSecurity ? true : null,
            default => false,
        };
    }

    private static function payee(string $text): ?string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', $text));

        return $text === '' ? null : mb_substr($text, 0, 200);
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

        $bank = $this->look($accessToken);

        return new FeedResult($bank['accounts'], $added, $modified, $removed, $next, $bank['investments']);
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

        return new StatementLine(
            date: CarbonImmutable::parse($transaction['date']),
            amount: -self::cents($transaction['amount']),
            payee: self::payee((string) ($transaction['merchant_name'] ?? '') ?: (string) ($transaction['name'] ?? '')),
            bankId: (string) $transaction['transaction_id'],
        );
    }

    /**
     * @param  array<string, mixed>  $account
     * @return array{id: string, name: string, mask: string|null, currency: string|null, type: string|null, balance: int|null}
     */
    private static function feedAccount(array $account): array
    {
        $type = $account['type'] ?? null;
        // An investment account's current balance is the value of everything
        // in it, which moves with the market; its available one is the cash.
        $current = $account['balances'][$type === 'investment' ? 'available' : 'current'] ?? null;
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
    private function post(string $path, array $body, int $timeout = 60): array
    {
        if (! static::configured()) {
            throw new BankError('Plaid is not set up yet. Add PLAID_CLIENT_ID and PLAID_SECRET to the environment, or connect through SimpleFIN instead.');
        }

        $base = config('services.plaid.env') === 'production' ? 'https://production.plaid.com' : 'https://sandbox.plaid.com';

        try {
            $response = Http::baseUrl($base)->acceptJson()->asJson()->timeout($timeout)->post($path, [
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
            'ADDITIONAL_CONSENT_REQUIRED', 'ACCESS_NOT_GRANTED' => 'The bank has not been allowed to share this. Press Allow cash transactions.',
            'PRODUCT_NOT_READY' => 'Plaid is still gathering the first transactions. They arrive at a later sync.',
            default => 'Plaid said: '.(is_string($display) && $display !== '' ? $display : ($code !== '' ? $code : 'something went wrong')).'. It will try again at the next sync.',
        };
    }
}
