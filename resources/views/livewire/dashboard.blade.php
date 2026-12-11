<?php

use App\Support\Balances;
use App\Support\Overview;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/*
 * Overview, the main screen (.specs/design.md and its mockup): whether each
 * currency is balanced, what needs Jacob, and what each envelope holds, in
 * that order. The command bar above it is the shell's.
 */
new #[Title('Overview · Finances')] class extends Component {
    #[On('ledger-changed')]
    public function refresh(): void {}

    public function with(): array
    {
        return [
            'check' => Balances::check(),
            'needs' => Overview::needsYou(),
            'table' => Overview::envelopes(),
        ];
    }
}; ?>

<div class="grid gap-8">
    <section aria-label="Balance check" class="grid gap-3 sm:grid-cols-2">
        @foreach ($check as $currencyCheck)
            <x-balance-card :check="$currencyCheck" />
        @endforeach
    </section>

    <section aria-labelledby="needs-you">
        <h2 id="needs-you" class="mb-2.5">Needs you @if ($needs) <span class="ml-1 text-sm font-medium text-slate-soft">{{ count($needs) }}</span> @endif</h2>
        @if ($needs === [])
            <p class="rounded-md border border-rule bg-surface px-3.5 py-2.5 text-slate">Nothing needs you.</p>
        @else
            {{-- A key belongs to one row only: the first that carries it. --}}
            @php($bound = [])
            <ul class="rounded-md border border-rule bg-surface">
                @foreach ($needs as $row)
                    @php($key = $row['key'] && ! in_array($row['key'], $bound, true) ? $row['key'] : null)
                    @php($bound[] = $key)
                    <li class="border-t border-rule first:border-t-0" data-need="{{ $row['id'] }}">
                        <a
                            href="{{ $row['url'] }}"
                            class="grid grid-cols-[minmax(0,1fr)_auto_12px] items-center gap-3 px-3.5 py-2.5 hover:bg-surface-2 desk:grid-cols-[minmax(0,1fr)_150px_28px]"
                            @if ($key) data-row-shortcut="{{ $key }}" @endif
                            wire:navigate
                        >
                            <span class="min-w-0">
                                <span class="block">{{ $row['title'] }}</span>
                                <span class="block text-xs text-slate">{{ $row['reason'] }}</span>
                            </span>
                            <span class="text-right">
                                @if ($row['when'])
                                    <span class="figure">{{ $row['when'] }}</span>
                                @endif
                                @foreach ($row['amounts'] as [$cents, $code, $tone])
                                    <span @class(['figure block whitespace-nowrap', 'text-flag' => $tone === 'flag', 'text-alert' => $tone === 'alert'])>{{ \App\Support\Money::format($cents) }}<span class="currency">{{ $code }}</span></span>
                                @endforeach
                            </span>
                            <span class="hidden justify-self-end desk:block">
                                @if ($key)
                                    <kbd class="keycap">{{ strtoupper($key) }}</kbd>
                                @endif
                            </span>
                            <span class="text-slate-soft desk:hidden" aria-hidden="true">›</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    @if ($table['envelopes']->isNotEmpty())
        <section aria-labelledby="envelopes-heading">
            <h2 id="envelopes-heading" class="mb-2.5"><a href="{{ route('envelopes') }}" class="hover:underline" wire:navigate>Envelopes</a> <span class="ml-1 text-sm font-medium text-slate-soft">{{ $table['envelopes']->count() }}</span></h2>
            <x-envelope-table :table="$table" />
        </section>
    @endif
</div>
