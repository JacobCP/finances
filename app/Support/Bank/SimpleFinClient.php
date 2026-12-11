<?php

namespace App\Support\Bank;

use App\Support\Import\Amount;
use App\Support\Import\StatementLine;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * SimpleFIN Bridge, the fallback when Plaid refuses or a bank won't connect
 * (.specs/finances.md). Jacob pastes a setup token from the Bridge; claiming
 * it once gives an access URL with a username and password in it, which is
 * stored encrypted on BankConnection and is all a sync needs.
 *
 * Only hosts in SIMPLEFIN_HOSTS are ever called: the token is a URL, and the
 * app should not post to wherever a pasted string points.
 */
class SimpleFinClient
{
    /** Claim a setup token for its access URL. A token works once. */
    public function claim(string $setupToken): string
    {
        $claimUrl = base64_decode(trim($setupToken), true);
        if ($claimUrl === false || ! self::allowed($claimUrl)) {
            throw new BankError('That is not a SimpleFIN setup token. Copy the token from the SimpleFIN Bridge again, all of it.');
        }

        try {
            $response = Http::timeout(30)->withBody('', 'text/plain')->post($claimUrl);
        } catch (ConnectionException) {
            throw new BankError('SimpleFIN could not be reached. Try again in a minute.');
        }

        $accessUrl = trim($response->body());
        if ($response->status() === 403) {
            throw new BankError('SimpleFIN says this token was already used. Make a new one in the Bridge and paste that. If you did not use it, disable it there.');
        }
        if ($response->failed() || ! self::allowed($accessUrl) || parse_url($accessUrl, PHP_URL_USER) === null) {
            throw new BankError('SimpleFIN did not give an access address for this token. Make a new token in the Bridge and try again.');
        }

        return $accessUrl;
    }

    /** Every account, with posted transactions from $since on. */
    public function fetch(string $accessUrl, CarbonInterface $since): FeedResult
    {
        $parts = parse_url($accessUrl);
        if (! self::allowed($accessUrl) || ! isset($parts['user'], $parts['host'])) {
            throw new BankError('This SimpleFIN connection is not usable any more. Remove it and connect again with a new token.');
        }

        $base = 'https://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').rtrim($parts['path'] ?? '', '/');

        try {
            $response = Http::timeout(60)->acceptJson()
                ->withBasicAuth(rawurldecode($parts['user']), rawurldecode($parts['pass'] ?? ''))
                ->get($base.'/accounts', ['start-date' => $since->getTimestamp()]);
        } catch (ConnectionException) {
            throw new BankError('SimpleFIN could not be reached. It will try again at the next sync.');
        }

        if ($response->status() === 403 || $response->status() === 401) {
            throw new BankError('SimpleFIN refused this connection. It may have been disabled in the Bridge: remove it here and connect again with a new token.', true);
        }
        if ($response->failed()) {
            throw new BankError('SimpleFIN answered with an error. It will try again at the next sync.');
        }

        $accounts = [];
        $added = [];

        foreach ((array) $response->json('accounts', []) as $account) {
            $id = (string) ($account['id'] ?? '');
            if ($id === '') {
                continue;
            }

            $accounts[] = [
                'id' => $id,
                'name' => mb_substr(trim(($account['org']['name'] ?? '').' '.($account['name'] ?? 'Account')), 0, 100),
                'mask' => null,
                'currency' => is_string($account['currency'] ?? null) && strlen($account['currency']) === 3 ? strtoupper($account['currency']) : null,
                'type' => null,
                'balance' => Amount::parse((string) ($account['balance'] ?? '')),
            ];

            foreach ((array) ($account['transactions'] ?? []) as $transaction) {
                $amount = Amount::parse((string) ($transaction['amount'] ?? ''));
                if (! empty($transaction['pending']) || $amount === null || empty($transaction['posted']) || ! isset($transaction['id'])) {
                    continue;
                }

                $payee = trim((string) ($transaction['payee'] ?? '') ?: (string) ($transaction['description'] ?? ''));
                $added[$id][] = new StatementLine(
                    date: CarbonImmutable::createFromTimestamp((int) $transaction['posted'], config('finances.timezone'))->startOfDay(),
                    amount: $amount,
                    payee: $payee === '' ? null : mb_substr(preg_replace('/\s+/', ' ', $payee), 0, 200),
                    bankId: (string) $transaction['id'],
                );
            }
        }

        $errors = array_merge((array) $response->json('errors', []), (array) $response->json('errlist', []));
        if ($accounts === [] && $errors !== []) {
            $first = $errors[0];

            throw new BankError('SimpleFIN said: '.mb_substr(is_array($first) ? (string) ($first['msg'] ?? json_encode($first)) : (string) $first, 0, 300));
        }

        return new FeedResult($accounts, $added);
    }

    /** An https address on a host listed in SIMPLEFIN_HOSTS. */
    public static function allowed(string $url): bool
    {
        $parts = parse_url($url);
        if (($parts['scheme'] ?? null) !== 'https' || ! isset($parts['host'])) {
            return false;
        }

        return in_array(strtolower($parts['host']), config('services.simplefin.hosts'), true);
    }
}
