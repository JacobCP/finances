<?php

use App\Enums\Currency;
use App\Enums\Standing;
use App\Models\Envelope;
use App\Support\Balances;
use App\Support\Ledger;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/*
 * Envelopes: the balance check per currency, then every envelope's Cash in
 * CAD and USD with the total. Negative is allowed and shown in red. Assets
 * (investments' value) and Loans (lent or owed) show on wide screens once
 * any envelope has them; on a phone they are on each envelope's page.
 */
new #[Title('Envelopes · Finances')] class extends Component {
    public bool $adding = false;

    public string $name = '';

    public string $standing = 'confirmed';

    public string $opening_cad = '';

    public string $opening_usd = '';

    public string $opening_date = '';

    public function mount(): void
    {
        $this->opening_date = now(config('finances.timezone'))->toDateString();
        $this->adding = ! Envelope::query()->exists();
    }

    #[On('ledger-changed')]
    public function refresh(): void {}

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $amount = function ($attribute, $value, $fail) {
            if ($value !== '' && $value !== null && Money::parse($value) === null) {
                $fail('Type the opening balance as an amount, such as 1,250.00 or -80.');
            }
        };

        return [
            'name' => ['required', 'string', 'max:100', new \App\Rules\UniqueName('envelopes', 'There is already an envelope by that name. Pick another.')],
            'standing' => ['required', Rule::enum(Standing::class)],
            'opening_cad' => ['nullable', 'string', $amount],
            'opening_usd' => ['nullable', 'string', $amount],
            'opening_date' => ['required', 'date'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Name the envelope, such as Month Money.',
            'name.unique' => 'There is already an envelope by that name. Pick another.',
            'name.max' => 'Keep the name to 100 characters.',
            'standing.enum' => 'Pick Confirmed or Provisional.',
            'opening_date.required' => 'Give the date it held those balances.',
            'opening_date.date' => 'Give the date as a date, such as 2026-12-01.',
        ];
    }

    public function add(): void
    {
        $this->name = \App\Support\Name::clean($this->name);
        $this->validate();

        DB::transaction(function () {
            $envelope = Envelope::create(['name' => trim($this->name), 'standing' => $this->standing]);
            $date = Carbon::parse($this->opening_date);

            Ledger::setOpening($envelope, Currency::CAD, Money::parse($this->opening_cad) ?? 0, $date);
            Ledger::setOpening($envelope, Currency::USD, Money::parse($this->opening_usd) ?? 0, $date);
        });

        $this->reset('name', 'opening_cad', 'opening_usd');
        $this->adding = false;
        $this->dispatch('ledger-changed');
    }

    public function with(): array
    {
        $cash = Balances::envelopeCash();
        $envelopes = Envelope::query()->orderBy('name')->get();

        $totals = [];
        foreach (Currency::cases() as $currency) {
            $totals[$currency->value] = array_sum(array_map(fn ($row) => $row[$currency->value] ?? 0, $cash));
        }

        $holdings = Balances::envelopeHoldings();
        $assetTotals = [];
        foreach ($holdings as $row) {
            foreach ($row['assets'] ?? [] as $code => $amount) {
                $assetTotals[$code] = ($assetTotals[$code] ?? 0) + $amount;
            }
        }

        return [
            'envelopes' => $envelopes,
            'cash' => $cash,
            'holdings' => $holdings,
            'assetTotals' => $assetTotals,
            'hasAssets' => collect($holdings)->contains(fn ($row) => isset($row['assets'])),
            'hasLoans' => collect($holdings)->contains(fn ($row) => isset($row['loans'])),
            'totals' => $totals,
            'check' => Balances::check(),
        ];
    }
}; ?>

<div class="grid gap-8">
    <header class="flex flex-wrap items-baseline justify-between gap-3">
        <h1>Envelopes <span class="ml-1 text-sm font-normal text-slate-soft">{{ $envelopes->count() }}</span></h1>
        @unless ($adding)
            <flux:button variant="primary" size="sm" wire:click="$set('adding', true)">New envelope</flux:button>
        @endunless
    </header>

    <section aria-label="Balance check" class="grid gap-3 sm:grid-cols-2">
        @foreach ($check as $currencyCheck)
            <x-balance-card :check="$currencyCheck" />
        @endforeach
    </section>

    @if ($adding)
        <section aria-labelledby="new-envelope" class="rounded-md border border-rule bg-surface p-4">
            <h2 id="new-envelope" class="mb-4">New envelope</h2>
            <form wire:submit="add" class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="name" label="Name" placeholder="Month Money" autocomplete="off" />
                <flux:select wire:model="standing" label="Starting balance is">
                    @foreach (\App\Enums\Standing::cases() as $case)
                        <option value="{{ $case->value }}">{{ $case->getLabel() }}</option>
                    @endforeach
                </flux:select>
                <flux:input wire:model="opening_cad" label="Opening Cash CAD" placeholder="0.00" inputmode="decimal" autocomplete="off" class:input="font-mono" />
                <flux:input wire:model="opening_usd" label="Opening Cash USD" placeholder="0.00" inputmode="decimal" autocomplete="off" class:input="font-mono" />
                <flux:input wire:model="opening_date" type="date" label="Held on" />
                <div class="flex items-end gap-2">
                    <flux:button variant="primary" type="submit">Add envelope</flux:button>
                    @if ($envelopes->isNotEmpty())
                        <flux:button variant="ghost" wire:click="$set('adding', false)">Cancel</flux:button>
                    @endif
                </div>
            </form>
        </section>
    @endif

    @if ($envelopes->isNotEmpty())
        <section aria-labelledby="all-envelopes">
            <h2 id="all-envelopes" class="sr-only">All envelopes</h2>
            <div class="overflow-hidden rounded-md border border-rule bg-surface">
                <table class="w-full">
                    <thead>
                        <tr class="border-b border-rule text-xs text-slate">
                            <th scope="col" class="px-3.5 py-2 text-left font-medium">Envelope</th>
                            <th scope="col" class="px-3.5 py-2 text-right font-medium">Cash CAD</th>
                            <th scope="col" class="px-3.5 py-2 text-right font-medium">Cash USD</th>
                            @if ($hasAssets)
                                <th scope="col" class="hidden px-3.5 py-2 text-right font-medium desk:table-cell">Assets</th>
                            @endif
                            @if ($hasLoans)
                                <th scope="col" class="hidden px-3.5 py-2 text-right font-medium desk:table-cell">Loans</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($envelopes as $envelope)
                            <tr class="border-b border-rule last:border-b-0 hover:bg-surface-2">
                                <td class="px-3.5 py-2">
                                    <a href="{{ route('envelopes.show', $envelope) }}" class="hover:underline" wire:navigate>{{ $envelope->name }}</a>
                                    @if ($envelope->standing === \App\Enums\Standing::Provisional)
                                        <span class="ml-1.5 text-xs text-flag">Provisional</span>
                                    @endif
                                </td>
                                <td class="px-3.5 py-2 text-right"><x-money :cents="$cash[$envelope->id]['CAD'] ?? null" /></td>
                                <td class="px-3.5 py-2 text-right"><x-money :cents="$cash[$envelope->id]['USD'] ?? null" /></td>
                                @if ($hasAssets)
                                    <td class="hidden px-3.5 py-2 text-right desk:table-cell">
                                        @forelse ($holdings[$envelope->id]['assets'] ?? [] as $code => $amount)
                                            <span class="block"><x-money :cents="$amount" :currency="$code" /></span>
                                        @empty
                                            <x-money :cents="null" />
                                        @endforelse
                                    </td>
                                @endif
                                @if ($hasLoans)
                                    <td class="hidden px-3.5 py-2 text-right desk:table-cell">
                                        @forelse ($holdings[$envelope->id]['loans'] ?? [] as $code => $amount)
                                            <span class="block"><span class="mr-1 text-xs text-slate">{{ $amount > 0 ? 'lent' : 'owed' }}</span><x-money :cents="abs($amount)" :currency="$code" :tone="false" /></span>
                                        @empty
                                            <x-money :cents="null" />
                                        @endforelse
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr class="border-t border-rule-strong bg-surface-2 font-medium">
                            <td class="px-3.5 py-2">In envelopes</td>
                            <td class="px-3.5 py-2 text-right"><x-money :cents="$totals['CAD']" /></td>
                            <td class="px-3.5 py-2 text-right"><x-money :cents="$totals['USD']" /></td>
                            @if ($hasAssets)
                                <td class="hidden px-3.5 py-2 text-right desk:table-cell">
                                    @foreach ($assetTotals as $code => $amount)
                                        <span class="block"><x-money :cents="$amount" :currency="$code" /></span>
                                    @endforeach
                                </td>
                            @endif
                            @if ($hasLoans)
                                <td class="hidden px-3.5 py-2 text-right desk:table-cell"><x-money :cents="null" /></td>
                            @endif
                        </tr>
                    </tfoot>
                </table>
            </div>
            @if ($hasAssets || $hasLoans)
                <p class="mt-2 text-xs text-slate desk:hidden">Assets and loans are on each envelope's page.</p>
            @endif
        </section>
    @endif
</div>
