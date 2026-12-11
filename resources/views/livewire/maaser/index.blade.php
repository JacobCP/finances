<?php

use App\Enums\CategoryKind;
use App\Models\Category;
use App\Models\Entry;
use App\Models\Envelope;
use App\Support\Ledger;
use App\Support\Maaser;
use App\Support\Money;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/*
 * Ma'aser (.specs/finances.md): due, taken and still to take per currency,
 * the ma'aser envelopes, and every income with its figures. Set aside sets
 * all that is still to take of one income (or of every one) aside into the
 * envelope picked, out of the envelope the income went to; for less, or
 * another rate, a deduction or a custom amount, open the income. Rates by
 * category and which envelopes hold ma'aser are set at the foot.
 */
new #[Title("Ma'aser · Finances")] class extends Component {
    #[Url(as: 'show', history: false)]
    public $show = 'owing';

    public $into = null;

    /** @var array<int, string> */
    public array $rates = [];

    public ?string $done = null;

    public function mount(): void
    {
        $this->show = $this->show === 'all' ? 'all' : 'owing';
        $this->into = Maaser::lastEnvelope();
        $this->fillRates();
    }

    #[On('ledger-changed')]
    public function refresh(): void {}

    private function fillRates(): void
    {
        $this->rates = Category::query()->where('kind', CategoryKind::Income)->get()
            ->mapWithKeys(fn (Category $c) => [$c->id => $c->maaser_rate === null ? '' : rtrim(Maaser::formatRate($c->maaser_rate), '%')])
            ->all();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'rates' => ['array'],
            'rates.*' => ['nullable', 'string', function ($attribute, $value, $fail) {
                if (trim((string) $value) !== '' && Maaser::parseRate($value) === null) {
                    $fail('Give a rate from 0 to 100, such as 10 or 12.5, or leave it blank for the usual.');
                }
            }],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [];
    }

    public function setAside(int $id): void
    {
        $row = Maaser::incomes(owing: true)->first(fn (array $row) => $row['entry']->id === $id);
        $this->done = $row ? $this->setAsideRow($row) : null;
        $this->dispatch('ledger-changed');
    }

    public function setAsideAll(): void
    {
        $count = 0;
        foreach (Maaser::incomes(owing: true) as $row) {
            $count += $this->setAsideRow($row) ? 1 : 0;
        }
        $this->done = $count ? "Set aside ma'aser for {$count} ".($count === 1 ? 'income' : 'incomes').'.' : null;
        $this->dispatch('ledger-changed');
    }

    /** @param  array{entry: Entry, left: int}  $row */
    private function setAsideRow(array $row): ?string
    {
        $into = Envelope::query()->whereKey($this->into)->where('is_maaser', true)->first();
        if (! $into) {
            $this->addError('into', "Pick the ma'aser envelope to set it aside into.");

            return null;
        }

        $from = Envelope::find(Maaser::sourceOf($row['entry']));
        if (! $from || $from->is($into)) {
            // Income that went straight into the ma'aser envelope needs no move.
            $this->addError('into', 'Income into '.$into->name.' is already there. Open it to set ma\'aser aside from somewhere else.');

            return null;
        }

        Ledger::setAsideMaaser($row['entry'], $from, $into, $row['left'], $row['entry']->date);

        return 'Set aside '.Money::format($row['left']).' into '.$into->name.'.';
    }

    public function saveRates(): void
    {
        $this->validate();

        foreach ($this->rates as $id => $text) {
            Category::query()->whereKey($id)->where('kind', CategoryKind::Income)
                ->update(['maaser_rate' => trim((string) $text) === '' ? null : Maaser::parseRate($text)]);
        }

        $this->fillRates();
        $this->done = 'Rates saved.';
        $this->dispatch('ledger-changed');
    }

    public function toggleEnvelope(int $id): void
    {
        $envelope = Envelope::find($id);
        $envelope?->update(['is_maaser' => ! $envelope->is_maaser]);
        if ($envelope?->is_maaser && ! $this->into) {
            $this->into = $envelope->id;
        }
        if (! $envelope?->is_maaser && (int) $this->into === $id) {
            $this->into = Maaser::lastEnvelope();
        }
        $this->dispatch('ledger-changed');
    }

    public function with(): array
    {
        $incomes = Maaser::incomes();
        $owing = $incomes->filter(fn (array $row) => $row['left'] > 0)->values();
        $categories = Category::query()->where('kind', CategoryKind::Income)->whereNull('parent_id')->with('children')->orderBy('name')->get();

        return [
            'totals' => Maaser::totals($incomes),
            'maaserEnvelopes' => Maaser::envelopes(),
            'rows' => $this->show === 'all' ? $incomes->take(200) : $owing,
            'owingCount' => $owing->count(),
            'allCount' => $incomes->count(),
            'envelopes' => Envelope::query()->orderBy('name')->get(),
            'categories' => $categories,
            'categoryRates' => Category::query()->where('kind', CategoryKind::Income)->with('parent')->get()->keyBy('id'),
        ];
    }
}; ?>

<div class="grid gap-8">
    <header>
        <h1>Ma'aser</h1>
        <p class="mt-1 text-sm text-slate">Set aside from each income into a ma'aser envelope, and what is still to take.</p>
    </header>

    <section aria-labelledby="totals-heading">
        <h2 id="totals-heading" class="sr-only">Totals</h2>
        <div class="overflow-hidden rounded-md border border-rule bg-surface">
            <table class="w-full">
                <thead>
                    <tr class="border-b border-rule text-xs text-slate">
                        <th scope="col" class="px-3.5 py-2 text-left font-medium">Currency</th>
                        <th scope="col" class="px-3.5 py-2 text-right font-medium">Due</th>
                        <th scope="col" class="px-3.5 py-2 text-right font-medium">Taken</th>
                        <th scope="col" class="px-3.5 py-2 text-right font-medium">Still to take</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($totals as $code => $total)
                        <tr class="border-b border-rule last:border-b-0">
                            <th scope="row" class="px-3.5 py-2 text-left font-normal"><span class="hidden desk:inline">{{ $total['currency']->getLabel() }}</span><span class="desk:hidden">{{ $code }}</span></th>
                            <td class="px-3.5 py-2 text-right"><x-money :cents="$total['due'] ?: null" :tone="false" /></td>
                            <td class="px-3.5 py-2 text-right"><x-money :cents="$total['taken'] ?: null" :tone="false" /></td>
                            <td class="px-3.5 py-2 text-right">
                                @if ($total['left'] > 0)
                                    <x-money :cents="$total['left']" :tone="false" class="text-flag" />
                                @elseif ($total['due'] > 0)
                                    <span class="text-sm text-ok">✓ All taken</span>
                                @else
                                    <x-money :cents="null" />
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section aria-labelledby="envelopes-heading">
        <h2 id="envelopes-heading" class="mb-2.5">Ma'aser envelopes <span class="ml-1 text-sm font-normal text-slate-soft">{{ $maaserEnvelopes->count() }}</span></h2>
        @if ($maaserEnvelopes->isEmpty())
            <p class="rounded-md border border-rule bg-surface px-3.5 py-2.5 text-sm text-slate">No envelope is marked for ma'aser yet. Mark the one it goes into under <a href="#settings-heading" class="underline underline-offset-2 hover:text-ink">Which envelopes hold ma'aser</a>.</p>
        @else
            <div class="overflow-hidden rounded-md border border-rule bg-surface">
                <table class="w-full">
                    <thead>
                        <tr class="border-b border-rule text-xs text-slate">
                            <th scope="col" class="px-3.5 py-2 text-left font-medium">Envelope</th>
                            <th scope="col" class="px-3.5 py-2 text-right font-medium">Holds CAD</th>
                            <th scope="col" class="px-3.5 py-2 text-right font-medium">Holds USD</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($maaserEnvelopes as $row)
                            <tr class="border-b border-rule last:border-b-0 hover:bg-surface-2" wire:key="maaser-envelope-{{ $row['envelope']->id }}">
                                <td class="px-3.5 py-2"><a href="{{ route('envelopes.show', $row['envelope']) }}" class="hover:underline" wire:navigate>{{ $row['envelope']->name }}</a></td>
                                @foreach (['CAD', 'USD'] as $code)
                                    <td class="px-3.5 py-2 text-right">
                                        <x-money :cents="$row['currencies'][$code]['holds']" />
                                        @if ($row['currencies'][$code]['setAside'])
                                            <span class="block text-xs text-slate">set aside <x-money :cents="$row['currencies'][$code]['setAside']" :tone="false" /></span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <section aria-labelledby="incomes-heading">
        <div class="mb-2.5 flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-baseline gap-4">
                <h2 id="incomes-heading">Incomes</h2>
                <nav class="flex gap-1 text-sm" aria-label="Which incomes">
                    <a href="{{ route('maaser') }}" wire:navigate @class(['rounded-sm px-2 py-0.5', 'bg-surface-2 text-ink' => $show === 'owing', 'text-slate hover:text-ink' => $show !== 'owing']) @if ($show === 'owing') aria-current="page" @endif>Still to take <span class="figure text-slate-soft">{{ $owingCount }}</span></a>
                    <a href="{{ route('maaser', ['show' => 'all']) }}" wire:navigate @class(['rounded-sm px-2 py-0.5', 'bg-surface-2 text-ink' => $show === 'all', 'text-slate hover:text-ink' => $show !== 'all']) @if ($show === 'all') aria-current="page" @endif>All <span class="figure text-slate-soft">{{ $allCount }}</span></a>
                </nav>
            </div>
            @if ($owingCount > 0 && $maaserEnvelopes->isNotEmpty())
                <div class="flex items-end gap-2">
                    <flux:select wire:model.live="into" size="sm" aria-label="Set aside into">
                        @foreach ($maaserEnvelopes as $row)
                            <option value="{{ $row['envelope']->id }}">Into {{ $row['envelope']->name }}</option>
                        @endforeach
                    </flux:select>
                    @if ($owingCount > 1)
                        <flux:button size="sm" wire:click="setAsideAll" wire:confirm="Set aside all that is still to take, for every income?">Set aside all</flux:button>
                    @endif
                </div>
            @endif
        </div>

        @error('into')
            <p class="mb-2 text-sm text-alert" role="alert">{{ $message }}</p>
        @enderror
        @if ($done)
            <p class="mb-2 text-sm text-ok" role="status">✓ {{ $done }}</p>
        @endif

        @if ($rows->isEmpty())
            <p class="rounded-md border border-rule bg-surface px-3.5 py-2.5 text-sm text-slate">
                @if ($allCount === 0)
                    No income yet. Income is a transaction placed with an income category; set those up under <a href="{{ route('categories') }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>Categories</a>.
                @else
                    ✓ Nothing still to take.
                @endif
            </p>
        @else
            <div class="overflow-hidden rounded-md border border-rule bg-surface">
                <table class="w-full">
                    <thead>
                        <tr class="border-b border-rule text-xs text-slate">
                            <th scope="col" class="hidden px-3.5 py-2 text-left font-medium desk:table-cell">Date</th>
                            <th scope="col" class="px-3.5 py-2 text-left font-medium">Income</th>
                            <th scope="col" class="hidden px-3.5 py-2 text-right font-medium desk:table-cell">Amount</th>
                            <th scope="col" class="hidden px-3.5 py-2 text-right font-medium desk:table-cell">Due</th>
                            <th scope="col" class="hidden px-3.5 py-2 text-right font-medium desk:table-cell">Taken</th>
                            <th scope="col" class="px-3.5 py-2 text-right font-medium">Still to take</th>
                            @if ($maaserEnvelopes->isNotEmpty() && $owingCount > 0)
                                <th scope="col" class="px-3.5 py-2"><span class="sr-only">Set aside</span></th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr class="border-b border-rule last:border-b-0 hover:bg-surface-2" wire:key="income-{{ $row['entry']->id }}">
                                <td class="figure hidden whitespace-nowrap px-3.5 py-2 text-slate desk:table-cell">{{ $row['entry']->date->format('M j, Y') }}</td>
                                <td class="px-3.5 py-2">
                                    <a href="{{ route('maaser.show', $row['entry']) }}" class="hover:underline" wire:navigate>{{ $row['entry']->payee ?? 'Income' }}</a>
                                    <span class="block text-xs text-slate">
                                        <span class="desk:hidden">{{ $row['entry']->date->format('M j') }} · <x-money :cents="$row['income']" :currency="$row['currency']" :tone="false" /> · </span>
                                        @if ($row['custom'])
                                            Custom amount
                                        @elseif ($row['rate'] !== null)
                                            {{ \App\Support\Maaser::formatRate($row['rate']) }}
                                        @else
                                            Mixed rates
                                        @endif
                                        @if ($row['deduction'])
                                            · less <x-money :cents="$row['deduction']" :tone="false" />
                                        @endif
                                    </span>
                                </td>
                                <td class="hidden px-3.5 py-2 text-right desk:table-cell"><x-money :cents="$row['income']" :currency="$row['currency']" :tone="false" /></td>
                                <td class="hidden px-3.5 py-2 text-right desk:table-cell"><x-money :cents="$row['due']" :tone="false" /></td>
                                <td class="hidden px-3.5 py-2 text-right desk:table-cell"><x-money :cents="$row['taken'] ?: null" :tone="false" /></td>
                                <td class="px-3.5 py-2 text-right">
                                    @if ($row['left'] > 0)
                                        <x-money :cents="$row['left']" :currency="$row['currency']" :tone="false" class="text-flag" />
                                    @elseif ($row['left'] < 0)
                                        <span class="text-xs text-slate"><x-money :cents="-$row['left']" :tone="false" /> over</span>
                                    @else
                                        <span class="text-sm text-ok">✓<span class="sr-only"> All taken</span></span>
                                    @endif
                                </td>
                                @if ($maaserEnvelopes->isNotEmpty() && $owingCount > 0)
                                    <td class="px-3.5 py-2 text-right">
                                        @if ($row['left'] > 0)
                                            <flux:button size="xs" wire:click="setAside({{ $row['entry']->id }})">Set aside</flux:button>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($show === 'all' && $allCount > $rows->count())
                <p class="mt-2 text-xs text-slate">The latest {{ $rows->count() }} of {{ $allCount }}.</p>
            @endif
        @endif
    </section>

    <section aria-labelledby="rates-heading">
        <h2 id="rates-heading" class="mb-1">Rates by category</h2>
        <p class="mb-2.5 text-sm text-slate">Each income category's usual rate. Blank takes {{ \App\Support\Maaser::formatRate(\App\Support\Maaser::DEFAULT_RATE) }}, or the main category's rate for a subcategory; 0 means it does not count. Open an income to change it just there.</p>
        @if ($categories->isEmpty())
            <p class="rounded-md border border-rule bg-surface px-3.5 py-2.5 text-sm text-slate">No income categories yet. Add them under <a href="{{ route('categories') }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>Categories</a>.</p>
        @else
            <form wire:submit="saveRates" class="grid gap-3">
                <ul class="overflow-hidden rounded-md border border-rule bg-surface">
                    @foreach ($categories as $category)
                        @foreach ([$category, ...$category->children] as $item)
                            <li class="flex items-center gap-3 border-b border-rule px-3.5 py-1.5 last:border-b-0" wire:key="rate-{{ $item->id }}">
                                <label for="rate-{{ $item->id }}" @class(['min-w-0 flex-1', 'pl-4 text-slate' => $item->parent_id])>{{ $item->parent_id ? $category->name.': '.$item->name : $item->name }}</label>
                                <div class="flex items-center gap-1.5">
                                    <input id="rate-{{ $item->id }}" wire:model="rates.{{ $item->id }}" inputmode="decimal" autocomplete="off"
                                        placeholder="{{ rtrim(\App\Support\Maaser::formatRate($item->parent_id ? \App\Support\Maaser::rateOf($categoryRates[$category->id]) : \App\Support\Maaser::DEFAULT_RATE), '%') }}"
                                        class="figure w-16 rounded-sm border border-rule bg-surface px-2 py-1 text-right text-ink placeholder:text-slate-soft focus:border-signal focus:outline-none" />
                                    <span class="text-sm text-slate">%</span>
                                </div>
                            </li>
                            @error('rates.'.$item->id)
                                <li class="px-3.5 pb-2 text-sm text-alert" role="alert">{{ $message }}</li>
                            @enderror
                        @endforeach
                    @endforeach
                </ul>
                <div><flux:button type="submit" size="sm">Save rates</flux:button></div>
            </form>
        @endif
    </section>

    <section aria-labelledby="settings-heading">
        <h2 id="settings-heading" class="mb-1">Which envelopes hold ma'aser</h2>
        <p class="mb-2.5 text-sm text-slate">Ma'aser is set aside into these, and paying out of them can be covered from another envelope.</p>
        <ul class="flex flex-wrap gap-1.5" aria-label="Envelopes">
            @foreach ($envelopes as $envelope)
                <li>
                    <button type="button" wire:click="toggleEnvelope({{ $envelope->id }})" aria-pressed="{{ $envelope->is_maaser ? 'true' : 'false' }}" @class(['rounded-sm border px-2.5 py-1 text-sm', 'border-signal bg-signal-wash text-ink' => $envelope->is_maaser, 'border-rule text-slate hover:text-ink' => ! $envelope->is_maaser])>
                        @if ($envelope->is_maaser)✓ @endif{{ $envelope->name }}
                    </button>
                </li>
            @endforeach
        </ul>
    </section>
</div>
