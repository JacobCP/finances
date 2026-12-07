<?php

namespace Tests\Feature;

use App\Enums\MessageStatus;
use App\Jobs\SendMessage;
use App\Models\Message;
use App\Models\User;
use App\Notifications\MessageFailed;
use App\Services\Sms;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;
use Twilio\Exceptions\TwilioException;

/**
 * The email example lives in its own file rather than in MessagesTest, because
 * what it is really covering is the mail integration — the thing the next
 * agent will come looking for when it has to send something.
 */
class MessageFailedNotificationTest extends TestCase
{
    use RefreshDatabase;

    /** An Sms that always gets a carrier rejection. */
    private function rejectingSms(string $reason = 'Unreachable number.'): void
    {
        $this->swap(Sms::class, new class($reason) extends Sms
        {
            public function __construct(private string $reason) {}

            public function send(string $to, string $body): ?string
            {
                throw new TwilioException($this->reason);
            }
        });
    }

    public function test_a_carrier_rejection_emails_the_owner(): void
    {
        Notification::fake();

        $this->rejectingSms();

        $user = User::factory()->create();
        $message = Message::factory()->for($user)->create(['status' => MessageStatus::Scheduled]);

        (new SendMessage($message))->handle(app(Sms::class));

        Notification::assertSentTo(
            $user,
            MessageFailed::class,
            fn (MessageFailed $notification) => $notification->message->is($message),
        );
    }

    public function test_running_out_of_attempts_emails_the_owner(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $message = Message::factory()->for($user)->create(['status' => MessageStatus::Scheduled]);

        (new SendMessage($message))->failed(new RuntimeException('The worker went away.'));

        Notification::assertSentTimes(MessageFailed::class, 1);
        Notification::assertSentTo($user, MessageFailed::class);
    }

    public function test_a_sent_message_emails_nobody(): void
    {
        Notification::fake();

        $this->swap(Sms::class, Sms::unconfigured());

        $message = Message::factory()->create(['status' => MessageStatus::Scheduled]);

        (new SendMessage($message))->handle(app(Sms::class));

        $this->assertSame(MessageStatus::Sent, $message->refresh()->status);

        Notification::assertNothingSent();
    }

    public function test_only_the_owner_hears_about_it(): void
    {
        Notification::fake();

        $this->rejectingSms();

        $owner = User::factory()->create();
        $bystander = User::factory()->create();
        $message = Message::factory()->for($owner)->create(['status' => MessageStatus::Scheduled]);

        (new SendMessage($message))->handle(app(Sms::class));

        Notification::assertSentTo($owner, MessageFailed::class);
        Notification::assertNotSentTo($bystander, MessageFailed::class);
    }

    /**
     * The point of ShouldQueue: the mail provider is called by a worker, so a
     * slow one cannot hold up whatever asked for the email.
     */
    public function test_the_email_is_queued_rather_than_sent_inline(): void
    {
        Queue::fake();

        $this->rejectingSms();

        $message = Message::factory()->create(['status' => MessageStatus::Scheduled]);

        (new SendMessage($message))->handle(app(Sms::class));

        Queue::assertPushed(
            SendQueuedNotifications::class,
            fn (SendQueuedNotifications $job) => $job->notification instanceof MessageFailed,
        );

        $this->assertInstanceOf(ShouldQueue::class, new MessageFailed($message));
    }

    /**
     * No Resend key here and none in a fresh clone — the mailer still renders
     * and hands off, which is the whole degraded-path bargain. In this suite
     * that is MAIL_MAILER=array; in a clone it is MAIL_MAILER=log and the same
     * body lands in storage/logs.
     */
    public function test_the_email_says_which_message_why_and_what_to_do_next(): void
    {
        $this->rejectingSms('The number is not in service.');

        $user = User::factory()->create(['name' => 'Dana']);
        $message = Message::factory()->for($user)->create([
            'status' => MessageStatus::Scheduled,
            'recipient' => '+15551234567',
            'body' => 'Your shift starts at 09:00.',
        ]);

        (new SendMessage($message))->handle(app(Sms::class));

        $sent = Mail::getSymfonyTransport()->messages();

        $this->assertCount(1, $sent);

        $email = $sent[0]->getOriginalMessage();
        $body = $email->getHtmlBody();

        $this->assertSame($user->email, $email->getTo()[0]->getAddress());
        $this->assertSame('Your message to +15551234567 was not sent', $email->getSubject());

        $this->assertStringContainsString('Dana', $body);
        $this->assertStringContainsString('+15551234567', $body);
        $this->assertStringContainsString('The number is not in service.', $body);
        $this->assertStringContainsString('Your shift starts at 09:00.', $body);
        $this->assertStringContainsString('press Send on that row to try again', $body);
        $this->assertStringContainsString(route('messages'), $body);
    }
}
