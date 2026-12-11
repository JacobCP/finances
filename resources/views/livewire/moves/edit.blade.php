<?php

use App\Enums\Currency;
use App\Enums\EntryKind;
use App\Models\Entry;
use App\Models\Envelope;
use App\Support\Balances;
use App\Support\Ledger;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/*
 * An envelope move, new or existing: Cash leaves one envelope for another in
 * one currency. One entry, two sides; no account changes, so the balance
 * check stays as it was. A new move keeps the page open for the next one,
 * since moves tend to come several at a time; the latest are listed below.
 *
 * `?from=`, `?to=`, `?currency=` and `?amount=` fill the form in, so a link
 * from an envelope (or M on an overspent one) opens it ready to go.
 */
new class extends Component {
    public ?Entry $entry = null;

    // Untyped, since a link may carry anything; mount() cleans them.
    #[Url(as: 'from', history: false)]
    public $from_envelope_id = null;

    #[Url(as: 'to', history: false)]
    public $to_envelope_id = null;

    #[Url(as: 'currency', history: false)]
    public $currency = 'CAD';

    #[Url(as: 'amount', history: false)]
    public $amount = '';

    public string $date = '';

    public string $description = '';

    public string $notes = '';

    public ?string $saved = null;

    public function mount(?Entry $entry = null): void
    {
        $this->date = now(config('finances.timezone'))->toDateString();

        if ($entry?->exists) {
            abort_unless($entry->kind === EntryKind::Move, 404);
            $move = Ledger::readMove($entry);
            $this->entry = $entry;
            $this->from_envelope_id = $move['from']->id;
            $this->to_envelope_id = $move['to']->id;
            $this->currency = $move['currency']->value;
            $this->amount = Money::input($move['amount']);
            $this->date = $entry->date->toDateString();
            $this->description = (string) $entry->payee;
            $this->notes = (string) $entry->notes;

            return;
        }

        $this->from_envelope_id = is_numeric($this->from_envelope_id) ? (int) $this->from_envelope_id : null;
        $this->to_envelope_id = is_numeric($this->to_envelope_id) ? (int) $this->to_envelope_id : null;
        $this->currency = Currency::tryFrom(is_string($this->currency) ? $this->currency : '')?->value ?? 'CAD';
        // A filled-in amount is shown positive: the direction is from → to.
        $amount = Money::parse(is_scalar($this->amount) ? (string) $this->amount : null);
        $this->amount = $amount ? Money::input(abs($amount)) : '';
    }

    #[On('ledger-changed')]
    public function refresh(): void {}

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'from_envelope_id' => ['required', 'exists:envelopes,id', 'different:to_envelope_id'],
            'to_envelope_id' => ['required', 'exists:envelopes,id'],
            'currency' => ['required', Rule::enum(Currency::class)],
            'amount' => ['required', function ($attribute, $value, $fail) {
                $cents = Money::parse($value);
                if ($cents === null || $cents <= 0) {
                    $fail('Type the amount to move, above zero, such as 250 or 1,200.00.');
                }
            }],
            'date' => ['required', 'date'],
            'description' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'from_envelope_id.required' => 'Pick the envelope the money leaves.',
            'from_envelope_id.exists' => 'That envelope is gone. Pick another.',
            'from_envelope_id.different' => 'Pick two different envelopes.',
            'to_envelope_id.required' => 'Pick the envelope the money goes to.',
            'to_envelope_id.exists' => 'That envelope is gone. Pick another.',
            'currency.required' => 'Pick CAD or USD.',
            'currency.enum' => 'Pick CAD or USD.',
            'amount.required' => 'Type the amount to move, such as 250.',
            'date.required' => 'Give the date of the move.',
            'date.date' => 'Give the date as a date, such as 2026-12-01.',
            'description.max' => 'Keep the description to 255 characters.',
            'notes.max' => 'Keep the notes to 5,000 characters.',
        ];
    }

    public function swap(): void
    {
        [$this->from_envelope_id, $this->to_envelope_id] = [$this->to_envelope_id, $this->from_envelope_id];
    }

    public function save(): void
    {
        $this->validate();

        $from = Envelope::findOrFail($this->from_envelope_id);
        $to = Envelope::findOrFail($this->to_envelope_id);
        $currency = Currency::from($this->currency);
        $amount = Money::parse($this->amount);
        $date = Carbon::parse($this->date);
        $description = trim($this->description) ?: null;
        $notes = trim($this->notes) ?: null;

        if ($this->entry) {
            try {
                $this->entry = Ledger::updateMove($this->entry, $from, $to, $currency, $amount, $date, $description, $notes);
            } catch (InvalidArgumentException $error) {
                $this->addError('amount', $error->getMessage());

                return;
            }
            $this->saved = 'Saved.';
        } else {
            Ledger::recordMove($from, $to, $currency, $amount, $date, $description, $notes);
            $this->saved = 'Moved '.Money::format($amount).' '.$currency->value.' from '.$from->name.' to '.$to->name.'.';
            // Ready for the next one: same envelopes and date, a fresh amount.
            $this->reset('amount', 'description', 'notes');
        }

        $this->dispatch('ledger-changed');
    }

    public function delete(): void
    {
        if (! $this->entry) {
            return;
        }

        Ledger::deleteBetweenEnvelopes($this->entry);
        $this->dispatch('ledger-changed');
        $this->redirectRoute('moves.create', navigate: true);
    }

    public function rendering($view): void
    {
        $view->title(($this->entry ? 'Envelope move' : 'Move between envelopes').' · Finances');
    }

    public function with(): array
    {
        $currency = Currency::tryFrom($this->currency) ?? Currency::CAD;
        $holds = fn ($id) => is_int($id) && Envelope::query()->whereKey($id)->exists() ? Balances::envelope($id, $currency) : null;

        return [
            'envelopes' => Envelope::query()->orderBy('name')->get(),
            'fromHolds' => $holds($this->from_envelope_id),
            'toHolds' => $holds($this->to_envelope_id),
            'recent' => $this->entry ? collect() : Entry::query()
                ->where('kind', EntryKind::Move)
                ->with('postings.envelope')
                ->orderByDesc('date')->orderByDesc('id')
                ->limit(20)
                ->get(),
        ];
    }
}; ?>

<div class="grid gap-8">
    <header>
        <p class="text-xs text-slate"><a href="{{ route('envelopes') }}" class="hover:text-ink" wire:navigate>Envelopes</a>{{ $entry ? ' · Envelope move' : '' }}</p>
        <h1 class="mt-1">{{ $entry ? ($entry->payee ?? 'Envelope move') : 'Move between envelopes' }}</h1>
        @if ($entry?->maaser_for_id)
            <p class="mt-1 text-sm text-slate">Ma'aser set aside for <a href="{{ route('maaser.show', $entry->maaser_for_id) }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>{{ $entry->maaserFor?->payee ?? 'an income' }}</a>. It counts as taken; deleting it leaves that much still to take.</p>
        @elseif ($entry?->covers_id)
            <p class="mt-1 text-sm text-slate">Covers part of <a href="{{ $entry->covered?->url() }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>{{ $entry->covered?->payee ?? 'a payment' }}</a> out of ma'aser.</p>
        @endif
    </header>

    @if ($envelopes->count() < 2)
        <p class="rounded-md border border-rule bg-surface px-3.5 py-2.5 text-slate">A move needs two envelopes. <a href="{{ route('envelopes') }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>Add an envelope</a> first.</p>
    @else
        <form wire:submit="save" class="grid gap-8">
            <section aria-label="Move" class="grid gap-4 rounded-md border border-rule bg-surface p-4">
                <div class="grid gap-4 sm:grid-cols-[1fr_auto_1fr] sm:items-start">
                    <div>
                        <flux:select wire:model.live="from_envelope_id" label="From">
                            <option value="">Envelope…</option>
                            @foreach ($envelopes as $envelope)
                                <option value="{{ $envelope->id }}">{{ $envelope->name }}</option>
                            @endforeach
                        </flux:select>
                        @if ($fromHolds !== null)
                            <p class="mt-1.5 text-xs text-slate">Holds <x-money :cents="$fromHolds" :currency="$currency" /></p>
                        @endif
                    </div>
                    <button type="button" wire:click="swap" class="justify-self-start rounded-sm px-2 py-1 text-sm text-slate hover:bg-surface-2 hover:text-ink sm:mt-7" aria-label="Swap from and to">⇄</button>
                    <div>
                        <flux:select wire:model.live="to_envelope_id" label="To">
                            <option value="">Envelope…</option>
                            @foreach ($envelopes as $envelope)
                                <option value="{{ $envelope->id }}">{{ $envelope->name }}</option>
                            @endforeach
                        </flux:select>
                        @if ($toHolds !== null)
                            <p class="mt-1.5 text-xs text-slate">Holds <x-money :cents="$toHolds" :currency="$currency" /></p>
                        @endif
                    </div>
                </div>
                <div class="grid gap-4 sm:grid-cols-3">
                    <div class="grid grid-cols-[auto_1fr] items-end gap-2">
                        <flux:select wire:model.live="currency" label="Currency">
                            @foreach (\App\Enums\Currency::cases() as $case)
                                <option value="{{ $case->value }}">{{ $case->value }}</option>
                            @endforeach
                        </flux:select>
                        <flux:input wire:model="amount" label="Amount" placeholder="250.00" inputmode="decimal" autocomplete="off" class:input="font-mono" autofocus />
                    </div>
                    <flux:input wire:model="date" type="date" label="Date" />
                    <flux:input wire:model="description" label="Description" placeholder="What it is for" autocomplete="off" />
                </div>
                <flux:textarea wire:model="notes" rows="2" label="Notes" placeholder="Anything worth remembering about this one" />
            </section>

            <div class="flex flex-wrap items-center gap-3">
                <flux:button variant="primary" type="submit">{{ $entry ? 'Save' : 'Move' }}</flux:button>
                @if ($saved)
                    <span class="text-sm text-ok" role="status">✓ {{ $saved }}</span>
                @endif
                @if ($entry)
                    <flux:button variant="ghost" class="ml-auto" wire:click="delete" wire:confirm="Delete this move? Both envelopes go back to as they were.">Delete move</flux:button>
                @endif
            </div>
        </form>
    @endif

    @if ($recent->isNotEmpty())
        <section aria-labelledby="recent-heading">
            <h2 id="recent-heading" class="mb-2.5">Latest moves <span class="ml-1 text-sm font-normal text-slate-soft">{{ $recent->count() }}</span></h2>
            <div class="overflow-hidden rounded-md border border-rule bg-surface">
                <table class="w-full">
                    <thead>
                        <tr class="border-b border-rule text-xs text-slate">
                            <th scope="col" class="px-3.5 py-2 text-left font-medium">Date</th>
                            <th scope="col" class="px-3.5 py-2 text-left font-medium">Move</th>
                            <th scope="col" class="px-3.5 py-2 text-right font-medium">Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($recent as $move)
                            @php($out = $move->postings->firstWhere('amount', '<', 0))
                            @php($in = $move->postings->firstWhere('amount', '>', 0))
                            <tr class="border-b border-rule last:border-b-0 hover:bg-surface-2" wire:key="move-{{ $move->id }}">
                                <td class="figure whitespace-nowrap px-3.5 py-2 text-slate">{{ $move->date->format('M j') }}</td>
                                <td class="px-3.5 py-2">
                                    <a href="{{ route('moves.show', $move) }}" class="hover:underline" wire:navigate>{{ $out?->envelope->name }} → {{ $in?->envelope->name }}</a>
                                    @if ($move->payee)
                                        <span class="block text-xs text-slate">{{ $move->payee }}</span>
                                    @endif
                                </td>
                                <td class="px-3.5 py-2 text-right"><x-money :cents="$in?->amount" :currency="$in?->currency" :tone="false" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
</div>
