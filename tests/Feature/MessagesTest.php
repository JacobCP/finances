<?php

namespace Tests\Feature;

use App\Enums\MessageStatus;
use App\Jobs\SendMessage;
use App\Models\Message;
use App\Models\User;
use App\Services\Sms;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Volt\Volt;
use RuntimeException;
use Tests\TestCase;
use Twilio\Exceptions\TwilioException;

class MessagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $this->get('/messages')->assertRedirect('/login');
    }

    public function test_the_queue_lists_only_your_own_messages(): void
    {
        $user = User::factory()->create();
        $mine = Message::factory()->for($user)->create(['body' => 'Mine']);
        Message::factory()->create(['body' => 'Not mine']);

        $this->actingAs($user)
            ->get('/messages')
            ->assertOk()
            ->assertSee($mine->body)
            ->assertDontSee('Not mine');
    }

    public function test_a_message_can_be_queued(): void
    {
        $user = User::factory()->create();

        Volt::actingAs($user)
            ->test('messages.index')
            ->set('recipient', '+15551234567')
            ->set('body', 'Your shift starts at 09:00.')
            ->call('queue')
            ->assertHasNoErrors();

        $this->assertSame(1, $user->messages()->count());
        $this->assertSame(MessageStatus::Queued, $user->messages()->first()->status);
    }

    public function test_a_recipient_must_be_in_international_format(): void
    {
        $user = User::factory()->create();

        Volt::actingAs($user)
            ->test('messages.index')
            ->set('recipient', '555-1234')
            ->set('body', 'Hello')
            ->call('queue')
            ->assertHasErrors('recipient');

        $this->assertSame(0, $user->messages()->count());
    }

    public function test_sending_dispatches_a_job_and_schedules_the_message(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $message = Message::factory()->for($user)->failed('An older attempt.')->create();

        Volt::actingAs($user)
            ->test('messages.index')
            ->call('send', $message->id);

        Queue::assertPushed(SendMessage::class, fn (SendMessage $job) => $job->message->is($message));

        $message->refresh();

        $this->assertSame(MessageStatus::Scheduled, $message->status);
        $this->assertNull($message->failure_reason);
    }

    /**
     * The example is copied more than it is read, so the thing it must not
     * teach is a read-then-write on a state a user can move. Two clicks, two
     * tabs, or one replayed request all reach send(); before the conditional
     * update, all of them dispatched, and the message went out twice.
     */
    public function test_sending_twice_only_dispatches_once(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $message = Message::factory()->for($user)->create(['status' => MessageStatus::Queued]);

        Volt::actingAs($user)
            ->test('messages.index')
            ->call('send', $message->id)
            ->call('send', $message->id);

        Queue::assertPushed(SendMessage::class, 1);
    }

    public function test_a_message_already_on_its_way_is_not_sent_again(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $sent = Message::factory()->for($user)->sent()->create();

        Volt::actingAs($user)
            ->test('messages.index')
            ->call('send', $sent->id);

        Queue::assertNothingPushed();
        $this->assertSame(MessageStatus::Sent, $sent->refresh()->status);
    }

    /**
     * Ownership here is a 404, not a 403: the query is scoped to the signed-in
     * user, so somebody else's row is simply not found, and the app never
     * confirms it exists. That choice decides how the test is written, and the
     * two shapes are not interchangeable — copying this one for an
     * authorization check is a wasted cycle, so it is worth thirty seconds now.
     *
     * findOrFail throws, and Livewire lets it through, so the assertion is
     * expectException(ModelNotFoundException::class) as below.
     *
     * abort_unless($user->is_admin, 403) does not throw past Livewire — it is
     * caught and turned into a response — so the assertion for one of those is:
     *
     *     Volt::actingAs($user)->test('...')->call('...')->assertForbidden();
     *
     * expectException on that second case never fires and the test passes
     * having proved nothing, which is the worst of the two ways to be wrong.
     */
    public function test_you_cannot_send_somebody_elses_message(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $theirs = Message::factory()->create();

        $this->expectException(ModelNotFoundException::class);

        try {
            Volt::actingAs($user)
                ->test('messages.index')
                ->call('send', $theirs->id);
        } finally {
            Queue::assertNothingPushed();
            $this->assertSame(MessageStatus::Queued, $theirs->refresh()->status);
        }
    }

    public function test_the_job_marks_the_message_sent(): void
    {
        // An unconfigured Sms logs instead of calling Twilio, which is exactly
        // what a test wants — no HTTP fake needed. Sms::unconfigured() rather
        // than new Sms(null, ...): the constructor falls back to config on
        // null, so the obvious spelling calls the carrier for anyone whose
        // .env has real keys in it.
        $this->swap(Sms::class, Sms::unconfigured());

        $message = Message::factory()->create(['status' => MessageStatus::Scheduled]);

        (new SendMessage($message))->handle(app(Sms::class));

        $message->refresh();

        $this->assertSame(MessageStatus::Sent, $message->status);
        $this->assertNotNull($message->sent_at);
        $this->assertNull($message->failure_reason);
    }

    public function test_the_job_stores_the_reason_the_carrier_gave(): void
    {
        $this->swap(Sms::class, new class extends Sms
        {
            public function send(string $to, string $body): ?string
            {
                throw new TwilioException('Unreachable number.');
            }
        });

        $message = Message::factory()->create(['status' => MessageStatus::Scheduled]);

        (new SendMessage($message))->handle(app(Sms::class));

        $message->refresh();

        $this->assertSame(MessageStatus::Failed, $message->status);
        $this->assertSame('Unreachable number.', $message->failure_reason);
        $this->assertNull($message->sent_at);
    }

    public function test_a_job_that_runs_out_of_attempts_leaves_the_message_failed(): void
    {
        $message = Message::factory()->create(['status' => MessageStatus::Scheduled]);

        (new SendMessage($message))->failed(new RuntimeException('The worker went away.'));

        $message->refresh();

        $this->assertSame(MessageStatus::Failed, $message->status);
        $this->assertSame('The worker went away.', $message->failure_reason);
    }

    /** The whole path, with the queue running inline as phpunit.xml sets it. */
    public function test_sending_marks_the_message_sent_end_to_end(): void
    {
        $this->swap(Sms::class, Sms::unconfigured());

        $user = User::factory()->create();
        $message = Message::factory()->for($user)->create();

        Volt::actingAs($user)
            ->test('messages.index')
            ->call('send', $message->id);

        $message->refresh();

        $this->assertSame(MessageStatus::Sent, $message->status);
        $this->assertNotNull($message->sent_at);
    }
}
