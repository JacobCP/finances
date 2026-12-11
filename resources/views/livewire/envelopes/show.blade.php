<?php

use App\Enums\Bucket;
use App\Enums\Currency;
use App\Enums\EntryKind;
use App\Enums\Standing;
use App\Models\Envelope;
use App\Models\Posting;
use App\Support\Balances;
use App\Support\Ledger;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/*
 * One envelope: its Cash in each currency, its Assets and Loans when it has
 * any (with what its investments promise and what that leaves available),
 * its details and opening balances, and its history: every change to
 * Cash, Assets and Loans with the running balance, filterable by currency,
 * bucket, category, tag and date (App\Support\EnvelopeHistory). The
 * filters live in the address.
 */
new class extends Component {
    public Envelope $envelope;

    public string $name = '';

    public string $standing = '';

    public string $opening_cad = '';

    public string $opening_usd = '';

    public string $opening_cad_date = '';

    public string $opening_usd_date = '';

    public ?string $saved = null;

    #[Url]
    public $currency = '';

    #[Url]
    public $bucket = '';

    #[Url]
    public $category = '';

    #[Url]
    public $tag = '';

    #[Url]
    public $from = '';

    #[Url]
    public $to = '';

    public function clearFilters(): void
    {
        $this->reset('currency', 'bucket', 'category', 'tag', 'from', 'to');
    }

    public function mount(Envelope $envelope): void
    {
        $this->envelope = $envelope;
        $this->name = $envelope->name;
        $this->standing = $envelope->standing->value;

        $cad = Ledger::opening($envelope, Currency::CAD);
        $usd = Ledger::opening($envelope, Currency::USD);
        $this->opening_cad = $cad ? Money::input($cad->postings->first()->amount) : '';
        $this->opening_usd = $usd ? Money::input($usd->postings->first()->amount) : '';
        // Each currency's opening keeps its own date.
        $today = now(config('finances.timezone'))->toDateString();
        $this->opening_cad_date = $cad?->date->toDateString() ?? $usd?->date->toDateString() ?? $today;
        $this->opening_usd_date = $usd?->date->toDateString() ?? $cad?->date->toDateString() ?? $today;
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
            'name' => ['required', 'string', 'max:100', new \App\Rules\UniqueName('envelopes', 'There is already an envelope by that name. Pick another.', $this->envelope->id)],
            'standing' => ['required', Rule::enum(Standing::class)],
            'opening_cad' => ['nullable', 'string', $amount],
            'opening_usd' => ['nullable', 'string', $amount],
            'opening_cad_date' => ['required', 'date'],
            'opening_usd_date' => ['required', 'date'],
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
            'opening_cad_date.required' => 'Give the date it held that balance.',
            'opening_cad_date.date' => 'Give the date as a date, such as 2026-12-01.',
            'opening_usd_date.required' => 'Give the date it held that balance.',
            'opening_usd_date.date' => 'Give the date as a date, such as 2026-12-01.',
        ];
    }

    public function save(): void
    {
        $this->name = \App\Support\Name::clean($this->name);
        $this->validate();

        DB::transaction(function () {
            $this->envelope->update(['name' => trim($this->name), 'standing' => $this->standing]);
            Ledger::setOpening($this->envelope, Currency::CAD, Money::parse($this->opening_cad) ?? 0, Carbon::parse($this->opening_cad_date));
            Ledger::setOpening($this->envelope, Currency::USD, Money::parse($this->opening_usd) ?? 0, Carbon::parse($this->opening_usd_date));
        });

        $this->saved = 'Saved.';
        $this->dispatch('ledger-changed');
    }

    public function delete(): void
    {
        $used = $this->envelope->postings()
            ->whereHas('entry', fn ($entry) => $entry->where('kind', '!=', EntryKind::Opening))
            ->exists();

        if ($used) {
            $this->addError('delete', 'Money has moved through this envelope. Move its entries elsewhere first; an envelope with history stays.');

            return;
        }

        // Deleting would take its rules with it unseen, and leave
        // investments and loans with no envelope: say so instead.
        $rules = \App\Models\Rule::query()->where('envelope_id', $this->envelope->id)->count();
        if ($rules > 0) {
            $this->addError('delete', ($rules === 1 ? 'A rule places' : "{$rules} rules place").' new transactions into this envelope. Point '.($rules === 1 ? 'it' : 'them').' at another envelope or remove '.($rules === 1 ? 'it' : 'them').' on Rules first.');

            return;
        }
        if (\App\Models\Investment::query()->where('envelope_id', $this->envelope->id)->exists() || \App\Models\Loan::query()->where('envelope_id', $this->envelope->id)->exists()) {
            $this->addError('delete', 'Investments or loans belong to this envelope. Move them to another envelope on their own pages first.');

            return;
        }

        DB::transaction(function () {
            foreach (Currency::cases() as $currency) {
                Ledger::setOpening($this->envelope, $currency, 0, now());
            }
            \App\Models\Account::query()->where('usual_envelope_id', $this->envelope->id)->update(['usual_envelope_id' => null]);
            $this->envelope->delete();
        });

        $this->redirectRoute('envelopes', navigate: true);
    }

    public function rendering($view): void
    {
        $view->title($this->envelope->name.' · Finances');
    }

    private function validDate(string $value): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) !== false ? $value : null;
    }

    public function with(): array
    {
        $holdings = Balances::envelopeHoldings()[$this->envelope->id] ?? [];

        return [
            'assets' => $holdings['assets'] ?? [],
            'loans' => $holdings['loans'] ?? [],
            'promised' => \App\Support\Investments::promised()[$this->envelope->id] ?? [],
            'investments' => \App\Models\Investment::query()->where('envelope_id', $this->envelope->id)->orderBy('name')->get(),
            'loanList' => \App\Models\Loan::query()->where('envelope_id', $this->envelope->id)->orderBy('name')->get(),
            'cash' => collect(Currency::cases())->mapWithKeys(fn (Currency $c) => [$c->value => Balances::envelope($this->envelope->id, $c)]),
            'history' => \App\Support\EnvelopeHistory::rows($this->envelope->id, [
                'currency' => is_string($this->currency) && in_array($this->currency, ['CAD', 'USD'], true) ? $this->currency : null,
                'bucket' => is_string($this->bucket) && in_array($this->bucket, ['cash', 'assets', 'loans'], true) ? $this->bucket : null,
                'category' => is_numeric($this->category) ? (int) $this->category : null,
                'tag' => is_numeric($this->tag) ? (int) $this->tag : null,
                'from' => is_string($this->from) ? $this->validDate($this->from) : null,
                'to' => is_string($this->to) ? $this->validDate($this->to) : null,
            ]),
            'filtered' => $this->currency !== '' || $this->bucket !== '' || $this->category !== '' || $this->tag !== '' || $this->from !== '' || $this->to !== '',
            'categories' => \App\Models\Category::query()->with('parent')->get()->sortBy(fn ($c) => $c->fullName())->values(),
            'tags' => \App\Models\Tag::query()->orderBy('name')->get(),
        ];
    }
}; ?>

<div class="grid gap-8">
    <header>
        <p class="text-xs text-slate"><a href="{{ route('envelopes') }}" class="hover:text-ink" wire:navigate>Envelopes</a></p>
        <div class="mt-1 flex flex-wrap items-baseline justify-between gap-3">
            <h1>{{ $envelope->name }}</h1>
            <div class="flex items-center gap-4 text-sm">
                <a href="{{ route('moves.create', ['from' => $envelope->id]) }}" class="text-slate underline-offset-2 hover:text-ink hover:underline" wire:navigate>Move money</a>
                <a href="{{ route('exchanges.create', ['envelope' => $envelope->id]) }}" class="text-slate underline-offset-2 hover:text-ink hover:underline" wire:navigate>Exchange currency</a>
            </div>
        </div>
    </header>

    <section aria-label="Cash" class="grid grid-cols-2 gap-3">
        @foreach ($cash as $code => $amount)
            <div class="rounded-md border border-rule bg-surface px-4 py-3">
                <p class="text-xs font-medium text-slate">Cash {{ $code }}</p>
                <p class="mt-1"><x-money :cents="$amount" class="text-heading!" /></p>
                @if (($promised[$code] ?? 0) > 0)
                    <p class="mt-1 text-xs text-slate">Promised <x-money :cents="$promised[$code]" :tone="false" /> · available <x-money :cents="$amount - $promised[$code]" class="text-ink" /></p>
                @endif
            </div>
        @endforeach
    </section>

    @if ($assets !== [] || $loans !== [] || $investments->isNotEmpty() || $loanList->isNotEmpty())
        <section aria-label="Assets and loans" class="grid gap-3 sm:grid-cols-2">
            <div class="rounded-md border border-rule bg-surface px-4 py-3">
                <p class="text-xs font-medium text-slate">Assets</p>
                @forelse ($assets as $code => $amount)
                    <p class="mt-1"><x-money :cents="$amount" :currency="$code" class="text-heading!" /></p>
                @empty
                    <p class="mt-1"><x-money :cents="null" class="text-heading!" /></p>
                @endforelse
                @foreach ($investments as $investment)
                    <p class="mt-1 text-xs text-slate"><a href="{{ route('investments.show', $investment) }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>{{ $investment->name }}</a></p>
                @endforeach
            </div>
            <div class="rounded-md border border-rule bg-surface px-4 py-3">
                <p class="text-xs font-medium text-slate">Loans</p>
                @forelse ($loans as $code => $amount)
                    <p class="mt-1"><span class="mr-1 text-xs text-slate">{{ $amount > 0 ? 'lent' : 'owed' }}</span><x-money :cents="abs($amount)" :currency="$code" :tone="false" class="text-heading!" /></p>
                @empty
                    <p class="mt-1"><x-money :cents="null" class="text-heading!" /></p>
                @endforelse
                @foreach ($loanList as $loan)
                    <p class="mt-1 text-xs text-slate"><a href="{{ route('loans.show', $loan) }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>{{ $loan->name }}</a></p>
                @endforeach
            </div>
        </section>
    @endif

    <section aria-labelledby="history-heading" class="grid gap-3">
        <h2 id="history-heading">History <span class="ml-1 text-sm font-medium text-slate-soft">{{ $history['matched'] }}</span></h2>

        <div class="flex flex-wrap items-end gap-3">
            <flux:select wire:model.live="currency" label="Currency" size="sm">
                <option value="">Both</option>
                <option value="CAD">CAD</option>
                <option value="USD">USD</option>
            </flux:select>
            <flux:select wire:model.live="bucket" label="Holding" size="sm">
                <option value="">Cash, Assets and Loans</option>
                <option value="cash">Cash</option>
                <option value="assets">Assets</option>
                <option value="loans">Loans</option>
            </flux:select>
            <flux:select wire:model.live="category" label="Category" size="sm">
                <option value="">Any</option>
                @foreach ($categories as $item)
                    <option value="{{ $item->id }}">{{ $item->fullName() }}</option>
                @endforeach
            </flux:select>
            @if ($tags->isNotEmpty())
                <flux:select wire:model.live="tag" label="Tag" size="sm">
                    <option value="">Any</option>
                    @foreach ($tags as $item)
                        <option value="{{ $item->id }}">{{ $item->name }}</option>
                    @endforeach
                </flux:select>
            @endif
            <flux:input wire:model.change="from" type="date" label="From" size="sm" />
            <flux:input wire:model.change="to" type="date" label="To" size="sm" />
            @if ($filtered)
                <flux:button variant="ghost" size="sm" wire:click="clearFilters">Show everything</flux:button>
            @endif
        </div>

        @if ($history['rows']->isEmpty())
            <p class="rounded-md border border-rule bg-surface px-3.5 py-2.5 text-slate">
                @if ($filtered)
                    Nothing matches these filters. Widen them, or show everything.
                @else
                    Nothing has moved through this envelope yet. Type an entry ending in its name, such as 84.20 Kroger {{ $envelope->name }}.
                @endif
            </p>
        @else
            <div class="overflow-hidden rounded-md border border-rule bg-surface">
                <table class="w-full">
                    <thead>
                        <tr class="border-b border-rule text-xs text-slate">
                            <th scope="col" class="px-3.5 py-2 text-left font-medium">Date</th>
                            <th scope="col" class="px-3.5 py-2 text-left font-medium">What</th>
                            <th scope="col" class="hidden px-3.5 py-2 text-left font-medium desk:table-cell">Category</th>
                            <th scope="col" class="px-3.5 py-2 text-right font-medium">Change</th>
                            <th scope="col" class="px-3.5 py-2 text-right font-medium">Balance</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($history['rows'] as ['posting' => $posting, 'balance' => $balance])
                            @php($entry = $posting->entry)
                            <tr class="border-b border-rule last:border-b-0 hover:bg-surface-2">
                                <td class="figure whitespace-nowrap px-3.5 py-2 align-top text-slate">{{ $entry->date->format('M j, Y') }}</td>
                                <td class="px-3.5 py-2 align-top">
                                    <a href="{{ $entry->url() }}" class="hover:underline" wire:navigate>{{ match ($entry->kind) {
                                        \App\Enums\EntryKind::Opening => 'Opening balance',
                                        \App\Enums\EntryKind::Move => $entry->payee ?? 'Envelope move',
                                        \App\Enums\EntryKind::Exchange => 'Exchange '.$entry->payee,
                                        \App\Enums\EntryKind::Revaluation => ($entry->investment?->name ?? 'Investment').': '.($entry->payee ?? 'new value'),
                                        default => $entry->payee ?? 'No payee',
                                    } }}</a>
                                    @if ($posting->bucket !== \App\Enums\Bucket::Cash)
                                        <span class="ml-1 text-xs text-slate">{{ $posting->bucket->getLabel() }}</span>
                                    @endif
                                    @if ($entry->kind === \App\Enums\EntryKind::Move)
                                        @php($other = $entry->postings->first(fn ($p) => $p->id !== $posting->id))
                                        <span class="block text-xs text-slate">{{ $posting->amount < 0 ? 'Moved to' : 'Moved from' }} {{ $other?->envelope?->name }}</span>
                                    @elseif ($posting->description)
                                        <span class="block text-xs text-slate">{{ $posting->description }}</span>
                                    @elseif ($posting->bucket === \App\Enums\Bucket::Loans && $entry->loan)
                                        <span class="block text-xs text-slate">{{ $entry->loan->name }}</span>
                                    @endif
                                    @if ($posting->tags->isNotEmpty())
                                        <span class="block text-xs text-slate">{{ $posting->tags->pluck('name')->implode(', ') }}</span>
                                    @endif
                                </td>
                                <td class="hidden px-3.5 py-2 align-top text-slate desk:table-cell">{{ $posting->category?->fullName() ?? '–' }}</td>
                                <td class="px-3.5 py-2 text-right align-top"><x-money :cents="$posting->amount" :currency="$posting->currency" :tone="false" /></td>
                                <td class="px-3.5 py-2 text-right align-top">
                                    @if ($posting->bucket === \App\Enums\Bucket::Loans)
                                        <span class="mr-1 text-xs text-slate">{{ $balance > 0 ? 'lent' : ($balance < 0 ? 'owed' : '') }}</span><x-money :cents="abs($balance)" :currency="$posting->currency" :tone="false" />
                                    @else
                                        <x-money :cents="$balance" :currency="$posting->currency" />
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($history['matched'] > $history['rows']->count())
                <p class="text-xs text-slate">Showing the latest {{ $history['rows']->count() }} of {{ $history['matched'] }}. Narrow the dates to see earlier ones.</p>
            @endif
        @endif
    </section>

    <section aria-labelledby="details-heading" class="rounded-md border border-rule bg-surface p-4">
        <h2 id="details-heading" class="mb-4">Details</h2>
        <form wire:submit="save" class="grid gap-4 sm:grid-cols-2">
            <flux:input wire:model="name" label="Name" autocomplete="off" />
            <flux:select wire:model="standing" label="Starting balance is">
                @foreach (\App\Enums\Standing::cases() as $case)
                    <option value="{{ $case->value }}">{{ $case->getLabel() }}</option>
                @endforeach
            </flux:select>
            <flux:input wire:model="opening_cad" label="Opening Cash CAD" placeholder="0.00" inputmode="decimal" autocomplete="off" class:input="font-mono" />
            <flux:input wire:model="opening_cad_date" type="date" label="CAD held on" />
            <flux:input wire:model="opening_usd" label="Opening Cash USD" placeholder="0.00" inputmode="decimal" autocomplete="off" class:input="font-mono" />
            <flux:input wire:model="opening_usd_date" type="date" label="USD held on" />

            <div class="flex flex-wrap items-center gap-3 sm:col-span-2">
                <flux:button variant="primary" type="submit">Save</flux:button>
                @if ($saved)
                    <span class="text-sm text-ok" role="status">✓ {{ $saved }}</span>
                @endif
                <flux:button variant="ghost" class="ml-auto" wire:click="delete" wire:confirm="Delete {{ $envelope->name }}?">Delete envelope</flux:button>
            </div>
            @error('delete')
                <p class="text-sm text-alert sm:col-span-2" role="alert">{{ $message }}</p>
            @enderror
        </form>
    </section>
</div>
