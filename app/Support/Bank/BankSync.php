<?php

namespace App\Support\Bank;

use App\Enums\BalanceSource;
use App\Enums\BankProvider;
use App\Enums\ConnectionStatus;
use App\Jobs\SyncBankConnection;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\Entry;
use App\Support\Import\Importer;
use App\Support\Import\StatementLine;
use App\Support\Ledger;
use App\Support\Reconciliation;
use App\Support\Rules;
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
 */
class BankSync
{
    public function __construct(private PlaidClient $plaid, private SimpleFinClient $simplefin) {}

    /** @return array{added: int, placed: int, changed: int, removed: int} */
    public function run(BankConnection $connection): array
    {
        // Where this sync starts from. Tying a new account resets these
        // while a sync may be running; that reset must outlive this sync.
        $startedFrom = [$connection->cursor, $connection->last_synced_at?->getTimestamp()];
        $result = $this->fetch($connection);
        $mapped = $connection->accounts()->get()->keyBy('feed_account_id');
        $counts = ['added' => 0, 'placed' => 0, 'changed' => 0, 'removed' => 0];
        $problems = [];
        $resetMeanwhile = false;

        DB::transaction(function () use ($connection, $result, $mapped, $startedFrom, &$counts, &$problems, &$resetMeanwhile) {
            $now = BankConnection::query()->lockForUpdate()->find($connection->id);
            $resetMeanwhile = $now !== null && [$now->cursor, $now->last_synced_at?->getTimestamp()] !== $startedFrom;

            $rules = new Rules;
            $feeds = collect($result->accounts)->keyBy('id');

            foreach ($mapped as $feedId => $account) {
                $feed = $feeds[$feedId] ?? null;
                if ($feed && $feed['currency'] !== null && $feed['currency'] !== $account->currency->value) {
                    $problems[] = "{$account->name} is in {$feed['currency']} at the bank but {$account->currency->value} here, so nothing was taken for it.";

                    continue;
                }

                $lines = $this->fromFeedStart($account, $result->added[$feedId] ?? []);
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

                if ($feed && $feed['balance'] !== null) {
                    Reconciliation::record($account, now(config('finances.timezone')), BalanceSource::Bank, $feed['balance']);
                }
            }

            $connection->update([
                'feed_accounts' => $result->accounts,
                'status' => ConnectionStatus::Connected,
                'last_error' => $problems === [] ? null : implode(' ', $problems),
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
