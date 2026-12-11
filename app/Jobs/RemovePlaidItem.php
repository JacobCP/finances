<?php

namespace App\Jobs;

use App\Support\Bank\BankError;
use App\Support\Bank\PlaidClient;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Tell Plaid to forget an item once Jacob removes its connection, so it
 * stops counting toward the plan's logins. The access token rides in the
 * job, so the job is encrypted on the queue like the token is in the table.
 * The connection is already gone here; if Plaid can't be told, that is
 * logged, and the item can be removed from Plaid's dashboard.
 */
class RemovePlaidItem implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public string $accessToken) {}

    public function handle(PlaidClient $plaid): void
    {
        if (! PlaidClient::configured()) {
            Log::warning('Plaid item not removed: PLAID_CLIENT_ID and PLAID_SECRET are not set.');

            return;
        }

        try {
            $plaid->remove($this->accessToken);
        } catch (BankError $error) {
            // Plaid unreachable or busy: let the queue try again. Anything
            // else (an item already gone, say) will not change on a retry.
            if ($error->code_ === null || $error->code_ === '' || in_array($error->code_, ['INTERNAL_SERVER_ERROR', 'RATE_LIMIT_EXCEEDED', 'PLANNED_MAINTENANCE'], true)) {
                throw $error;
            }
            Log::warning('Plaid item not removed', ['error' => $error->getMessage()]);
        }
    }

    public function failed(?\Throwable $error): void
    {
        Log::warning('Plaid item not removed after retries; remove it in Plaid\'s dashboard.', ['error' => $error?->getMessage()]);
    }
}
