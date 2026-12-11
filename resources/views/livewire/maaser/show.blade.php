<?php

use App\Models\Entry;
use App\Models\Envelope;
use App\Support\Ledger;
use App\Support\Maaser;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/*
 * One income's ma'aser: how it is figured (its own rate, a deduction with a
 * reason, or a custom amount in place of the figure), what was set aside
 * for it, and setting aside more, any amount, from any envelope.
 */
new class extends Component {
    public Entry $entry;

    public string $rate = '';

    public string $deduction = '';

    public string $deduction_reason = '';

    public string $custom = '';

    public $from = null;

    public $into = null;

    public string $amount = '';

    public string $date = '';

    public ?string $saved = null;

    public function mount(Entry $entry): void
    {
        abort_unless(Maaser::isIncome($entry), 404);

        $this->entry = $entry;
        $this->rate = $entry->maaser_rate === null ? '' : rtrim(Maaser::formatRate($entry->maaser_rate), '%');
        $this->deduction = $entry->maaser_deduction ? Money::input($entry->maaser_deduction) : '';
        $this->deduction_reason = (string) $entry->maaser_deduction_reason;
        $this->custom = $entry->maaser_amount === null ? '' : Money::input($entry->maaser_amount);
        $this->from = Maaser::sourceOf($entry);
        $this->into = Maaser::lastEnvelope();
        $this->date = $entry->date->toDateString();
    }

    #[On('ledger-changed')]
    public function refresh(): void {}

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $amount = function ($attribute, $value, $fail) {
            if (trim((string) $value) !== '' && (Money::parse($value) ?? -1) < 0) {
                $fail('Type an amount of zero or more, such as 200.00.');
            }
        };

        return [
            'rate' => ['nullable', 'string', function ($attribute, $value, $fail) {
                if (trim((string) $value) !== '' && Maaser::parseRate($value) === null) {
                    $fail('Give a rate from 0 to 100, such as 10 or 20, or leave it blank for the category rate.');
                }
            }],
            'deduction' => ['nullable', 'string', $amount],
            'deduction_reason' => ['nullable', 'string', 'max:255', 'required_with:deduction'],
            'custom' => ['nullable', 'string', $amount],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'deduction_reason.required_with' => 'Say why it is taken off, so you know later.',
            'deduction_reason.max' => 'Keep the reason to 255 characters.',
        ];
    }

    public function saveTerms(): void
    {
        $this->validate();

        $deduction = trim($this->deduction) === '' ? 0 : Money::parse($this->deduction);
        $this->entry->update([
            'maaser_rate' => trim($this->rate) === '' ? null : Maaser::parseRate($this->rate),
            'maaser_deduction' => $deduction,
            'maaser_deduction_reason' => $deduction ? (trim($this->deduction_reason) ?: null) : null,
            'maaser_amount' => trim($this->custom) === '' ? null : Money::parse($this->custom),
        ]);

        $this->saved = 'Saved.';
        $this->dispatch('ledger-changed');
    }

    public function setAside(): void
    {
        $this->resetErrorBag();
        $cents = trim($this->amount) === ''
            ? Maaser::figure($this->entry)['due'] - Maaser::taken($this->entry)
            : Money::parse($this->amount);
        if ($cents === null || $cents <= 0) {
            $this->addError('amount', 'Type the amount to set aside, above zero, such as 120.00.');

            return;
        }
        $from = Envelope::find($this->from);
        $into = Envelope::query()->whereKey($this->into)->where('is_maaser', true)->first();
        if (! $from) {
            $this->addError('from', 'Pick the envelope it comes out of.');

            return;
        }
        if (! $into) {
            $this->addError('into', "Pick the ma'aser envelope it goes into.");

            return;
        }
        if ($from->is($into)) {
            $this->addError('from', 'Pick an envelope other than the one it goes into.');

            return;
        }
        if (! $this->date || strtotime($this->date) === false) {
            $this->addError('date', 'Give the date, such as 2026-12-11.');

            return;
        }

        Ledger::setAsideMaaser($this->entry, $from, $into, $cents, Carbon::parse($this->date));
        $this->amount = '';
        $this->saved = 'Set aside '.Money::format($cents).' into '.$into->name.'.';
        $this->dispatch('ledger-changed');
    }

    public function rendering($view): void
    {
        $view->title("Ma'aser for ".($this->entry->payee ?? 'income').' · Finances');
    }

    public function with(): array
    {
        $figure = Maaser::figure($this->entry);
        $taken = Maaser::taken($this->entry);
        $postings = \App\Models\Posting::query()->income()->where('entry_id', $this->entry->id)->with('category.parent', 'envelope')->get();

        return [
            'figure' => $figure,
            'categoryRate' => rtrim(Maaser::formatRate(Maaser::rateOf($postings->first()?->category)), '%'),
            'taken' => $taken,
            'left' => $figure['due'] - $taken,
            'currency' => Ledger::currencyOf($this->entry),
            'parts' => $postings,
            'setAsides' => $this->entry->setAsides()->with('postings.envelope')->orderBy('date')->orderBy('id')->get(),
            'envelopes' => Envelope::query()->orderBy('name')->get(),
            'maaserEnvelopes' => Envelope::query()->where('is_maaser', true)->orderBy('name')->get(),
        ];
    }
}; ?>

<div class="grid gap-8">
    <header>
        <p class="text-xs text-slate"><a href="{{ route('maaser') }}" class="hover:text-ink" wire:navigate>Ma'aser</a></p>
        <h1 class="mt-1">{{ $entry->payee ?? 'Income' }}</h1>
        <p class="mt-1 text-sm text-slate">
            <span class="figure">{{ $entry->date->format('M j, Y') }}</span> ·
            <a href="{{ $entry->url() }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>Open the transaction</a>
        </p>
    </header>

    <section aria-label="Figures" class="grid grid-cols-2 gap-3 sm:grid-cols-4">
        @foreach ([['Income', $figure['income']], ['Due', $figure['due']], ['Taken', $taken]] as [$label, $cents])
            <div class="rounded-md border border-rule bg-surface px-3.5 py-2.5">
                <p class="text-xs text-slate">{{ $label }}</p>
                <p class="mt-1"><x-money :cents="$cents" :currency="$currency" :tone="false" /></p>
            </div>
        @endforeach
        <div @class(['rounded-md border bg-surface px-3.5 py-2.5', 'border-flag' => $left > 0, 'border-rule' => $left <= 0])>
            <p class="text-xs text-slate">Still to take</p>
            <p class="mt-1">
                @if ($left > 0)
                    <x-money :cents="$left" :currency="$currency" :tone="false" class="text-flag" />
                @elseif ($left < 0)
                    <x-money :cents="-$left" :currency="$currency" :tone="false" /> <span class="text-xs text-slate">over</span>
                @else
                    <span class="text-ok">✓ All taken</span>
                @endif
            </p>
        </div>
    </section>

    <section aria-labelledby="terms-heading" class="grid gap-4 rounded-md border border-rule bg-surface p-4">
        <div>
            <h2 id="terms-heading">How it is figured</h2>
            <p class="mt-1 text-sm text-slate">
                @if ($figure['custom'])
                    A custom amount replaces the figure of <x-money :cents="$figure['figured']" :tone="false" />.
                @elseif ($figure['rate'] !== null)
                    {{ \App\Support\Maaser::formatRate($figure['rate']) }} of <x-money :cents="$figure['income'] - $figure['deduction']" :tone="false" />
                    @if ($figure['deduction'])
                        (the income less <x-money :cents="$figure['deduction']" :tone="false" />)
                    @endif
                    rounded to the cent.
                @else
                    Each part at its own category's rate
                    @if ($figure['deduction'])
                        (less <x-money :cents="$figure['deduction']" :tone="false" />, spread across them)
                    @endif
                    rounded to the cent.
                @endif
            </p>
        </div>

        @if ($parts->count() > 1 || $parts->first()?->category)
            <ul class="text-sm text-slate">
                @foreach ($parts as $part)
                    <li class="flex flex-wrap gap-x-3"><span class="flex-1">{{ $part->category?->fullName() }} · {{ $part->envelope?->name }}</span><x-money :cents="$part->amount" :tone="false" /> <span class="figure w-14 text-right">{{ \App\Support\Maaser::formatRate($entry->maaser_rate ?? \App\Support\Maaser::rateOf($part->category)) }}</span></li>
                @endforeach
            </ul>
        @endif

        <form wire:submit="saveTerms" class="grid gap-4">
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <flux:input wire:model="rate" label="Rate for this income, %" :placeholder="$categoryRate" inputmode="decimal" autocomplete="off" class:input="font-mono" />
                    <p class="mt-1.5 text-xs text-slate">Blank uses the category's rate.</p>
                </div>
                <div>
                    <flux:input wire:model="custom" label="Custom amount" placeholder="None" inputmode="decimal" autocomplete="off" class:input="font-mono" />
                    <p class="mt-1.5 text-xs text-slate">Replaces the figure altogether. Blank figures it.</p>
                </div>
                <flux:input wire:model="deduction" label="Take off before figuring" placeholder="0.00" inputmode="decimal" autocomplete="off" class:input="font-mono" />
                <flux:input wire:model="deduction_reason" label="Why" placeholder="Includes HST" autocomplete="off" />
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <flux:button type="submit">Save</flux:button>
            </div>
        </form>
    </section>

    <section aria-labelledby="set-aside-heading" class="grid gap-4">
        <h2 id="set-aside-heading">Set aside <span class="ml-1 text-sm font-normal text-slate-soft">{{ $setAsides->count() }}</span></h2>

        @if ($setAsides->isNotEmpty())
            <div class="overflow-hidden rounded-md border border-rule bg-surface">
                <table class="w-full">
                    <tbody>
                        @foreach ($setAsides as $move)
                            @php($out = $move->postings->firstWhere('amount', '<', 0))
                            @php($in = $move->postings->firstWhere('amount', '>', 0))
                            <tr class="border-b border-rule last:border-b-0 hover:bg-surface-2" wire:key="set-aside-{{ $move->id }}">
                                <td class="figure whitespace-nowrap px-3.5 py-2 text-slate">{{ $move->date->format('M j') }}</td>
                                <td class="px-3.5 py-2"><a href="{{ route('moves.show', $move) }}" class="hover:underline" wire:navigate>{{ $out?->envelope->name }} → {{ $in?->envelope->name }}</a></td>
                                <td class="px-3.5 py-2 text-right"><x-money :cents="$in?->amount" :currency="$in?->currency" :tone="false" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($maaserEnvelopes->isEmpty())
            <p class="rounded-md border border-rule bg-surface px-3.5 py-2.5 text-sm text-slate">Mark the envelope that holds ma'aser on <a href="{{ route('maaser') }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>the Ma'aser page</a> first.</p>
        @else
            <form wire:submit="setAside" class="grid gap-4 rounded-md border border-rule bg-surface p-4 sm:grid-cols-2">
                <flux:select wire:model="from" label="From">
                    <option value="">Envelope…</option>
                    @foreach ($envelopes as $envelope)
                        <option value="{{ $envelope->id }}">{{ $envelope->name }}</option>
                    @endforeach
                </flux:select>
                <flux:select wire:model="into" label="Into">
                    @foreach ($maaserEnvelopes as $envelope)
                        <option value="{{ $envelope->id }}">{{ $envelope->name }}</option>
                    @endforeach
                </flux:select>
                <flux:input wire:model="amount" label="Amount {{ $currency->value }}" :placeholder="\App\Support\Money::input(max(0, $left))" inputmode="decimal" autocomplete="off" class:input="font-mono" />
                <flux:input wire:model="date" type="date" label="Date" />
                <div class="sm:col-span-2"><flux:button variant="primary" type="submit">Set aside</flux:button></div>
            </form>
        @endif

        @if ($saved)
            <p class="text-sm text-ok" role="status">✓ {{ $saved }}</p>
        @endif
    </section>
</div>
