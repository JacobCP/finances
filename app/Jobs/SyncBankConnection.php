<?php

namespace App\Jobs;

use App\Enums\BankProvider;
use App\Enums\ConnectionStatus;
use App\Models\BankConnection;
use App\Support\Bank\BankError;
use App\Support\Bank\BankSync;
use App\Support\Bank\PlaidClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sync one bank connection off the request (AGENTS.md: anything with a
 * network in the way goes on a queue). Every way out writes the connection's
 * state: Connected on success, Expired when the bank wants a new sign-in,
 * Failing otherwise. Two syncs of one connection never run at once, so the
 * same line can't be claimed twice.
 */
class SyncBankConnection implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Room for the several calls one sync makes, and under the queue's retry_after of 90. */
    public int $timeout = 85;

    public function __construct(public int $connectionId) {}

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping((string) $this->connectionId))->dontRelease()->expireAfter(600)];
    }

    public function handle(BankSync $sync): void
    {
        $connection = BankConnection::find($this->connectionId);
        if (! $connection) {
            return;
        }

        // Integrations degrade: with no Plaid keys there is nothing to ask,
        // and that is a setup step, not a failure of the bank.
        if ($connection->provider === BankProvider::Plaid && ! PlaidClient::configured()) {
            Log::warning('Plaid sync skipped: PLAID_CLIENT_ID and PLAID_SECRET are not set.');
            $connection->update(['last_error' => 'Plaid is not set up on this server yet, so nothing was synced. Add PLAID_CLIENT_ID and PLAID_SECRET.']);

            return;
        }

        try {
            $sync->run($connection);
        } catch (BankError $error) {
            BankSync::failed($connection, $error);
        }
    }

    public function failed(?Throwable $error): void
    {
        $connection = BankConnection::find($this->connectionId);
        if ($connection && $error) {
            BankSync::failed($connection, $error);
        } elseif ($connection) {
            $connection->update(['status' => ConnectionStatus::Failing]);
        }
    }
}
