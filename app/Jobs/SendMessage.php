<?php

namespace App\Jobs;

use App\Enums\MessageStatus;
use App\Models\Message;
use App\Notifications\MessageFailed;
use App\Services\Sms;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;
use Twilio\Exceptions\TwilioException;

/**
 * The one integration call in this app, on a queue — which is where every call
 * to Twilio, Resend or anything else with a network in the way belongs. The
 * request hands the work over and returns; the row's state is what the user
 * watches instead of a spinner.
 *
 * The message is marked SCHEDULED where it is dispatched, so no row sits on
 * QUEUED with a Send button under it while a worker is already sending it.
 * This job owns the two terminal states, and every path out of it writes one.
 *
 * Both ways of reaching FAILED go through markFailed(), which is also where the
 * owner gets emailed. Keeping that in one method is what stops the two obvious
 * bugs: an email per attempt, or a message that dies quietly because only one
 * of the two paths remembered to send one.
 */
class SendMessage implements ShouldQueue
{
    use Queueable;

    /** Attempts, and the seconds to wait before the second and third of them. */
    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60];

    /** A message deleted before the worker reached it is not a failure. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public Message $message) {}

    public function handle(Sms $sms): void
    {
        try {
            $sms->send($this->message->recipient, $this->message->body);
        } catch (TwilioException $e) {
            // A carrier rejection is an answer, not an outage: retrying sends
            // the same message to the same bad number. Store it and stop. The
            // attempts above are for the job's own bad days — an unreachable
            // database, a worker killed mid-run — which do come back.
            //
            // This path returns rather than rethrows, so the job succeeds and
            // failed() never runs: exactly one of the two writes FAILED, and
            // exactly one email goes out.
            $this->markFailed($e->getMessage());

            return;
        }

        // Assigned rather than mass-assigned: these three are not fillable, so
        // this is the only shape that can write them. See Message::$fillable.
        $this->message->status = MessageStatus::Sent;
        $this->message->sent_at = now();
        $this->message->failure_reason = null;
        $this->message->save();
    }

    /**
     * Out of attempts. Without this the row would sit on SCHEDULED forever,
     * which is the worst state to leave a queue in: nothing happened and
     * nothing says so.
     */
    public function failed(?Throwable $e): void
    {
        $this->markFailed($e?->getMessage() ?: 'The send gave up after several attempts. Try again.');
    }

    /**
     * The only place FAILED is written, and so the only place the owner is
     * told. The email is itself queued, so a slow or unreachable mail provider
     * cannot hold up the worker or lose the state change that already landed.
     */
    private function markFailed(string $reason): void
    {
        $this->message->status = MessageStatus::Failed;
        $this->message->failure_reason = $reason;
        $this->message->save();

        $this->message->user->notify(new MessageFailed($this->message));
    }
}
