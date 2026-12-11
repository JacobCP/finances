<?php

use App\Support\EntryLine;
use App\Support\Ledger;
use App\Support\Money;
use App\Support\Navigation;
use Livewire\Volt\Component;

/*
 * The command bar: the one loud thing on every screen (.specs/design.md,
 * Components). An entry is typed as a line, `84.20 Kroger Month Money`, and
 * runs on Enter; App\Support\EntryLine reads it. `/` focuses it from
 * anywhere; resources/js/app.js holds the keys. A line it cannot read is kept,
 * with what to change; a recorded one is cleared and said back with a link.
 */
new class extends Component {
    public string $line = '';

    public ?string $reply = null;

    public ?string $replyUrl = null;

    public bool $failed = false;

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['line' => ['required', 'string', 'max:500']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'line.required' => 'Type an entry, such as 84.20 Kroger Month Money.',
            'line.max' => 'Keep it to one line of up to 500 characters.',
        ];
    }

    public function run(): void
    {
        $this->reply = null;
        $this->replyUrl = null;
        $this->failed = false;
        $this->validate();

        $parsed = EntryLine::parse($this->line);

        if (is_string($parsed)) {
            $this->failed = true;
            $this->reply = $parsed;

            return;
        }

        $entry = Ledger::recordTransaction(
            account: $parsed->account,
            date: now(config('finances.timezone')),
            payee: $parsed->payee,
            amount: $parsed->amount,
            splits: $parsed->envelope ? [['envelope_id' => $parsed->envelope->id, 'amount' => $parsed->amount]] : [],
        );

        $what = Money::format(abs($parsed->amount)).' '.$parsed->account->currency->value
            .($parsed->payee ? ($parsed->amount < 0 ? ' at ' : ' from ').$parsed->payee : '')
            .($parsed->amount < 0 ? ' out of ' : ' into ').$parsed->account->name;

        $this->reply = $parsed->envelope
            ? "Recorded {$what}, placed in {$parsed->envelope->name}."
            : "Recorded {$what}. It waits to be placed in an envelope.";
        $this->replyUrl = route('transactions.show', $entry);
        $this->line = '';

        $this->dispatch('ledger-changed');
    }

    public function with(): array
    {
        return ['shortcuts' => Navigation::shortcuts()];
    }
}; ?>

<section aria-label="Command bar">
    <form
        wire:submit="run"
        x-data="{ empty: $wire.line === '' }"
        x-init="$wire.$watch('line', value => empty = value === '')"
        class="flex items-center gap-2.5 rounded-md border border-signal bg-surface px-3.5 py-3 focus-within:ring-3 focus-within:ring-signal-wash"
    >
        <span class="font-mono text-heading font-medium text-signal" aria-hidden="true">›</span>

        <div class="relative min-w-0 flex-1">
            <input
                id="command-bar"
                data-command-bar
                wire:model="line"
                x-on:input="empty = $event.target.value === ''"
                x-on:keydown.escape="$event.target.blur()"
                type="text"
                autocomplete="off"
                spellcheck="false"
                enterkeyhint="go"
                aria-label="Type an entry or a command"
                aria-describedby="command-bar-hint"
                class="w-full bg-transparent text-heading text-ink outline-none focus-visible:outline-none"
            />
            <span
                id="command-bar-hint"
                x-show="empty"
                class="pointer-events-none absolute inset-0 truncate text-heading text-slate-soft"
            ><span class="hidden desk:inline">Type an entry or a command, </span>e.g. <span class="font-mono text-sm text-ink">84.20 Kroger Month Money</span></span>
        </div>

        <kbd class="keycap hidden desk:inline-flex" aria-hidden="true">/</kbd>
    </form>

    @error('line')
        <p class="mt-2 text-sm text-alert" role="alert">{{ $message }}</p>
    @enderror

    @if ($reply)
        <p @class(['mt-2 text-sm', 'text-alert' => $failed, 'text-slate' => ! $failed]) role="status">
            {{ $reply }}
            @if ($replyUrl)
                <a href="{{ $replyUrl }}" class="ml-1 text-ink underline underline-offset-2 hover:text-signal" wire:navigate>Open it</a>
            @endif
        </p>
    @endif

    <ul class="mx-0.5 mt-2.5 hidden flex-wrap gap-4 text-xs text-slate desk:flex" aria-label="Keys">
        @foreach ($shortcuts as $shortcut)
            <li>
                @if ($shortcut['route'] === null)
                    <button type="button" data-shortcut="{{ $shortcut['key'] }}" x-on:click="document.getElementById('command-bar').focus()" class="flex items-center gap-1.5 hover:text-ink">
                        <kbd class="keycap">{{ strtoupper($shortcut['key']) }}</kbd>{{ $shortcut['label'] }}
                    </button>
                @elseif (Route::has($shortcut['route']))
                    <a href="{{ route($shortcut['route']) }}" data-shortcut="{{ $shortcut['key'] }}" class="flex items-center gap-1.5 hover:text-ink" wire:navigate>
                        <kbd class="keycap">{{ strtoupper($shortcut['key']) }}</kbd>{{ $shortcut['label'] }}
                    </a>
                @else
                    <span class="flex items-center gap-1.5">
                        <kbd class="keycap">{{ strtoupper($shortcut['key']) }}</kbd>{{ $shortcut['label'] }}
                    </span>
                @endif
            </li>
        @endforeach
    </ul>
</section>
