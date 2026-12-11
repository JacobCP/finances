<?php

use App\Enums\Currency;
use App\Enums\Standing;
use App\Models\Envelope;
use App\Models\Investment;
use App\Models\InvestmentGroup;
use App\Rules\UniqueName;
use App\Support\Investments;
use App\Support\Ledger;
use App\Support\Money;
use App\Support\Name;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/*
 * Investments: each one's value, profit and annualized return, held first
 * and sold below, filtered by a group (?group=) with totals per currency.
 * New investments and new groups are added here; each investment's own
 * page holds its money, valuations, commitments and ma'aser.
 */
new #[Title('Investments · Finances')] class extends Component {
    #[Url(as: 'group', history: true)]
    public $group = '';

    public bool $adding = false;

    public string $name = '';

    public $envelope_id = null;

    public string $currency = 'CAD';

    /** @var list<int|string> */
    public array $group_ids = [];

    public string $opening = '';

    public string $opening_date = '';

    public string $standing = 'confirmed';

    public string $group_name = '';

    public function mount(): void
    {
        $this->opening_date = now(config('finances.timezone'))->toDateString();
        $this->group = is_numeric($this->group) ? (string) (int) $this->group : '';
        if ($this->group !== '') {
            $this->group_ids = [(int) $this->group];
        }
    }

    #[On('ledger-changed')]
    public function refresh(): void {}

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100', new UniqueName('investments', 'There is already an investment by that name. Pick another.')],
            'envelope_id' => ['required', 'exists:envelopes,id'],
            'currency' => ['required', Rule::enum(Currency::class)],
            'group_ids' => ['array'],
            'group_ids.*' => ['integer', 'exists:investment_groups,id'],
            'opening' => ['nullable', 'string', function ($attribute, $value, $fail) {
                $cents = Money::parse($value);
                if ($value !== '' && ($cents === null || $cents < 0)) {
                    $fail('Type the value it stood at, such as 412,000.00, or leave it blank.');
                }
            }],
            'opening_date' => ['required', 'date'],
            'standing' => ['required', Rule::enum(Standing::class)],
            'group_name' => ['required', 'string', 'max:100', new UniqueName('investment_groups', 'There is already a group by that name.')],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Name the investment, such as Pine Street or the TD brokerage account.',
            'name.max' => 'Keep the name to 100 characters.',
            'envelope_id.required' => 'Pick the envelope it belongs to.',
            'envelope_id.exists' => 'That envelope is gone. Pick another.',
            'currency.required' => 'Pick CAD or USD.',
            'currency.enum' => 'Pick CAD or USD.',
            'group_ids.*' => 'That group is gone. Reload the page.',
            'opening_date.required' => 'Give the date it stood at that value.',
            'opening_date.date' => 'Give the date as a date, such as 2026-12-01.',
            'standing.enum' => 'Pick Confirmed or Provisional.',
            'group_name.required' => 'Name the group, such as Properties.',
            'group_name.max' => 'Keep the name to 100 characters.',
        ];
    }

    public function add(): void
    {
        $this->name = Name::clean($this->name);
        $this->validate(array_diff_key($this->rules(), ['group_name' => true]));

        $investment = DB::transaction(function () {
            $investment = Investment::create([
                'name' => $this->name,
                'envelope_id' => (int) $this->envelope_id,
                'currency' => $this->currency,
                'standing' => $this->standing,
            ]);
            $investment->groups()->sync(array_map('intval', $this->group_ids));
            Ledger::setHoldingOpening($investment, Money::parse($this->opening) ?? 0, Carbon::parse($this->opening_date));

            return $investment;
        });

        $this->dispatch('ledger-changed');
        $this->redirectRoute('investments.show', $investment, navigate: true);
    }

    public function addGroup(): void
    {
        $this->group_name = Name::clean($this->group_name);
        $this->validateOnly('group_name', array_intersect_key($this->rules(), array_flip(['group_name'])));

        $group = InvestmentGroup::create(['name' => $this->group_name]);
        $this->reset('group_name');
        $this->group = (string) $group->id;
    }

    public function deleteGroup(int $id): void
    {
        InvestmentGroup::query()->whereKey($id)->delete();
        if ((string) $id === $this->group) {
            $this->group = '';
        }
    }

    public function with(): array
    {
        $groups = InvestmentGroup::query()->withCount('investments')->orderBy('name')->get();
        $selected = $groups->firstWhere('id', (int) $this->group);

        $investments = Investment::query()
            ->when($selected, fn ($q) => $q->whereHas('groups', fn ($g) => $g->whereKey($selected->id)))
            ->with(['envelope', 'groups'])
            ->orderBy('name')
            ->get();

        $rows = $investments->map(fn (Investment $investment) => ['investment' => $investment, 'returns' => Investments::returns($investment)]);
        [$sold, $held] = $rows->partition(fn (array $row) => $row['returns']['sold']);

        $totals = [];
        foreach (Currency::cases() as $currency) {
            $mine = $rows->filter(fn (array $row) => $row['investment']->currency === $currency);
            if ($mine->isNotEmpty()) {
                $totals[$currency->value] = [
                    'value' => (int) $mine->sum(fn (array $row) => $row['returns']['value']),
                    'profit' => (int) $mine->sum(fn (array $row) => $row['returns']['profit']),
                ];
            }
        }

        return [
            'groups' => $groups,
            'selected' => $selected,
            'held' => $held->values(),
            'sold' => $sold->values(),
            'totals' => $totals,
            'envelopes' => Envelope::query()->orderBy('name')->get(),
            'count' => $investments->count(),
        ];
    }
}; ?>

<div class="grid grid-cols-1 gap-8">
    <header class="flex flex-wrap items-baseline justify-between gap-3">
        <h1>Investments <span class="ml-1 text-sm font-normal text-slate-soft">{{ $count }}</span></h1>
        @unless ($adding)
            <flux:button variant="primary" size="sm" wire:click="$set('adding', true)">New investment</flux:button>
        @endunless
    </header>

    <nav aria-label="Groups" class="flex flex-wrap items-center gap-2 text-sm">
        <button type="button" wire:click="$set('group', '')" @class(['rounded-sm px-2.5 py-1', 'bg-surface-2 font-medium text-ink' => ! $selected, 'text-slate hover:text-ink' => $selected]) @if (! $selected) aria-current="true" @endif>All</button>
        @foreach ($groups as $g)
            <button type="button" wire:key="group-{{ $g->id }}" wire:click="$set('group', '{{ $g->id }}')" @class(['rounded-sm px-2.5 py-1', 'bg-surface-2 font-medium text-ink' => $selected?->id === $g->id, 'text-slate hover:text-ink' => $selected?->id !== $g->id]) @if ($selected?->id === $g->id) aria-current="true" @endif>{{ $g->name }} <span class="figure text-xs text-slate-soft">{{ $g->investments_count }}</span></button>
        @endforeach
        <form wire:submit="addGroup" class="flex items-center gap-2">
            <label for="group-name" class="sr-only">New group</label>
            <input id="group-name" wire:model="group_name" placeholder="New group" autocomplete="off" class="w-32 rounded-sm border border-rule bg-surface px-2 py-1 text-sm placeholder:text-slate-soft focus:border-signal focus:outline-none">
            <flux:button size="sm" variant="ghost" type="submit">Add</flux:button>
        </form>
        @if ($selected)
            <button type="button" wire:click="deleteGroup({{ $selected->id }})" wire:confirm="Delete the group {{ $selected->name }}? Its investments stay." class="ml-auto text-xs text-slate underline underline-offset-2 hover:text-ink">Delete group</button>
        @endif
    </nav>
    @error('group_name')
        <p class="-mt-6 text-sm text-alert" role="alert">{{ $message }}</p>
    @enderror

    @if ($adding || $count === 0 && ! $selected)
        <section aria-labelledby="new-investment" class="rounded-md border border-rule bg-surface p-4">
            <h2 id="new-investment" class="mb-1">New investment</h2>
            <p class="mb-4 text-sm text-slate">One stock, one property or a whole account: whatever suits it. It counts as its envelope's Assets.</p>
            @if ($envelopes->isEmpty())
                <p class="text-slate">An investment belongs to an envelope. <a href="{{ route('envelopes') }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>Add an envelope</a> first.</p>
            @else
                <form wire:submit="add" class="grid gap-4 sm:grid-cols-2">
                    <flux:input wire:model="name" label="Name" placeholder="Pine Street" autocomplete="off" />
                    <flux:select wire:model="envelope_id" label="Envelope">
                        <option value="">Envelope…</option>
                        @foreach ($envelopes as $envelope)
                            <option value="{{ $envelope->id }}">{{ $envelope->name }}</option>
                        @endforeach
                    </flux:select>
                    <flux:select wire:model="currency" label="Currency">
                        @foreach (\App\Enums\Currency::cases() as $case)
                            <option value="{{ $case->value }}">{{ $case->getLabel() }}</option>
                        @endforeach
                    </flux:select>
                    <flux:select wire:model="standing" label="Starting value is">
                        @foreach (\App\Enums\Standing::cases() as $case)
                            <option value="{{ $case->value }}">{{ $case->getLabel() }}</option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model="opening" label="Value it starts at" description="If you held it before today. Leave blank to start from the money you put in." placeholder="0.00" inputmode="decimal" autocomplete="off" class:input="font-mono" />
                    <flux:input wire:model="opening_date" type="date" label="Stood at that value on" />
                    @if ($groups->isNotEmpty())
                        <fieldset class="sm:col-span-2">
                            <legend class="mb-2 text-sm font-medium text-ink">Groups</legend>
                            <div class="flex flex-wrap gap-x-4 gap-y-2">
                                @foreach ($groups as $g)
                                    <label class="inline-flex items-center gap-2 text-sm" wire:key="pick-group-{{ $g->id }}">
                                        <input type="checkbox" wire:model="group_ids" value="{{ $g->id }}" class="rounded-sm border-rule-strong">
                                        {{ $g->name }}
                                    </label>
                                @endforeach
                            </div>
                        </fieldset>
                    @endif
                    <div class="flex items-center gap-2 sm:col-span-2">
                        <flux:button variant="primary" type="submit">Add investment</flux:button>
                        @if ($count > 0 || $selected)
                            <flux:button variant="ghost" wire:click="$set('adding', false)">Cancel</flux:button>
                        @endif
                    </div>
                </form>
            @endif
        </section>
    @endif

    @if ($count === 0 && $selected)
        <p class="rounded-md border border-rule bg-surface px-3.5 py-2.5 text-slate">Nothing is in {{ $selected->name }} yet. Add an investment to it from the investment's own page, or with New investment.</p>
    @endif

    @foreach (['held' => $held, 'sold' => $sold] as $which => $rows)
        @if ($rows->isNotEmpty())
            <section aria-labelledby="{{ $which }}-heading">
                <h2 id="{{ $which }}-heading" class="mb-2.5">{{ $which === 'held' ? 'Held' : 'Sold' }} <span class="ml-1 text-sm font-normal text-slate-soft">{{ $rows->count() }}</span></h2>
                <div class="overflow-hidden rounded-md border border-rule bg-surface">
                    <table class="w-full">
                        <thead>
                            <tr class="border-b border-rule text-xs text-slate">
                                <th scope="col" class="px-3.5 py-2 text-left font-medium">Investment</th>
                                <th scope="col" class="px-3.5 py-2 text-right font-medium">{{ $which === 'held' ? 'Value' : 'Put in' }}</th>
                                <th scope="col" class="hidden px-3.5 py-2 text-right font-medium desk:table-cell">Profit</th>
                                <th scope="col" class="whitespace-nowrap px-3.5 py-2 text-right font-medium">A year</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                @php($investment = $row['investment'])
                                @php($r = $row['returns'])
                                <tr class="border-b border-rule last:border-b-0 hover:bg-surface-2" wire:key="investment-{{ $investment->id }}">
                                    <td class="px-3.5 py-2">
                                        <a href="{{ route('investments.show', $investment) }}" class="hover:underline" wire:navigate>{{ $investment->name }}</a>
                                        @if ($investment->standing === \App\Enums\Standing::Provisional)
                                            <span class="ml-1.5 text-xs text-flag">Provisional</span>
                                        @endif
                                        <span class="block text-xs text-slate">{{ $investment->envelope->name }}@foreach ($investment->groups as $g) · {{ $g->name }}@endforeach</span>
                                    </td>
                                    <td class="px-3.5 py-2 text-right"><x-money :cents="$which === 'held' ? $r['value'] : $r['putIn']" :currency="$investment->currency" /></td>
                                    <td class="hidden px-3.5 py-2 text-right desk:table-cell"><x-money :cents="$r['profit']" :currency="$investment->currency" /></td>
                                    <td @class(['figure px-3.5 py-2 text-right', 'text-alert' => str_starts_with(\App\Support\Investments::percent($r['xirr']), '−'), 'text-slate-soft' => $r['xirr'] === null])>{{ \App\Support\Investments::percent($r['xirr']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    @endforeach

    @if ($totals !== [])
        <section aria-labelledby="totals-heading">
            <h2 id="totals-heading" class="mb-2.5">{{ $selected ? $selected->name.' in all' : 'In all' }}</h2>
            <div class="overflow-hidden rounded-md border border-rule bg-surface">
                <table class="w-full">
                    <thead>
                        <tr class="border-b border-rule text-xs text-slate">
                            <th scope="col" class="px-3.5 py-2 text-left font-medium">Currency</th>
                            <th scope="col" class="px-3.5 py-2 text-right font-medium">Value now</th>
                            <th scope="col" class="px-3.5 py-2 text-right font-medium">Profit</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($totals as $code => $total)
                            <tr class="border-b border-rule last:border-b-0 bg-surface-2 font-medium">
                                <td class="px-3.5 py-2">{{ \App\Enums\Currency::from($code)->getLabel() }}</td>
                                <td class="px-3.5 py-2 text-right"><x-money :cents="$total['value']" :currency="$code" /></td>
                                <td class="px-3.5 py-2 text-right"><x-money :cents="$total['profit']" :currency="$code" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
</div>
