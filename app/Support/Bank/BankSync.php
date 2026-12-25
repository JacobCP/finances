<?php

namespace App\Support\Bank;

use App\Enums\BalanceSource;
use App\Enums\BankProvider;
use App\Enums\ConnectionStatus;
use App\Enums\InvestmentAccess;
use App\Jobs\SyncBankConnection;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\Entry;
use App\Support\Import\Importer;
use App\Support\Import\StatementLine;
use App\Support\Ledger;
use App\Support\Reconciliation;
use App\Support\Rules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * One sync of one bank connection. The bank is asked first, outside any
 * database transaction; then everything it said is written in one, the
 * cursor included, so a sync either lands whole or not at all and the next
 * one starts from the same place.
 *
 * New lines are written through Importer::record, with the same key a file
 * import uses ("{account}:id:{bank id}"), so a line lands through rules or
 * in Review exactly as an imported one does, and arrives only once. Lines
 * dated before the account's `feed_from` are left out, so a feed never runs
 * over an opening balance. The bank's balance is kept as today's balance
 * check, which the account page compares with the books.
 *
 * An investment account is fed its cash alone: what moved it, and the cash
 * balance. What its holdings are worth never becomes a line here.
 */
class BankSync
{
    public function __construct(private PlaidClient $plaid, private SimpleFinClient $simplefin) {}

    /** @return array{added: int, placed: int, changed: int, removed: int} */
    public function run(BankConnection $connection): array
    {
        // Where this sync starts from. Tying a new account resets these
        // while a sync may be running; that reset must outlive this sync.
        $startedFrom = (int) $connection->resets;
        $startedAt = now();
        $result = $this->fetch($connection);
        $mapped = $connection->accounts()->get()->keyBy('feed_account_id');
        $cash = $this->investmentCash($connection, $result, $mapped);
        $counts = ['added' => 0, 'placed' => 0, 'changed' => 0, 'removed' => 0];
        $problems = [];
        $resetMeanwhile = false;

        DB::transaction(function () use ($connection, $result, $cash, $mapped, $startedFrom, $startedAt, &$counts, &$problems, &$resetMeanwhile) {
            $now = BankConnection::query()->lockForUpdate()->find($connection->id);
            $resetMeanwhile = $now !== null && (int) $now->resets !== $startedFrom;

            $rules = new Rules;
            $feeds = collect($result->accounts)->keyBy('id');

            foreach ($mapped as $feedId => $account) {
                $feed = $feeds[$feedId] ?? null;
                if ($feed && $feed['currency'] !== null && $feed['currency'] !== $account->currency->value) {
                    $problems[] = "{$account->name} is in {$feed['currency']} at the bank but {$account->currency->value} here, so nothing was taken for it.";

                    continue;
                }

                $lines = $this->fromFeedStart($account, [...($result->added[$feedId] ?? []), ...($cash['lines'][$feedId] ?? [])]);
                $keys = Importer::keys($account, $lines);
                $existing = Importer::existing($keys);
                foreach ($lines as $i => $line) {
                    if (isset($existing[$keys[$i]])) {
                        continue;
                    }
                    $existing[$keys[$i]] = true;
                    $counts['added']++;
                    $counts['placed'] += Importer::record($account, $line, $keys[$i], $rules) ? 1 : 0;
                }

                $changed = $result->modified[$feedId] ?? [];
                foreach ($changed as $line) {
                    $entry = Entry::query()->where('external_id', Importer::bankKey($account, (string) $line->bankId))->first();
                    if ($entry && $entry->kind->isPlacedLikeATransaction()) {
                        Ledger::followBank($entry, $line->date, $line->amount);
                        $counts['changed']++;
                    }
                }

                foreach ($result->removed[$feedId] ?? [] as $bankId) {
                    $entry = Entry::query()->where('external_id', Importer::bankKey($account, $bankId))->first();
                    if ($entry && $entry->kind->isPlacedLikeATransaction()) {
                        Ledger::deleteTransaction($entry);
                        $counts['removed']++;
                    }
                }

                // An investment account's cash is checked only once its lines
                // were read, or the books would look off by what is still to
                // come. A check from before then may hold its whole value.
                $isInvestment = ($feed['type'] ?? null) === 'investment';
                $complete = ! $isInvestment || $cash['read'] || $cash['access'] === null || $cash['access'] === InvestmentAccess::Unsupported;
                if ($isInvestment && ($feed['balance'] === null || (! $complete && $connection->investments_synced_at === null))) {
                    $account->balanceChecks()->where('source', BalanceSource::Bank)->delete();
                }
                if ($feed && $feed['balance'] !== null && $complete) {
                    Reconciliation::record($account, now(config('finances.timezone')), BalanceSource::Bank, $feed['balance']);
                }
            }

            $connection->update([
                'feed_accounts' => $result->accounts,
                'status' => $cash['expired'] ? ConnectionStatus::Expired : ConnectionStatus::Connected,
                'last_error' => implode(' ', array_filter([...$problems, $cash['said']])) ?: null,
                'investments' => $cash['access'],
            ]);

            // A reset made while this sync ran stays, so the next sync
            // starts from the beginning for the account just tied. An
            // account skipped for its currency would lose its lines for good
            // past a new cursor; the old one stays until it is fixed.
            if (! $resetMeanwhile) {
                $connection->update([
                    'cursor' => $problems === [] ? ($result->cursor ?? $connection->cursor) : $connection->cursor,
                    'last_synced_at' => now(),
                ]);
                if ($cash['read'] && $problems === []) {
                    $connection->update(['investments_synced_at' => $startedAt]);
                }
            }
        });

        // The sync asked for with the reset was dropped while this one ran
        // (two never run at once); ask again once this one has let go.
        if ($resetMeanwhile) {
            SyncBankConnection::dispatch($connection->id)->delay(now()->addMinute());
        }

        return $counts;
    }

    /** Ask the bank, or say why not. */
    private function fetch(BankConnection $connection): FeedResult
    {
        if ($connection->provider === BankProvider::Plaid) {
            return $this->plaid->sync($connection->credentials, $connection->cursor);
        }

        // SimpleFIN has no cursor: ask from a little before the last sync,
        // since banks post late, but never further back than the earliest
        // feed start or the 90 days SimpleFIN allows.
        $earliest = $connection->accounts()->min('feed_from');
        $since = $connection->last_synced_at?->copy()->subDays(10) ?? now()->subDays(89);
        if ($earliest !== null && $connection->last_synced_at === null) {
            $since = now()->parse($earliest);
        }
        $since = $since->max(now()->subDays(89));

        return $this->simplefin->fetch($connection->credentials, $since);
    }

    /**
     * The cash lines of the investment accounts brought in. Trouble here is
     * said on the connection and never holds up its other accounts, and a
     * later sync reads from the same day, so nothing is lost by it.
     *
     * @param  Collection<string, Account>  $mapped
     * @return array{access: InvestmentAccess|null, read: bool, expired: bool, said: string|null, lines: array<string, list<StatementLine>>}
     */
    private function investmentCash(BankConnection $connection, FeedResult $result, Collection $mapped): array
    {
        $none = ['access' => $result->investments, 'read' => false, 'expired' => false, 'said' => null, 'lines' => []];
        $ids = collect($result->accounts)->where('type', 'investment')->pluck('id')->all();
        $investing = $mapped->filter(fn (Account $account) => in_array($account->feed_account_id, $ids, true));

        if ($investing->isEmpty() || $result->investments !== InvestmentAccess::Allowed) {
            return $none;
        }

        // Banks report trades late, so each read goes back over two weeks.
        $from = $connection->investments_synced_at?->toImmutable()->subDays(14)
            ?? CarbonImmutable::parse($investing->min('feed_from') ?? now()->subMonths(24));

        try {
            $answer = $this->plaid->investmentLines($connection->credentials, $from);

            return ['read' => true, 'said' => $this->unclear($investing, $answer['unclear']), 'lines' => $answer['lines']] + $none;
        } catch (BankError $error) {
            $refused = in_array($error->code_, ['ADDITIONAL_CONSENT_REQUIRED', 'ACCESS_NOT_GRANTED'], true);

            return [
                'access' => $refused ? InvestmentAccess::Needed : $result->investments,
                'expired' => $error->loginRequired,
                'said' => "Investment cash: {$error->getMessage()}",
            ] + $none;
        }
    }

    /**
     * Name what the bank reported but the books could not take, so a
     * difference in the cash has its reason beside it.
     *
     * @param  Collection<string, Account>  $investing
     * @param  array<string, list<array{date: string, text: string}>>  $unclear
     */
    private function unclear(Collection $investing, array $unclear): ?string
    {
        $said = [];
        foreach ($investing as $account) {
            $from = $account->feed_from?->toDateString() ?? '';
            foreach ($unclear[$account->feed_account_id] ?? [] as $line) {
                if ($line['date'] >= $from) {
                    $said[] = "{$line['text']} on {$line['date']}";
                }
            }
        }
        if ($said === []) {
            return null;
        }
        $more = count($said) - 3;

        return 'Investment cash: left out, because the bank does not say how it moved the cash: '.implode('; ', array_slice($said, 0, 3)).($more > 0 ? "; and {$more} more" : '').'. Enter it by hand if the cash is off.';
    }

    /**
     * @param  list<StatementLine>  $lines
     * @return list<StatementLine>
     */
    private function fromFeedStart(Account $account, array $lines): array
    {
        if ($account->feed_from === null) {
            return $lines;
        }

        return array_values(array_filter($lines, fn (StatementLine $line) => $line->date->toDateString() >= $account->feed_from->toDateString()));
    }

    /**
     * Write what a failed sync means for the connection, so it never sits
     * looking connected when it is not.
     */
    public static function failed(BankConnection $connection, \Throwable $error): void
    {
        if ($error instanceof BankError) {
            $connection->update([
                'status' => $error->loginRequired ? ConnectionStatus::Expired : ConnectionStatus::Failing,
                'last_error' => $error->getMessage(),
            ]);

            return;
        }

        Log::error('Bank sync failed', ['connection' => $connection->id, 'error' => $error->getMessage()]);
        $connection->update([
            'status' => ConnectionStatus::Failing,
            'last_error' => 'The sync failed on this side. It will try again at the next sync.',
        ]);
    }
}
