<?php

use App\Enums\EntryKind;
use App\Models\Account;
use App\Models\Entity;
use App\Models\Entry;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/*
 * Every entry on a real account, newest first, a combined line once in place
 * of its originals, filterable by entity and
 * account, and by a word in the payee or notes.
 */
new #[Title('Transactions · Finances')] class extends Component {
    use WithPagination;

    #[Url(as: 'entity')]
    public string $entity = '';

    #[Url(as: 'account')]
    public string $account = '';

    #[Url(as: 'q')]
    public string $search = '';

    #[On('ledger-changed')]
    public function refresh(): void {}

    public function updated(): void
    {
        $this->resetPage();
    }

    public function with(): array
    {
        $onAccount = function ($query) {
            $query->whereNotNull('account_id')
                ->when($this->account !== '', fn ($q) => $q->where('account_id', (int) $this->account))
                ->when($this->entity !== '', fn ($q) => $q->whereHas('account', fn ($a) => $a->where('entity_id', (int) $this->entity)));
        };

        // A combined line or a transfer shows once, in place of its originals.
        $entries = Entry::query()
            ->whereNull('combined_id')
            ->where(fn ($query) => $query
                ->whereHas('postings', $onAccount)
                ->orWhere(fn ($line) => $line->whereIn('kind', [EntryKind::Combined, EntryKind::Transfer])->whereHas('originals.postings', $onAccount)))
            ->when(trim($this->search) !== '', function ($query) {
                // lower() on both sides: Postgres compares LIKE by case.
                $like = '%'.mb_strtolower(trim($this->search)).'%';
                $query->where(fn ($q) => $q->whereRaw('lower(payee) like ?', [$like])->orWhereRaw('lower(notes) like ?', [$like]));
            })
            ->with(['postings.account', 'postings.envelope', 'originals.postings.account'])
            ->orderByDesc('date')->orderByDesc('id')
            ->paginate(50);

        return [
            'entries' => $entries,
            'entities' => Entity::query()->orderBy('name')->get(),
            'accounts' => Account::query()->orderBy('name')->get(),
        ];
    }
}; ?>

<div class="grid gap-6">
    <header class="flex flex-wrap items-baseline justify-between gap-3">
        <h1>Transactions <span class="ml-1 text-sm font-normal text-slate-soft">{{ $entries->total() }}</span></h1>
        <div class="flex items-center gap-4">
            <a href="{{ route('categories') }}" class="text-sm text-slate underline-offset-2 hover:text-ink hover:underline" wire:navigate>Categories and tags</a>
            <flux:button variant="primary" size="sm" :href="route('transactions.create')" wire:navigate>New transaction</flux:button>
        </div>
    </header>

    <div class="grid gap-3 sm:grid-cols-3">
        <flux:input wire:model.live.debounce.300ms="search" placeholder="Payee or note" aria-label="Search payee or notes" />
        <flux:select wire:model.live="entity" aria-label="Entity">
            <option value="">Every entity</option>
            @foreach ($entities as $e)
                <option value="{{ $e->id }}">{{ $e->name }}</option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="account" aria-label="Account">
            <option value="">Every account</option>
            @foreach ($accounts as $a)
                <option value="{{ $a->id }}">{{ $a->name }} · {{ $a->currency->value }}</option>
            @endforeach
        </flux:select>
    </div>

    @if ($entries->isEmpty())
        <p class="rounded-md border border-rule bg-surface px-3.5 py-2.5 text-slate">
            @if ($search !== '' || $entity !== '' || $account !== '')
                Nothing matches. Clear a filter to see more.
            @else
                No transactions yet. Type one in the bar above, such as 84.20 Kroger Month Money.
            @endif
        </p>
    @else
        <div class="overflow-hidden rounded-md border border-rule bg-surface">
            <table class="w-full">
                <thead>
                    <tr class="border-b border-rule text-xs text-slate">
                        <th scope="col" class="px-3.5 py-2 text-left font-medium">Date</th>
                        <th scope="col" class="px-3.5 py-2 text-left font-medium">Payee</th>
                        <th scope="col" class="hidden px-3.5 py-2 text-left font-medium desk:table-cell">Account</th>
                        <th scope="col" class="hidden px-3.5 py-2 text-left font-medium desk:table-cell">Envelope</th>
                        <th scope="col" class="px-3.5 py-2 text-right font-medium">Amount</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($entries as $entry)
                        @if ($entry->kind === EntryKind::Transfer)
                            @php($sides = $entry->originals->flatMap->postings->whereNotNull('account_id')->sortBy('amount'))
                            @php($fee = (int) $sides->sum('amount') - (int) $entry->postings->whereNotNull('envelope_id')->sum('amount'))
                            @php($move = $entry->postings->where('description', \App\Support\Ledger::MOVE)->sortBy('amount'))
                            <tr class="border-b border-rule last:border-b-0 hover:bg-surface-2" wire:key="entry-{{ $entry->id }}">
                                <td class="figure whitespace-nowrap px-3.5 py-2 text-slate">{{ $entry->date->format('M j') }}</td>
                                <td class="px-3.5 py-2">
                                    <a href="{{ route('transfers.show', $entry) }}" class="hover:underline" wire:navigate>{{ $entry->payee ?? 'Transfer' }}</a>
                                    <span class="block text-xs text-slate">Transfer</span>
                                </td>
                                <td class="hidden px-3.5 py-2 text-slate desk:table-cell">{{ $sides->pluck('account.name')->join(' → ') }}</td>
                                <td class="hidden px-3.5 py-2 text-slate desk:table-cell">
                                    @if ($move->count() === 2)
                                        {{ $move->first()->envelope->name }} → {{ $move->last()->envelope->name }}
                                    @endif
                                    @if ($fee !== 0)
                                        <span class="text-flag">{{ \App\Support\Money::format(abs($fee)) }} difference to place</span>
                                    @endif
                                </td>
                                <td class="px-3.5 py-2 text-right"><x-money :cents="(int) $sides->map(fn ($p) => abs($p->amount))->min()" :currency="$sides->first()?->currency" :tone="false" /></td>
                            </tr>
                            @continue
                        @endif
                        @if ($entry->kind === EntryKind::Combined)
                            @php($sides = $entry->originals->flatMap->postings->whereNotNull('account_id'))
                            @php($left = (int) $sides->sum('amount') - (int) $entry->postings->whereNotNull('envelope_id')->sum('amount'))
                            @php($placedIn = $entry->postings->whereNotNull('envelope_id'))
                            <tr class="border-b border-rule last:border-b-0 hover:bg-surface-2" wire:key="entry-{{ $entry->id }}">
                                <td class="figure whitespace-nowrap px-3.5 py-2 text-slate">{{ $entry->originals->min('date')?->format('M j') }}–{{ $entry->originals->max('date')?->format('j') }}</td>
                                <td class="px-3.5 py-2">
                                    <a href="{{ route('combined.show', $entry) }}" class="hover:underline" wire:navigate>{{ $entry->payee ?? 'Combined line' }}</a>
                                    <span class="block text-xs text-slate">Combined · {{ $entry->originals->count() }}<span class="desk:hidden"> · {{ $sides->first()?->account?->name }}</span></span>
                                </td>
                                <td class="hidden px-3.5 py-2 text-slate desk:table-cell">{{ $sides->pluck('account.name')->unique()->join(', ') }}</td>
                                <td class="hidden px-3.5 py-2 text-slate desk:table-cell">
                                    @if ($placedIn->count() === 1)
                                        {{ $placedIn->first()->envelope->name }}
                                    @elseif ($placedIn->count() > 1)
                                        Split {{ $placedIn->count() }}
                                    @endif
                                    @if ($left !== 0)
                                        <span class="text-flag">{{ $placedIn->isEmpty() ? 'Not placed yet' : '· '.\App\Support\Money::format(abs($left)).' left to place' }}</span>
                                    @endif
                                </td>
                                <td class="px-3.5 py-2 text-right"><x-money :cents="(int) $sides->sum('amount')" :currency="$sides->first()?->currency" :tone="false" /></td>
                            </tr>
                            @continue
                        @endif
                        @php($side = $entry->postings->whereNotNull('account_id')->first())
                        <tr class="border-b border-rule last:border-b-0 hover:bg-surface-2" wire:key="entry-{{ $entry->id }}">
                            <td class="figure whitespace-nowrap px-3.5 py-2 text-slate">{{ $entry->date->format('M j') }}</td>
                            <td class="px-3.5 py-2">
                                <a href="{{ route('transactions.show', $entry) }}" class="hover:underline" wire:navigate>{{ $entry->kind === EntryKind::Opening ? 'Opening balance' : ($entry->payee ?? 'No payee') }}</a>
                                <span class="block text-xs text-slate desk:hidden">{{ $side->account->name }}@if ($entry->kind->isPlacedLikeATransaction()) · @include('partials.placed', ['entry' => $entry])@endif</span>
                            </td>
                            <td class="hidden px-3.5 py-2 text-slate desk:table-cell">{{ $side->account->name }}</td>
                            <td class="hidden px-3.5 py-2 text-slate desk:table-cell">@include('partials.placed', ['entry' => $entry])</td>
                            <td class="px-3.5 py-2 text-right"><x-money :cents="$side->amount" :currency="$side->currency" :tone="false" /></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $entries->links() }}
    @endif
</div>
