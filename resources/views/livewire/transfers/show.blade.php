<?php

use App\Enums\EntryKind;
use App\Models\Category;
use App\Models\Entry;
use App\Models\Envelope;
use App\Support\Ledger;
use App\Support\Money;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/*
 * A transfer between two of Jacob's own accounts: the two bank transactions
 * it pairs, the envelope move made with it if any, and the fee when the two
 * amounts differ, which is placed like any transaction.
 */
new class extends Component {
    public Entry $entry;

    public ?int $from_envelope_id = null;

    public ?int $to_envelope_id = null;

    public ?int $fee_envelope_id = null;

    public ?int $fee_category_id = null;

    public ?string $saved = null;

    public function mount(Entry $entry): void
    {
        abort_unless($entry->kind === EntryKind::Transfer, 404);
        $this->entry = $entry;

        $move = $entry->envelopePostings()->where('description', Ledger::MOVE)->get();
        $this->from_envelope_id = $move->firstWhere('amount', '<', 0)?->envelope_id;
        $this->to_envelope_id = $move->firstWhere('amount', '>', 0)?->envelope_id;
    }

    #[On('ledger-changed')]
    public function refresh(): void {}

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'from_envelope_id' => ['nullable', 'exists:envelopes,id', 'different:to_envelope_id'],
            'to_envelope_id' => ['nullable', 'exists:envelopes,id'],
            'fee_envelope_id' => ['nullable', 'exists:envelopes,id'],
            'fee_category_id' => ['nullable', 'exists:categories,id'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'from_envelope_id.exists' => 'That envelope is gone. Pick another.',
            'to_envelope_id.exists' => 'That envelope is gone. Pick another.',
            'from_envelope_id.different' => 'Pick two different envelopes, or None for no move.',
            'fee_envelope_id.exists' => 'That envelope is gone. Pick another.',
            'fee_category_id.exists' => 'That category is gone. Pick another.',
        ];
    }

    public function saveMove(): void
    {
        $this->validateOnly('from_envelope_id');
        $this->validateOnly('to_envelope_id');
        if (($this->from_envelope_id === null) !== ($this->to_envelope_id === null)) {
            $this->addError('from_envelope_id', 'Pick both envelopes for a move, or None for both.');

            return;
        }

        Ledger::updateTransferMove($this->entry, $this->from_envelope_id, $this->to_envelope_id);
        $this->saved = $this->from_envelope_id ? 'Move saved.' : 'No move with this transfer.';
        $this->dispatch('ledger-changed');
    }

    public function placeFee(): void
    {
        $this->validateOnly('fee_envelope_id');
        if (! $this->fee_envelope_id) {
            $this->addError('fee_envelope_id', 'Pick the envelope the difference comes from.');

            return;
        }

        Ledger::place($this->entry, $this->fee_envelope_id, $this->fee_category_id);
        $this->saved = 'Difference placed.';
        $this->dispatch('ledger-changed');
    }

    public function unmatch(): void
    {
        Ledger::unmatch($this->entry);
        $this->dispatch('ledger-changed');
        $this->redirectRoute('review', navigate: true);
    }

    public function rendering($view): void
    {
        $view->title(($this->entry->payee ?? 'Transfer').' · Finances');
    }

    public function with(): array
    {
        $entry = $this->entry->fresh();
        $sides = $entry->originals()->with('postings.account')->get()
            ->sortBy(fn (Entry $e) => $e->postings->whereNotNull('account_id')->first()?->amount)->values();
        $currency = $sides->first()?->postings->whereNotNull('account_id')->first()?->currency;

        return [
            'sides' => $sides,
            'currency' => $currency,
            'fee' => $entry->toPlace(),
            'amount' => (int) $sides->map(fn (Entry $e) => abs((int) $e->postings->whereNotNull('account_id')->sum('amount')))->min(),
            'feePlaced' => $entry->envelopePostings()->where(fn ($q) => $q->whereNull('description')->orWhere('description', '!=', Ledger::MOVE))->with('envelope')->get(),
            'envelopes' => Envelope::query()->orderBy('name')->get(),
            'categories' => Category::query()->where('kind', 'expense')->whereNull('parent_id')->with('children')->orderBy('name')->get(),
        ];
    }
}; ?>

<div class="grid gap-8">
    <header>
        <p class="text-xs text-slate"><a href="{{ route('transactions') }}" class="hover:text-ink" wire:navigate>Transactions</a> · Transfer</p>
        <div class="mt-1 flex flex-wrap items-baseline justify-between gap-3">
            <h1>{{ $entry->payee ?? 'Transfer' }}</h1>
            <p><x-money :cents="$amount" :currency="$currency" :tone="false" class="text-heading!" /></p>
        </div>
    </header>

    <section aria-labelledby="sides-heading">
        <h2 id="sides-heading" class="mb-2.5">From the bank</h2>
        <div class="overflow-hidden rounded-md border border-rule bg-surface">
            <table class="w-full">
                <thead>
                    <tr class="border-b border-rule text-xs text-slate">
                        <th scope="col" class="px-3.5 py-2 text-left font-medium">Date</th>
                        <th scope="col" class="px-3.5 py-2 text-left font-medium">Account</th>
                        <th scope="col" class="hidden px-3.5 py-2 text-left font-medium desk:table-cell">Payee</th>
                        <th scope="col" class="px-3.5 py-2 text-right font-medium">Amount {{ $currency?->value }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($sides as $side)
                        @php($posting = $side->postings->whereNotNull('account_id')->first())
                        <tr class="border-b border-rule last:border-b-0" wire:key="side-{{ $side->id }}">
                            <td class="figure whitespace-nowrap px-3.5 py-2 text-slate">{{ $side->date->format('M j') }}</td>
                            <td class="px-3.5 py-2"><a href="{{ route('transactions.show', $side) }}" class="hover:underline" wire:navigate>{{ $posting?->account?->name }}</a></td>
                            <td class="hidden px-3.5 py-2 text-slate desk:table-cell">{{ $side->payee ?? 'No payee' }}</td>
                            <td class="px-3.5 py-2 text-right"><x-money :cents="$posting?->amount" :tone="false" /></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="mt-1.5 text-xs text-slate">Money moving between your own accounts leaves every envelope as it was, unless a move goes with it.</p>
    </section>

    <section aria-labelledby="move-heading" class="rounded-md border border-rule bg-surface p-4">
        <h2 id="move-heading" class="mb-1">Envelope move</h2>
        <p class="mb-4 text-sm text-slate">Optional. {{ Money::format($amount) }} leaves one envelope for another with this transfer.</p>
        <form wire:submit="saveMove" class="grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
            <flux:select wire:model="from_envelope_id" label="From">
                <option value="">None</option>
                @foreach ($envelopes as $envelope)
                    <option value="{{ $envelope->id }}">{{ $envelope->name }}</option>
                @endforeach
            </flux:select>
            <flux:select wire:model="to_envelope_id" label="To">
                <option value="">None</option>
                @foreach ($envelopes as $envelope)
                    <option value="{{ $envelope->id }}">{{ $envelope->name }}</option>
                @endforeach
            </flux:select>
            <flux:button type="submit">Save move</flux:button>
        </form>
    </section>

    @if ($fee !== 0 || $feePlaced->isNotEmpty())
        <section aria-labelledby="fee-heading" class="rounded-md border bg-surface p-4 {{ $fee !== 0 ? 'border-flag' : 'border-rule' }}">
            <h2 id="fee-heading" class="mb-1">Difference</h2>
            @if ($fee !== 0)
                <p class="mb-4 text-sm text-flag">The two sides differ by {{ Money::format(abs($fee)) }}{{ $currency ? ' '.$currency->value : '' }}, usually a fee. Place it like a transaction.</p>
                <form wire:submit="placeFee" class="grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
                    <flux:select wire:model="fee_envelope_id" label="Envelope">
                        <option value="">Envelope…</option>
                        @foreach ($envelopes as $envelope)
                            <option value="{{ $envelope->id }}">{{ $envelope->name }}</option>
                        @endforeach
                    </flux:select>
                    <flux:select wire:model="fee_category_id" label="Category">
                        <option value="">None</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category->id }}">{{ $category->name }}</option>
                            @foreach ($category->children as $child)
                                <option value="{{ $child->id }}">{{ $category->name }}: {{ $child->name }}</option>
                            @endforeach
                        @endforeach
                    </flux:select>
                    <flux:button type="submit" variant="primary">Place</flux:button>
                </form>
            @else
                <p class="text-sm text-slate"><span class="text-ok">✓</span> The difference is placed in {{ $feePlaced->pluck('envelope.name')->unique()->join(', ') }}.</p>
            @endif
        </section>
    @endif

    <div class="flex flex-wrap items-center gap-3">
        @if ($saved)
            <span class="text-sm text-ok" role="status">✓ {{ $saved }}</span>
        @endif
        @foreach (['from_envelope_id', 'to_envelope_id', 'fee_envelope_id', 'fee_category_id'] as $field)
            @error($field)
                <p class="text-sm text-alert" role="alert">{{ $message }}</p>
            @enderror
        @endforeach
        <flux:button variant="ghost" class="ml-auto" wire:click="unmatch" wire:confirm="Unmatch this transfer? Each side waits in Review on its own.">Unmatch</flux:button>
    </div>
</div>
