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
 * A combined line: several bank transactions placed as one, with a date
 * range. The originals stay underneath with their own account side, so each
 * account still matches the bank (.specs/finances.md, Transactions). The
 * line holds the envelope side, split like any transaction.
 */
new class extends Component {
    public Entry $entry;

    public string $payee = '';

    public string $notes = '';

    /** @var list<array{envelope_id: int|string|null, amount: string, category_id: int|string|null, description: string}> */
    public array $splits = [];

    public ?string $saved = null;

    public function mount(Entry $entry): void
    {
        abort_unless($entry->kind === EntryKind::Combined, 404);

        $this->entry = $entry;
        $this->payee = (string) $entry->payee;
        $this->notes = (string) $entry->notes;
        $sign = $entry->realAmount() > 0 ? 1 : -1;

        $this->splits = [];
        foreach ($entry->envelopePostings()->with('tags')->get() as $posting) {
            $this->splits[] = [
                'tags' => $posting->tags->pluck('id')->all(),
                'envelope_id' => $posting->envelope_id,
                'amount' => Money::input($sign * $posting->amount),
                'category_id' => $posting->category_id,
                'description' => (string) $posting->description,
            ];
        }
        if ($this->splits === []) {
            $this->addSplit();
        }
    }

    #[On('ledger-changed')]
    public function refresh(): void {}

    public function addSplit(): void
    {
        $this->splits[] = ['envelope_id' => null, 'amount' => '', 'category_id' => null, 'description' => '', 'tags' => []];
    }

    public function removeSplit(int $index): void
    {
        unset($this->splits[$index]);
        $this->splits = array_values($this->splits);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $amount = function ($attribute, $value, $fail) {
            if ($value !== '' && $value !== null && Money::parse($value) === null) {
                $fail('Type an amount, such as 84.20.');
            }
        };

        return [
            'payee' => ['nullable', 'string', 'max:200'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'splits' => ['array'],
            'splits.*.envelope_id' => ['nullable', 'exists:envelopes,id'],
            'splits.*.amount' => ['nullable', 'string', $amount],
            'splits.*.category_id' => ['nullable', 'exists:categories,id'],
            'splits.*.description' => ['nullable', 'string', 'max:200'],
            'splits.*.tags' => ['array'],
            'splits.*.tags.*' => ['integer', 'exists:tags,id'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'payee.max' => 'Keep the description to 200 characters.',
            'notes.max' => 'Keep the notes to 5,000 characters.',
            'splits.*.envelope_id.exists' => 'That envelope is gone. Pick another.',
            'splits.*.category_id.exists' => 'That category is gone. Pick another.',
            'splits.*.description.max' => 'Keep the description to 200 characters.',
            'splits.*.tags.*' => 'That tag is gone. Reload the page.',
        ];
    }

    public function save(): void
    {
        $this->validate();

        $total = $this->entry->realAmount();
        $sign = $total > 0 ? 1 : -1;
        $splits = [];
        $placed = 0;

        foreach ($this->splits as $index => $split) {
            if (empty($split['envelope_id'])) {
                if (trim((string) $split['amount']) !== '') {
                    $this->addError("splits.$index.envelope_id", 'Pick the envelope for this part, or clear its amount.');

                    return;
                }

                continue;
            }

            $part = trim((string) $split['amount']) === '' ? null : $sign * Money::parse($split['amount']);
            $splits[$index] = [
                'envelope_id' => (int) $split['envelope_id'],
                'amount' => $part,
                'category_id' => $split['category_id'] ?: null,
                'description' => trim((string) $split['description']) ?: null,
                // Tags are set on a transaction's page; a line keeps the ones it was given.
                'tags' => array_map('intval', $split['tags'] ?? []),
            ];
            $placed += $part ?? 0;
        }

        $blank = array_keys(array_filter($splits, fn ($split) => $split['amount'] === null));
        if (count($blank) > 1) {
            $this->addError('splits.'.$blank[1].'.amount', 'Give this part an amount. Only one part can take what is left.');

            return;
        }
        if ($blank !== []) {
            $splits[$blank[0]]['amount'] = $total - $placed;
        }
        $splits = array_filter($splits, fn ($split) => $split['amount'] !== 0);

        Ledger::updateCombined($this->entry, trim($this->payee) ?: null, array_values($splits), trim($this->notes) ?: null);
        $this->saved = 'Saved.';
        $this->dispatch('ledger-changed');
        $this->mount($this->entry->fresh());
    }

    public function takeOut(int $id): void
    {
        $original = $this->entry->originals()->find($id);
        if (! $original) {
            return;
        }

        $last = $this->entry->originals()->count() === 1;
        Ledger::takeOut($original);
        $this->dispatch('ledger-changed');

        if ($last) {
            $this->redirectRoute('review', navigate: true);
        }
    }

    public function uncombine(): void
    {
        Ledger::uncombine($this->entry);
        $this->dispatch('ledger-changed');
        $this->redirectRoute('transactions', navigate: true);
    }

    public function rendering($view): void
    {
        $view->title(($this->entry->payee ?? 'Combined line').' · Finances');
    }

    public function with(): array
    {
        $originals = $this->entry->originals()->with('postings.account')->orderBy('date')->orderBy('id')->get();
        $total = $this->entry->realAmount();
        $sign = $total > 0 ? 1 : -1;
        $placed = 0;
        $blank = 0;
        foreach ($this->splits as $split) {
            if (! empty($split['envelope_id'])) {
                if (trim((string) $split['amount']) === '') {
                    $blank++;
                } else {
                    $placed += Money::parse($split['amount']) ?? 0;
                }
            }
        }

        return [
            'originals' => $originals,
            'total' => $total,
            'left' => $blank > 0 ? 0 : abs($total) - $placed,
            'currency' => $originals->flatMap->postings->whereNotNull('account_id')->first()?->currency,
            'envelopes' => Envelope::query()->orderBy('name')->get(),
            'categories' => Category::query()->whereNull('parent_id')->with('children')->orderBy('name')->get()->groupBy(fn (Category $c) => $c->kind->value),
        ];
    }
}; ?>

<div class="grid gap-8">
    <header>
        <p class="text-xs text-slate"><a href="{{ route('transactions') }}" class="hover:text-ink" wire:navigate>Transactions</a> · Combined line</p>
        <div class="mt-1 flex flex-wrap items-baseline justify-between gap-3">
            <h1>{{ $entry->payee ?? 'Combined line' }}</h1>
            <p><x-money :cents="$total" :currency="$currency" :tone="false" class="text-heading!" /></p>
        </div>
        @if ($originals->isNotEmpty())
            <p class="figure mt-1 text-slate">{{ $originals->min('date')->format('M j') }} – {{ $originals->max('date')->format('M j, Y') }}</p>
        @endif
    </header>

    <section aria-labelledby="originals-heading">
        <h2 id="originals-heading" class="mb-2.5">From the bank <span class="ml-1 text-sm font-normal text-slate-soft">{{ $originals->count() }}</span></h2>
        <div class="overflow-hidden rounded-md border border-rule bg-surface">
            <table class="w-full">
                <thead>
                    <tr class="border-b border-rule text-xs text-slate">
                        <th scope="col" class="px-3.5 py-2 text-left font-medium">Date</th>
                        <th scope="col" class="px-3.5 py-2 text-left font-medium">Payee</th>
                        <th scope="col" class="hidden px-3.5 py-2 text-left font-medium desk:table-cell">Account</th>
                        <th scope="col" class="px-3.5 py-2 text-right font-medium">Amount</th>
                        <th scope="col" class="px-3.5 py-2"><span class="sr-only">Take out</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($originals as $original)
                        @php($side = $original->postings->whereNotNull('account_id')->first())
                        <tr class="border-b border-rule last:border-b-0" wire:key="original-{{ $original->id }}">
                            <td class="figure whitespace-nowrap px-3.5 py-2 text-slate">{{ $original->date->format('M j') }}</td>
                            <td class="px-3.5 py-2"><a href="{{ route('transactions.show', $original) }}" class="hover:underline" wire:navigate>{{ $original->payee ?? 'No payee' }}</a></td>
                            <td class="hidden px-3.5 py-2 text-slate desk:table-cell">{{ $side?->account?->name }}</td>
                            <td class="px-3.5 py-2 text-right"><x-money :cents="$side?->amount" :tone="false" /></td>
                            <td class="px-3.5 py-2 text-right text-xs"><button type="button" wire:click="takeOut({{ $original->id }})" class="text-slate underline underline-offset-2 hover:text-ink">Take out</button></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="mt-1.5 text-xs text-slate">A transaction taken out waits in Review on its own, and this line waits to be placed again.</p>
    </section>

    <form wire:submit="save" class="grid gap-8">
        <section aria-label="Description" class="rounded-md border border-rule bg-surface p-4">
            <flux:input wire:model="payee" label="Description" placeholder="Kroger, first half of December" autocomplete="off" />
        </section>

        <section aria-labelledby="splits-heading">
            <div class="mb-2.5 flex flex-wrap items-baseline justify-between gap-3">
                <h2 id="splits-heading">Envelopes</h2>
                <p class="text-sm" role="status">
                    @if ($left === 0)
                        <span class="text-ok">✓ All placed</span>
                    @else
                        <span @class(['text-flag' => $left > 0, 'text-alert' => $left < 0])>{{ Money::format(abs($left)) }} {{ $left > 0 ? 'left to place' : 'placed beyond the amount' }}</span>
                    @endif
                </p>
            </div>
            <div class="grid gap-3">
                @foreach ($splits as $i => $split)
                    <div class="grid gap-3 rounded-md border border-rule bg-surface p-3 sm:grid-cols-[1fr_8rem_1fr]" wire:key="split-{{ $i }}">
                        <flux:select wire:model.live="splits.{{ $i }}.envelope_id" label="Envelope">
                            <option value="">Not placed yet</option>
                            @foreach ($envelopes as $envelope)
                                <option value="{{ $envelope->id }}">{{ $envelope->name }}</option>
                            @endforeach
                        </flux:select>
                        <flux:input wire:model.live.debounce.400ms="splits.{{ $i }}.amount" label="Amount" placeholder="{{ count($splits) === 1 ? 'All' : 'The rest' }}" inputmode="decimal" autocomplete="off" class:input="font-mono" />
                        <flux:select wire:model="splits.{{ $i }}.category_id" label="Category">
                            <option value="">None</option>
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
                        <div class="sm:col-span-3">
                            <flux:input wire:model="splits.{{ $i }}.description" label="Description" placeholder="What this part was for" autocomplete="off" />
                        </div>
                        @if (count($splits) > 1)
                            <div class="sm:col-span-3">
                                <button type="button" wire:click="removeSplit({{ $i }})" class="text-xs text-slate underline underline-offset-2 hover:text-ink">Remove this part</button>
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
            <button type="button" wire:click="addSplit" class="mt-3 text-sm text-slate underline underline-offset-2 hover:text-ink">Split across another envelope</button>
        </section>

        <section aria-labelledby="notes-heading">
            <h2 id="notes-heading" class="mb-2.5">Notes</h2>
            <flux:textarea wire:model="notes" rows="3" aria-label="Notes" placeholder="Anything worth remembering about these" />
        </section>

        <div class="flex flex-wrap items-center gap-3">
            <flux:button variant="primary" type="submit">Save</flux:button>
            @if ($saved)
                <span class="text-sm text-ok" role="status">✓ {{ $saved }}</span>
            @endif
            <flux:button variant="ghost" class="ml-auto" wire:click="uncombine" wire:confirm="Take this line apart? Each transaction goes back on its own.">Take the line apart</flux:button>
        </div>
    </form>
</div>
