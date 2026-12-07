<?php

use App\Enums\MessageStatus;
use App\Jobs\SendMessage;
use App\Models\Message;
use App\Services\Sms;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Component;

new class extends Component
{
    public string $recipient = '';

    public string $body = '';

    /** @return array<string, string> */
    protected function rules(): array
    {
        return [
            'recipient' => ['required', 'regex:/^\+[1-9]\d{7,14}$/'],
            'body' => ['required', 'string', 'max:1600'],
        ];
    }

    /**
     * Say what went wrong and what to do about it. Laravel's defaults name the
     * rule ("the recipient format is invalid"), which tells nobody anything.
     *
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'recipient.required' => 'Who is this going to?',
            'recipient.regex' => 'Use the international format, like +15551234567.',
            'body.required' => 'Write something to send.',
            'body.max' => 'That is longer than a message can be. Trim it to 1600 characters.',
        ];
    }

    public function queue(): void
    {
        $this->validate();

        Auth::user()->messages()->create([
            'recipient' => $this->recipient,
            'body' => $this->body,
        ]);

        $this->reset('recipient', 'body');
    }

    /**
     * Hands one message to the queue. The check that it is yours happens here,
     * in the request, where the authenticated user is — a job runs with no
     * session and must never be the thing deciding who owns a row.
     *
     * SCHEDULED is written here rather than in the job so the row stops
     * offering a Send button the moment it is handed over.
     *
     * One conditional write claims the row, and the dispatch happens only if
     * that write found something to change. Read the row, decide, then write
     * it — the obvious shape — and two clicks both read QUEUED, both decide to
     * send, and the message goes out twice. Hiding the button does not help:
     * the method is callable whatever the markup says. This is the shape to
     * copy for any state a user can move: claiming a shift, booking the last
     * seat, approving an expense once.
     */
    public function send(int $id): void
    {
        // Two different failures, so two different answers. Somebody else's
        // message is an error and says so; a message already on its way is not
        // an error, it is just nothing left to do.
        $message = Auth::user()->messages()->findOrFail($id);

        // QUEUED is the waiting state; FAILED is a finished attempt you are
        // allowed to try again. SCHEDULED and SENT are not — and putting that
        // in the where clause rather than in an if is the whole point: the
        // database decides once, for whichever request arrives first.
        $claimed = Auth::user()->messages()
            ->whereKey($message->id)
            ->whereIn('status', [MessageStatus::Queued, MessageStatus::Failed])
            ->update([
                'status' => MessageStatus::Scheduled,
                'failure_reason' => null,
            ]);

        if ($claimed === 0) {
            return;
        }

        SendMessage::dispatch($message);
    }

    public function with(): array
    {
        return [
            'messages' => Auth::user()->messages()->latest()->limit(25)->get(),
            'smsConfigured' => app(Sms::class)->configured(),
        ];
    }
}; ?>

<section class="grid gap-10 lg:grid-cols-[minmax(0,1fr)_20rem] lg:gap-12">
    <div>
        <div class="flex items-baseline justify-between gap-4">
            <h1 class="text-2xl">Queue</h1>
            <p class="text-sm text-slate">{{ $messages->count() }} shown</p>
        </div>

        @if ($messages->isEmpty())
            <p class="mt-6 border border-dashed border-rule-strong p-6 text-sm text-slate">
                Nothing queued yet. Add a message and it will appear here.
            </p>
        @else
            <ul class="mt-6 grid gap-3">
                @foreach ($messages as $message)
                    <li class="rounded-md border bg-surface p-3">
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                            <span class="text-sm font-medium {{ $message->status->tone() }}">{{ $message->status->getLabel() }}</span>
                            <span class="text-sm" data-numeric>{{ $message->recipient }}</span>

                            <time class="ml-auto text-xs text-slate-soft" datetime="{{ $message->created_at->toIso8601String() }}">
                                {{ $message->created_at->format('j M Y, H:i') }}
                            </time>
                        </div>

                        <p class="mt-2 text-sm text-ink">{{ $message->body }}</p>

                        @if ($message->failure_reason)
                            <p class="mt-1 text-xs text-alert">{{ $message->failure_reason }}</p>
                        @endif

                        @if ($message->status === MessageStatus::Queued)
                            <flux:button
                                size="sm"
                                variant="ghost"
                                class="mt-2"
                                wire:click="send({{ $message->id }})"
                                wire:loading.attr="disabled"
                            >
                                Send now
                            </flux:button>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </div>

    <aside>
        <h2 class="text-lg">New message</h2>

        @unless ($smsConfigured)
            <p class="mt-3 text-xs text-slate">
                Twilio isn't configured, so sends are written to the log instead. Add the TWILIO_*
                keys to .env to send for real.
            </p>
        @endunless

        <form wire:submit="queue" class="mt-4 grid gap-4">
            <flux:input
                wire:model="recipient"
                label="To"
                placeholder="+15551234567"
                inputmode="tel"
                class="font-mono"
            />

            <flux:textarea wire:model="body" label="Message" rows="4" />

            <flux:button type="submit" variant="primary" class="h-10 w-full">
                <span wire:loading.remove wire:target="queue">Queue message</span>
                <span wire:loading wire:target="queue">Queueing…</span>
            </flux:button>
        </form>
    </aside>
</section>
