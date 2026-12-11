<?php

use App\Enums\EntryKind;
use App\Models\Category;
use App\Models\Entry;
use App\Models\Envelope;
use App\Models\Rule;
use App\Support\Ledger;
use App\Support\Money;
use App\Support\Rules;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/*
 * Review (the R key): every transaction no rule placed, oldest first, with
 * the account's usual envelope filled in so one click confirms it
 * (.specs/finances.md, Accounts and data in). Several can be ticked and
 * combined into one line, placed once. "Always" makes a rule from the row as
 * it is confirmed, so the next one like it never comes here.
 */
new #[Title('Review · Finances')] class extends Component {
    /** @var array<int, array{envelope_id: int|string|null, category_id: int|string|null, always: bool}> */
    public array $choices = [];

    /** @var list<int|string> */
    public array $selected = [];

    /** @var array<string, array{from: int|string|null, to: int|string|null}> an envelope move per suggested transfer, keyed "{out}-{in}" */
    public array $moves = [];

    public ?string $said = null;

    #[On('ledger-changed')]
    public function refresh(): void {}

    /** @return \Illuminate\Database\Eloquent\Collection<int, Entry> */
    private function waiting()
    {
        return Entry::query()->waiting()
            ->with(['postings.account.usualEnvelope', 'postings.envelope', 'originals.postings.account'])
            ->orderBy('date')->orderBy('id')
            ->limit(200)
            ->get();
    }

    /** The account side of a row: its own, or its first original's. */
    private function side(Entry $entry): ?\App\Models\Posting
    {
        return $entry->kind->holdsOriginals()
            ? $entry->originals->flatMap->postings->whereNotNull('account_id')->first()
            : $entry->postings->whereNotNull('account_id')->first();
    }

    public function confirm(int $id): bool
    {
        $this->said = null;
        $entry = Entry::query()->waiting()->find($id);
        if (! $entry) {
            return false;
        }

        $choice = $this->choices[$id] ?? [];
        $envelopeId = (int) ($choice['envelope_id'] ?? 0);
        if (! Envelope::whereKey($envelopeId)->exists()) {
            $this->addError("choices.$id.envelope_id", 'Pick the envelope this goes to.');

            return false;
        }
        $categoryId = Category::whereKey((int) ($choice['category_id'] ?? 0))->value('id');

        $placed = $entry->toPlace();
        Ledger::place($entry, $envelopeId, $categoryId);

        if (! empty($choice['always']) && $entry->kind === EntryKind::Transaction && $entry->payee) {
            $side = $entry->postings()->whereNotNull('account_id')->first();
            Rule::query()->updateOrCreate(
                ['account_id' => $side->account_id, 'match' => mb_substr($entry->payee, 0, 200), 'direction' => $placed < 0 ? 'out' : 'in'],
                ['envelope_id' => $envelopeId, 'category_id' => $categoryId],
            );
            $this->said = "From now on, {$entry->payee} on {$side->account->name} goes to ".Envelope::find($envelopeId)->name.'. Change it under Rules.';
        }

        unset($this->choices[$id]);
        $this->selected = array_values(array_diff($this->selected, [$id, (string) $id]));
        $this->dispatch('ledger-changed');

        return true;
    }

    /** Confirm every row that has an envelope picked. */
    public function confirmAll(): void
    {
        $count = 0;
        foreach ($this->waiting() as $entry) {
            if (! empty($this->choices[$entry->id]['envelope_id'])) {
                $count += $this->confirm($entry->id) ? 1 : 0;
            }
        }
        $this->said = $count > 0 ? "Placed {$count}." : 'Pick an envelope on a row first.';
    }

    public function combine(): void
    {
        $this->said = null;
        $ids = array_map('intval', $this->selected);
        $entries = Entry::query()->waiting()->where('kind', EntryKind::Transaction)->whereIn('id', $ids)->orderBy('date')->get();

        if ($entries->count() < 2) {
            $this->addError('combine', 'Tick two or more transactions to combine. A combined line cannot go inside another.');

            return;
        }

        try {
            $line = Ledger::combine($entries);
        } catch (InvalidArgumentException) {
            $this->addError('combine', 'Combine transactions in one currency only. Untick the others.');

            return;
        }

        $this->selected = [];
        $this->said = 'Combined '.$entries->count().' into one line. Place it below, or open it to split it.';
        $this->dispatch('ledger-changed');
        unset($line);
    }

    /**
     * Match a suggested transfer: the two sides stop waiting, and an
     * envelope move goes with it when both envelopes are picked.
     */
    public function matchTransfer(int $outId, int $inId): void
    {
        $this->said = null;
        $out = Entry::query()->find($outId);
        $in = Entry::query()->find($inId);
        if (! $out || ! $in) {
            return;
        }

        $move = $this->moves["$outId-$inId"] ?? [];
        $from = Envelope::whereKey((int) ($move['from'] ?? 0))->value('id');
        $to = Envelope::whereKey((int) ($move['to'] ?? 0))->value('id');

        try {
            Ledger::matchTransfer($out, $in, $from, $to);
        } catch (InvalidArgumentException $error) {
            $this->addError("moves.$outId-$inId", $error->getMessage());

            return;
        }

        unset($this->moves["$outId-$inId"]);
        $this->said = $from && $to && $from !== $to ? 'Matched, with the envelope move.' : 'Matched as a transfer.';
        $this->dispatch('ledger-changed');
    }

    public function applyRules(): void
    {
        $placed = (new Rules)->applyToWaiting();
        $this->said = $placed > 0 ? "Rules placed {$placed}." : 'No rule matches what is waiting.';
        if ($placed > 0) {
            $this->dispatch('ledger-changed');
        }
    }

    public function with(): array
    {
        $entries = $this->waiting();

        foreach ($entries as $entry) {
            if (! isset($this->choices[$entry->id])) {
                // A transfer's move is not a placement; never offer its envelope for the fee.
                $placed = $entry->postings->whereNotNull('envelope_id')->where('description', '!==', Ledger::MOVE)->first();
                $this->choices[$entry->id] = [
                    'envelope_id' => $placed?->envelope_id ?? $this->side($entry)?->account?->usual_envelope_id,
                    'category_id' => null,
                    'always' => false,
                ];
            }
        }

        $total = Entry::query()->waiting()->count();

        return [
            'entries' => $entries,
            'transfers' => \App\Support\Transfers::suggestions(),
            'total' => $total,
            'sides' => $entries->mapWithKeys(fn (Entry $e) => [$e->id => $this->side($e)]),
            'envelopes' => Envelope::query()->orderBy('name')->get(),
            'categories' => Category::query()->whereNull('parent_id')->with('children')->orderBy('name')->get()->groupBy(fn (Category $c) => $c->kind->value),
            'hasRules' => Rule::query()->exists(),
            'ready' => collect($this->choices)->only($entries->pluck('id'))->filter(fn ($c) => ! empty($c['envelope_id']))->count(),
        ];
    }
}; ?>

<div class="grid gap-6">
    <header class="flex flex-wrap items-baseline justify-between gap-3">
        <h1>Review <span class="ml-1 text-sm font-normal text-slate-soft">{{ $total }}</span></h1>
        <div class="flex items-center gap-4 text-sm">
            @if (Route::has('rules'))
                <a href="{{ route('rules') }}" class="text-slate underline-offset-2 hover:text-ink hover:underline" wire:navigate>Rules</a>
            @endif
            @if (Route::has('imports.create'))
                <a href="{{ route('imports.create') }}" class="text-slate underline-offset-2 hover:text-ink hover:underline" wire:navigate>Import a file</a>
            @endif
        </div>
    </header>

    @if ($said)
        <p class="text-sm text-slate" role="status">{{ $said }}</p>
    @endif

    @if ($transfers !== [])
        <section aria-labelledby="transfers-heading">
            <h2 id="transfers-heading" class="mb-1">Transfers <span class="ml-1 text-sm font-normal text-slate-soft">{{ count($transfers) }}</span></h2>
            <p class="mb-2.5 text-sm text-slate">These look like money moving between your own accounts. Matched, neither touches an envelope, unless you pick a move.</p>
            <ul class="overflow-hidden rounded-md border border-rule bg-surface" aria-label="Transfers to match">
                @foreach ($transfers as $pair)
                    @php($outSide = $pair['out']->postings->whereNotNull('account_id')->first())
                    @php($inSide = $pair['in']->postings->whereNotNull('account_id')->first())
                    @php($key = $pair['out']->id.'-'.$pair['in']->id)
                    <li class="grid grid-cols-[1fr_auto] items-center gap-x-3 gap-y-2 border-b border-rule px-3.5 py-2.5 last:border-b-0 desk:grid-cols-[minmax(0,1fr)_7rem_9rem_9rem_auto]" wire:key="transfer-{{ $key }}">
                        <span class="min-w-0">
                            <span class="block truncate">{{ $outSide->account->name }} → {{ $inSide->account->name }}</span>
                            <span class="block truncate text-xs text-slate"><span class="figure">{{ $pair['out']->date->format('M j') }}{{ $pair['in']->date->isSameDay($pair['out']->date) ? '' : ' / '.$pair['in']->date->format('M j') }}</span> · {{ $pair['out']->payee ?? 'No payee' }}</span>
                        </span>
                        <span class="text-right"><x-money :cents="abs($outSide->amount)" :currency="$outSide->currency" :tone="false" /></span>
                        <span class="col-span-2 grid grid-cols-2 gap-2 desk:col-span-2">
                            <flux:select size="sm" wire:model="moves.{{ $key }}.from" aria-label="Move from envelope">
                                <option value="">No move</option>
                                @foreach ($envelopes as $envelope)
                                    <option value="{{ $envelope->id }}">From {{ $envelope->name }}</option>
                                @endforeach
                            </flux:select>
                            <flux:select size="sm" wire:model="moves.{{ $key }}.to" aria-label="Move to envelope">
                                <option value="">No move</option>
                                @foreach ($envelopes as $envelope)
                                    <option value="{{ $envelope->id }}">To {{ $envelope->name }}</option>
                                @endforeach
                            </flux:select>
                        </span>
                        <span class="col-span-2 flex justify-end desk:col-span-1">
                            <flux:button size="sm" variant="primary" wire:click="matchTransfer({{ $pair['out']->id }}, {{ $pair['in']->id }})">Match</flux:button>
                        </span>
                        @error("moves.$key")
                            <span class="col-span-2 text-xs text-alert desk:col-span-5" role="alert">{{ $message }}</span>
                        @enderror
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($entries->isEmpty())
        <p class="rounded-md border border-rule bg-surface px-3.5 py-2.5 text-slate"><span class="text-ok">✓</span> Nothing waits for review. Every transaction is in an envelope.</p>
    @else
        <div class="flex flex-wrap items-center gap-3">
            <flux:button variant="primary" size="sm" wire:click="confirmAll" :disabled="$ready === 0">Confirm {{ $ready }} with an envelope</flux:button>
            <flux:button size="sm" wire:click="combine" :disabled="count($selected) < 2">Combine {{ count($selected) >= 2 ? count($selected) : '' }} ticked</flux:button>
            @if ($hasRules)
                <flux:button size="sm" variant="ghost" wire:click="applyRules">Run rules again</flux:button>
            @endif
            @error('combine')
                <p class="w-full text-sm text-alert" role="alert">{{ $message }}</p>
            @enderror
        </div>

        <ul class="overflow-hidden rounded-md border border-rule bg-surface" aria-label="Waiting for review">
            @foreach ($entries as $entry)
                @php($side = $sides[$entry->id])
                @php($combined = $entry->kind->holdsOriginals())
                @php($left = $entry->toPlace())
                <li class="grid grid-cols-[auto_1fr_auto] items-center gap-x-3 gap-y-2 border-b border-rule px-3.5 py-2.5 last:border-b-0 desk:grid-cols-[auto_minmax(0,1fr)_7rem_10rem_9rem_auto]" wire:key="review-{{ $entry->id }}">
                    <span>
                        @unless ($combined)
                            <input type="checkbox" value="{{ $entry->id }}" wire:model.live="selected" aria-label="Tick {{ $entry->payee ?? 'this transaction' }} to combine" class="size-4 accent-signal" />
                        @endunless
                    </span>
                    <span class="min-w-0">
                        @if ($entry->kind === \App\Enums\EntryKind::Transfer)
                            <a href="{{ route('transfers.show', $entry) }}" class="block truncate hover:underline" wire:navigate>{{ $entry->payee ?? 'Transfer' }}</a>
                            <span class="block truncate text-xs text-slate"><span class="figure">{{ $entry->date->format('M j') }}</span> · Transfer · the two sides differ, usually a fee</span>
                        @elseif ($combined)
                            <a href="{{ route('combined.show', $entry) }}" class="block truncate hover:underline" wire:navigate>{{ $entry->payee ?? 'Combined line' }}</a>
                            <span class="block truncate text-xs text-slate"><span class="figure">{{ $entry->originals->min('date')->format('M j') }}–{{ $entry->originals->max('date')->format('j') }}</span> · Combined · {{ $entry->originals->count() }} from {{ $side?->account?->name }}</span>
                        @else
                            <a href="{{ route('transactions.show', $entry) }}" class="block truncate hover:underline" wire:navigate>{{ $entry->payee ?? 'No payee' }}</a>
                            <span class="block truncate text-xs text-slate"><span class="figure">{{ $entry->date->format('M j') }}</span> · {{ $side?->account?->name }}@if ($entry->postings->whereNotNull('envelope_id')->isNotEmpty()) · {{ Money::format(abs($left)) }} left to place @endif</span>
                        @endif
                    </span>
                    <span class="text-right"><x-money :cents="$left" :currency="$side?->currency" :tone="false" /></span>
                    <span class="col-span-3 desk:col-span-1">
                        <flux:select size="sm" wire:model.live="choices.{{ $entry->id }}.envelope_id" aria-label="Envelope for {{ $entry->payee ?? 'this transaction' }}">
                            <option value="">Envelope…</option>
                            @foreach ($envelopes as $envelope)
                                <option value="{{ $envelope->id }}">{{ $envelope->name }}</option>
                            @endforeach
                        </flux:select>
                        @if (! $combined && $entry->payee)
                            <label class="mt-1 flex items-center gap-1.5 text-xs text-slate" title="Make a rule: {{ $entry->payee }} on {{ $side?->account?->name }} always goes to this envelope">
                                <input type="checkbox" wire:model="choices.{{ $entry->id }}.always" class="size-3.5 accent-signal" />Always for this payee
                            </label>
                        @endif
                        @error("choices.$entry->id.envelope_id")
                            <span class="mt-1 block text-xs text-alert" role="alert">{{ $message }}</span>
                        @enderror
                    </span>
                    <span class="col-span-2 desk:col-span-1">
                        <flux:select size="sm" wire:model="choices.{{ $entry->id }}.category_id" aria-label="Category for {{ $entry->payee ?? 'this transaction' }}">
                            <option value="">Category…</option>
                            @foreach (['expense' => 'Expense', 'income' => 'Income'] as $kind => $label)
                                @if (isset($categories[$kind]))
                                    <optgroup label="{{ $label }}">
                                        @foreach ($categories[$kind] as $category)
                                            <option value="{{ $category->id }}">{{ $category->name }}</option>
                                            @foreach ($category->children as $child)
                                                <option value="{{ $child->id }}">{{ $category->name }}: {{ $child->name }}</option>
                                            @endforeach
                                        @endforeach
                                    </optgroup>
                                @endif
                            @endforeach
                        </flux:select>
                    </span>
                    <span class="flex items-center justify-end gap-3">
                        <flux:button size="sm" variant="primary" wire:click="confirm({{ $entry->id }})">Confirm</flux:button>
                    </span>
                </li>
            @endforeach
        </ul>
        @if ($total > $entries->count())
            <p class="text-xs text-slate">Showing the oldest {{ $entries->count() }} of {{ $total }}. Confirm these to see the rest.</p>
        @endif
    @endif
</div>
