<?php

use App\Enums\Currency;
use App\Enums\EntryKind;
use App\Models\Entry;
use App\Models\Envelope;
use App\Support\Balances;
use App\Support\Ledger;
use App\Support\Money;
use App\Support\Rate;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/*
 * A virtual currency exchange, new or existing: an envelope gives up an
 * amount in one currency and takes it at a rate in the other, and another
 * envelope takes the opposite side, so each currency still sums to what the
 * accounts hold. No real money moves. The envelope on the other side is
 * filled in from the last exchange. The rate is always Canadian dollars per
 * US dollar, whichever way the money goes.
 *
 * `?envelope=` fills in the envelope, so a link from its page opens ready.
 */
new class extends Component {
    public ?Entry $entry = null;

    public ?int $envelope_id = null;

    public string $from = 'USD';

    public string $amount = '';

    public string $rate = '';

    public ?int $other_envelope_id = null;

    public string $date = '';

    public string $notes = '';

    public ?string $saved = null;

    public function mount(?Entry $entry = null): void
    {
        $this->date = now(config('finances.timezone'))->toDateString();

        if ($entry?->exists) {
            abort_unless($entry->kind === EntryKind::Exchange, 404);
            $exchange = Ledger::readExchange($entry);
            $this->entry = $entry;
            $this->envelope_id = $exchange['envelope']->id;
            $this->from = $exchange['from']->value;
            $this->amount = Money::input($exchange['amount']);
            $this->rate = Rate::format($exchange['rate']);
            $this->other_envelope_id = $exchange['otherSide']->id;
            $this->date = $entry->date->toDateString();
            $this->notes = (string) $entry->notes;

            return;
        }

        $envelope = request()->query('envelope');
        $this->envelope_id = is_numeric($envelope) ? (int) $envelope : null;
        $this->other_envelope_id = Ledger::lastOtherSide()?->id;
        // The rate of the last exchange entered, the same one the other side
        // comes from: a better start than nothing, and Jacob changes it.
        $last = Entry::query()->where('kind', EntryKind::Exchange)->latest('id')->first();
        $this->rate = $last?->rate ? Rate::format(Rate::parse((string) $last->rate) ?? 0) : '';
        if ($this->rate === '0.00') {
            $this->rate = '';
        }
    }

    #[On('ledger-changed')]
    public function refresh(): void {}

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'envelope_id' => ['required', 'exists:envelopes,id', 'different:other_envelope_id'],
            'other_envelope_id' => ['required', 'exists:envelopes,id'],
            'from' => ['required', Rule::enum(Currency::class)],
            'amount' => ['required', function ($attribute, $value, $fail) {
                $cents = Money::parse($value);
                if ($cents === null || $cents <= 0 || $cents > Rate::MAX_CENTS) {
                    $fail('Type the amount to exchange, above zero, such as 1,000.00.');
                }
            }],
            'rate' => ['required', function ($attribute, $value, $fail) {
                if (Rate::parse($value) === null) {
                    $fail('Type the rate in Canadian dollars per US dollar, such as 1.37, with up to six decimals.');
                }
            }],
            'date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'envelope_id.required' => 'Pick the envelope that exchanges.',
            'envelope_id.exists' => 'That envelope is gone. Pick another.',
            'envelope_id.different' => 'Pick another envelope to take the other side.',
            'other_envelope_id.required' => 'Pick the envelope that takes the other side, such as Long Term Savings.',
            'other_envelope_id.exists' => 'That envelope is gone. Pick another.',
            'from.required' => 'Pick which way the money goes.',
            'from.enum' => 'Pick which way the money goes.',
            'amount.required' => 'Type the amount to exchange, such as 1,000.00.',
            'rate.required' => 'Type the rate in Canadian dollars per US dollar, such as 1.37.',
            'date.required' => 'Give the date of the exchange.',
            'date.date' => 'Give the date as a date, such as 2026-12-01.',
            'notes.max' => 'Keep the notes to 5,000 characters.',
        ];
    }

    public function save(): void
    {
        $this->validate();

        $envelope = Envelope::findOrFail($this->envelope_id);
        $other = Envelope::findOrFail($this->other_envelope_id);
        $from = Currency::from($this->from);
        $amount = Money::parse($this->amount);
        $rate = Rate::parse($this->rate);
        $date = Carbon::parse($this->date);
        $notes = trim($this->notes) ?: null;

        try {
            if ($this->entry) {
                $this->entry = Ledger::updateExchange($this->entry, $envelope, $from, $amount, $rate, $other, $date, $notes);
                $this->saved = 'Saved.';
            } else {
                $entry = Ledger::exchange($envelope, $from, $amount, $rate, $other, $date, $notes);
                $got = Ledger::readExchange($entry);
                $this->saved = $envelope->name.' exchanged '.Money::format($amount).' '.$from->value.' for '.Money::format($got['received']).' '.$got['to']->value.'.';
                $this->reset('amount', 'notes');
            }
        } catch (InvalidArgumentException $error) {
            $this->addError('amount', $error->getMessage());

            return;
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
        $this->redirectRoute('exchanges.create', navigate: true);
    }

    public function rendering($view): void
    {
        $view->title(($this->entry ? 'Currency exchange' : 'Exchange currency').' · Finances');
    }

    public function with(): array
    {
        $from = Currency::tryFrom($this->from) ?? Currency::USD;
        $to = $from === Currency::USD ? Currency::CAD : Currency::USD;
        $amount = Money::parse($this->amount);
        $rate = Rate::parse($this->rate);
        $envelope = $this->envelope_id ? Envelope::find($this->envelope_id) : null;
        $other = $this->other_envelope_id ? Envelope::find($this->other_envelope_id) : null;

        return [
            'envelopes' => Envelope::query()->orderBy('name')->get(),
            'to' => $to,
            'received' => $amount !== null && $amount > 0 && $amount <= Rate::MAX_CENTS && $rate ? Rate::convert($amount, $from, $rate) : null,
            'envelope' => $envelope,
            'other' => $other,
            'holds' => $envelope ? Balances::envelope($envelope->id, $from) : null,
            'recent' => $this->entry ? collect() : Entry::query()
                ->where('kind', EntryKind::Exchange)
                ->with('postings.envelope')
                ->orderByDesc('date')->orderByDesc('id')
                ->limit(20)
                ->get(),
        ];
    }
}; ?>

<div class="grid gap-8">
    <header>
        <p class="text-xs text-slate"><a href="{{ route('envelopes') }}" class="hover:text-ink" wire:navigate>Envelopes</a>{{ $entry ? ' · Currency exchange' : '' }}</p>
        <h1 class="mt-1">{{ $entry ? 'Exchange '.$entry->payee : 'Exchange currency' }}</h1>
        <p class="mt-1 text-sm text-slate">Changes which currency an envelope holds. No real money moves, so every account stays as it is.</p>
    </header>

    @if ($envelopes->count() < 2)
        <p class="rounded-md border border-rule bg-surface px-3.5 py-2.5 text-slate">An exchange needs two envelopes: one that exchanges and one that takes the other side. <a href="{{ route('envelopes') }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>Add an envelope</a> first.</p>
    @else
        <form wire:submit="save" class="grid gap-8">
            <section aria-label="Exchange" class="grid gap-4 rounded-md border border-rule bg-surface p-4">
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <flux:select wire:model.live="envelope_id" label="Envelope">
                            <option value="">Envelope…</option>
                            @foreach ($envelopes as $option)
                                <option value="{{ $option->id }}">{{ $option->name }}</option>
                            @endforeach
                        </flux:select>
                        @if ($holds !== null)
                            <p class="mt-1.5 text-xs text-slate">Holds <x-money :cents="$holds" :currency="$from" /></p>
                        @endif
                    </div>
                    <flux:select wire:model.live="from" label="Direction">
                        <option value="USD">USD to CAD</option>
                        <option value="CAD">CAD to USD</option>
                    </flux:select>
                    <flux:input wire:model.live.debounce.300ms="amount" label="Amount {{ $from }}" placeholder="1,000.00" inputmode="decimal" autocomplete="off" class:input="font-mono" autofocus />
                    <flux:input wire:model.live.debounce.300ms="rate" label="Rate, CAD per USD" placeholder="1.37" inputmode="decimal" autocomplete="off" class:input="font-mono" />
                    <div>
                        <flux:select wire:model.live="other_envelope_id" label="Other side">
                            <option value="">Envelope…</option>
                            @foreach ($envelopes as $option)
                                <option value="{{ $option->id }}">{{ $option->name }}</option>
                            @endforeach
                        </flux:select>
                        <p class="mt-1.5 text-xs text-slate">Takes the opposite of the exchange, so each currency stays balanced.</p>
                    </div>
                    <flux:input wire:model="date" type="date" label="Date" />
                </div>

                <div class="rounded-sm bg-surface-2 px-3.5 py-2.5 text-sm" aria-live="polite">
                    @if ($received !== null && $envelope)
                        <p>{{ $envelope->name }} gives <x-money :cents="(int) \App\Support\Money::parse($amount)" :currency="$from" :tone="false" /> and gets <x-money :cents="$received" :currency="$to" :tone="false" />.</p>
                        @if ($other)
                            <p class="mt-0.5 text-slate">{{ $other->name }} gets <x-money :cents="(int) \App\Support\Money::parse($amount)" :currency="$from" :tone="false" /> and gives <x-money :cents="$received" :currency="$to" :tone="false" />.</p>
                        @endif
                    @else
                        <p class="text-slate">Pick the envelope and type the amount and rate to see what it comes to.</p>
                    @endif
                </div>

                <flux:textarea wire:model="notes" rows="2" label="Notes" placeholder="Anything worth remembering about this one" />
            </section>

            <div class="flex flex-wrap items-center gap-3">
                <flux:button variant="primary" type="submit">{{ $entry ? 'Save' : 'Exchange' }}</flux:button>
                @if ($saved)
                    <span class="text-sm text-ok" role="status">✓ {{ $saved }}</span>
                @endif
                @if ($entry)
                    <flux:button variant="ghost" class="ml-auto" wire:click="delete" wire:confirm="Delete this exchange? Both envelopes go back to as they were.">Delete exchange</flux:button>
                @endif
            </div>
        </form>
    @endif

    @if ($recent->isNotEmpty())
        <section aria-labelledby="recent-heading">
            <h2 id="recent-heading" class="mb-2.5">Latest exchanges <span class="ml-1 text-sm font-normal text-slate-soft">{{ $recent->count() }}</span></h2>
            <div class="overflow-hidden rounded-md border border-rule bg-surface">
                <table class="w-full">
                    <thead>
                        <tr class="border-b border-rule text-xs text-slate">
                            <th scope="col" class="px-3.5 py-2 text-left font-medium">Date</th>
                            <th scope="col" class="px-3.5 py-2 text-left font-medium">Exchange</th>
                            <th scope="col" class="px-3.5 py-2 text-right font-medium">Gave</th>
                            <th scope="col" class="hidden px-3.5 py-2 text-right font-medium sm:table-cell">Got</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($recent as $exchange)
                            @php($parts = \App\Support\Ledger::readExchange($exchange))
                            <tr class="border-b border-rule last:border-b-0 hover:bg-surface-2" wire:key="exchange-{{ $exchange->id }}">
                                <td class="figure whitespace-nowrap px-3.5 py-2 text-slate">{{ $exchange->date->format('M j') }}</td>
                                <td class="px-3.5 py-2">
                                    <a href="{{ route('exchanges.show', $exchange) }}" class="hover:underline" wire:navigate>{{ $parts['envelope']->name }}</a>
                                    <span class="block text-xs text-slate">At {{ \App\Support\Rate::format($parts['rate']) }}, other side {{ $parts['otherSide']->name }}</span>
                                </td>
                                <td class="px-3.5 py-2 text-right"><x-money :cents="$parts['amount']" :currency="$parts['from']" :tone="false" /></td>
                                <td class="hidden px-3.5 py-2 text-right sm:table-cell"><x-money :cents="$parts['received']" :currency="$parts['to']" :tone="false" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
</div>
