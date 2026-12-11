<?php

use App\Support\Navigation;
use Livewire\Volt\Component;

/*
 * The command bar: the one loud thing on every screen (.specs/design.md,
 * Components). An entry is typed as a line, `84.20 Kroger Month Money`, and
 * runs on Enter. `/` focuses it from anywhere; resources/js/app.js holds the
 * keys. Reading the line is the accounts part's job: until then it answers
 * that there is nothing to run, and keeps what was typed.
 */
new class extends Component {
    public string $line = '';

    public ?string $reply = null;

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
        $this->validate();

        $this->reply = 'Nothing runs from here yet. Entries start working once accounts and envelopes are in.';
    }

    public function with(): array
    {
        return ['shortcuts' => Navigation::shortcuts()];
    }
}; ?>

<section aria-label="Command bar">
    <form
        wire:submit="run"
        x-data="{ empty: {{ $line === '' ? 'true' : 'false' }} }"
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
        <p class="mt-2 text-sm text-slate" role="status">{{ $reply }}</p>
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
