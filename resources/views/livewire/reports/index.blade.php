<?php

use App\Models\Account;
use App\Models\Entity;
use App\Models\Envelope;
use App\Models\ExchangeRate;
use App\Models\Investment;
use App\Models\InvestmentGroup;
use App\Support\Rate;
use App\Support\Reports\CashFlow;
use App\Support\Reports\Series;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/*
 * Reports (.specs/finances.md): balances over time for net worth,
 * accounts, envelopes and investments, with Cash, Assets and Loans and CAD
 * and USD combined or apart; and the investment cash-flow report by month,
 * quarter or year, for one investment, a group or all. Every choice is in
 * the address, so a report can be kept as a link.
 */
new #[Title('Reports · Finances')] class extends Component {
    #[Url]
    public $subject = 'networth';

    /** @var list<string> */
    #[Url]
    public $buckets = ['cash', 'assets', 'loans'];

    #[Url]
    public $currencies = 'apart';

    #[Url]
    public $range = '12m';

    #[Url]
    public $entity = '';

    #[Url]
    public $period = 'month';

    /** "", "investment:ID" or "group:ID". */
    #[Url]
    public $flow = '';

    #[On('ledger-changed')]
    public function refresh(): void {}

    public function with(): array
    {
        foreach (['subject' => 'networth', 'currencies' => 'apart', 'range' => '12m', 'period' => 'month', 'flow' => ''] as $name => $default) {
            if (! is_string($this->{$name})) {
                $this->{$name} = $default;
            }
        }
        if (! is_array($this->buckets)) {
            $this->buckets = is_string($this->buckets) ? [$this->buckets] : [];
        }

        $range = array_key_exists($this->range, Series::RANGES) ? $this->range : '12m';
        $entityId = is_numeric($this->entity) ? (int) $this->entity : null;
        $series = Series::monthly($this->subject, array_values(array_filter((array) $this->buckets, 'is_string')), $range, $entityId);

        $combined = $this->currencies === 'combined' && count($series['values']) > 0 ? Series::combined($series) : null;

        [$flowType, $flowId] = array_pad(explode(':', $this->flow, 2), 2, null);
        $flowId = is_numeric($flowId) ? (int) $flowId : null;

        $latestRate = ExchangeRate::query()->orderByDesc('date')->first();

        return [
            'series' => $series,
            'combined' => $combined,
            'missingRates' => $combined !== null && in_array(null, $combined, true),
            'latestRate' => $latestRate ? Rate::format($latestRate->rate).' on '.$latestRate->date->format('M j') : null,
            'subjectLabel' => $this->subjectLabel(),
            'takesBuckets' => $this->subject === 'networth' || str_starts_with($this->subject, 'envelope:'),
            'takesEntity' => in_array($this->subject, ['networth', 'accounts'], true),
            'cashFlow' => CashFlow::report($this->period, $flowType === 'investment' ? $flowId : null, $flowType === 'group' ? $flowId : null),
            'envelopes' => Envelope::query()->orderBy('name')->get(['id', 'name']),
            'accounts' => Account::query()->orderBy('name')->get(['id', 'name', 'currency']),
            'investments' => Investment::query()->orderBy('name')->get(['id', 'name']),
            'groups' => InvestmentGroup::query()->orderBy('name')->get(['id', 'name']),
            'entities' => Entity::query()->orderBy('name')->get(['id', 'name']),
        ];
    }

    private function subjectLabel(): string
    {
        [$type, $id] = array_pad(explode(':', $this->subject, 2), 2, null);

        return match ($type) {
            'networth' => 'Net worth',
            'accounts' => 'All accounts',
            'investments' => 'All investments',
            'account' => Account::find($id)?->name ?? 'Account',
            'envelope' => Envelope::find($id)?->name ?? 'Envelope',
            'group' => InvestmentGroup::find($id)?->name ?? 'Group',
            'investment' => Investment::find($id)?->name ?? 'Investment',
            default => 'Pick what to chart',
        };
    }
}; ?>

<div class="grid gap-8">
    <header>
        <h1>Reports</h1>
    </header>

    <section aria-labelledby="over-time" class="grid gap-3">
        <h2 id="over-time">Balances over time</h2>

        <div class="flex flex-wrap items-end gap-3">
            <flux:select wire:model.live="subject" label="Chart" class="min-w-56">
                <option value="networth">Net worth</option>
                <option value="accounts">All accounts</option>
                <option value="investments">All investments</option>
                @if ($envelopes->isNotEmpty())
                    <optgroup label="Envelopes">
                        @foreach ($envelopes as $envelope)
                            <option value="envelope:{{ $envelope->id }}">{{ $envelope->name }}</option>
                        @endforeach
                    </optgroup>
                @endif
                @if ($accounts->isNotEmpty())
                    <optgroup label="Accounts">
                        @foreach ($accounts as $account)
                            <option value="account:{{ $account->id }}">{{ $account->name }} ({{ $account->currency->value }})</option>
                        @endforeach
                    </optgroup>
                @endif
                @if ($groups->isNotEmpty())
                    <optgroup label="Investment groups">
                        @foreach ($groups as $group)
                            <option value="group:{{ $group->id }}">{{ $group->name }}</option>
                        @endforeach
                    </optgroup>
                @endif
                @if ($investments->isNotEmpty())
                    <optgroup label="Investments">
                        @foreach ($investments as $investment)
                            <option value="investment:{{ $investment->id }}">{{ $investment->name }}</option>
                        @endforeach
                    </optgroup>
                @endif
            </flux:select>

            <flux:select wire:model.live="range" label="Over">
                @foreach (Series::RANGES as $value => $text)
                    <option value="{{ $value }}">{{ $text }}</option>
                @endforeach
            </flux:select>

            <flux:select wire:model.live="currencies" label="CAD and USD">
                <option value="apart">Apart</option>
                <option value="combined">Combined, in CAD</option>
            </flux:select>

            @if ($takesEntity && $entities->count() > 1)
                <flux:select wire:model.live="entity" label="Accounts of">
                    <option value="">Everyone</option>
                    @foreach ($entities as $item)
                        <option value="{{ $item->id }}">{{ $item->name }}</option>
                    @endforeach
                </flux:select>
            @endif
        </div>

        @if ($takesEntity && $entity !== '' && $entity !== null && $subject === 'networth')
            <p class="text-xs text-slate">For one owner, net worth is their accounts only: assets and loans belong to envelopes, not to anyone's accounts.</p>
        @endif
        @if ($takesBuckets)
            <fieldset class="flex flex-wrap items-center gap-4 text-sm">
                <legend class="sr-only">Count</legend>
                <span class="text-xs text-slate">Count</span>
                @foreach (['cash' => 'Cash', 'assets' => 'Assets', 'loans' => 'Loans'] as $value => $text)
                    <label class="flex items-center gap-1.5">
                        <input type="checkbox" value="{{ $value }}" wire:model.live="buckets" class="size-4 accent-[var(--signal)]"> {{ $text }}
                    </label>
                @endforeach
            </fieldset>
        @endif

        @if ($takesBuckets && array_filter((array) $buckets) === [])
            <p class="rounded-md border border-rule bg-surface px-3.5 py-2.5 text-slate">Tick Cash, Assets or Loans to chart them.</p>
        @elseif ($series['values'] === [])
            <p class="rounded-md border border-rule bg-surface px-3.5 py-2.5 text-slate">Nothing has moved here yet. Once entries are recorded, their balance over time shows here.</p>
        @elseif ($combined !== null)
            <x-line-chart :dates="$series['dates']" :points="$combined" currency="CAD" :label="$subjectLabel.', CAD and USD in CAD at each day’s rate'" />
            <p class="text-xs text-slate">
                @if ($missingRates)
                    Some months have no exchange rate yet, so they are left out. Rates arrive each business day from the Bank of Canada.
                @elseif ($latestRate)
                    The latest rate is {{ $latestRate }} CAD per USD, from the Bank of Canada.
                @endif
            </p>
        @else
            <div class="grid gap-3">
                @foreach ($series['values'] as $code => $points)
                    <x-line-chart :dates="$series['dates']" :points="$points" :currency="$code" :label="$subjectLabel.', '.\App\Enums\Currency::from($code)->getLabel()" />
                @endforeach
            </div>
        @endif
    </section>

    <section aria-labelledby="cash-flow" class="grid gap-3">
        <h2 id="cash-flow">Investment cash flow</h2>

        <div class="flex flex-wrap items-end gap-3">
            <flux:select wire:model.live="flow" label="For" class="min-w-56">
                <option value="">All investments</option>
                @if ($groups->isNotEmpty())
                    <optgroup label="Groups">
                        @foreach ($groups as $group)
                            <option value="group:{{ $group->id }}">{{ $group->name }}</option>
                        @endforeach
                    </optgroup>
                @endif
                @if ($investments->isNotEmpty())
                    <optgroup label="Investments">
                        @foreach ($investments as $investment)
                            <option value="investment:{{ $investment->id }}">{{ $investment->name }}</option>
                        @endforeach
                    </optgroup>
                @endif
            </flux:select>
            <flux:select wire:model.live="period" label="By">
                @foreach (CashFlow::PERIODS as $value => $text)
                    <option value="{{ $value }}">{{ $text }}</option>
                @endforeach
            </flux:select>
        </div>

        @forelse ($cashFlow as $code => $report)
            <div class="overflow-x-auto rounded-md border border-rule bg-surface" data-cash-flow="{{ $code }}">
                <table class="w-full">
                    <thead>
                        <tr class="border-b border-rule text-xs text-slate">
                            <th scope="col" class="px-3.5 py-2 text-left font-medium">{{ CashFlow::PERIODS[$period] ?? 'Month' }}</th>
                            <th scope="col" class="hidden px-3.5 py-2 text-right font-medium desk:table-cell">Capital in</th>
                            <th scope="col" class="hidden px-3.5 py-2 text-right font-medium desk:table-cell">Capital returned</th>
                            <th scope="col" class="px-3.5 py-2 text-right font-medium">Income</th>
                            <th scope="col" class="px-3.5 py-2 text-right font-medium">Expenses</th>
                            <th scope="col" class="px-3.5 py-2 text-right font-medium">Net {{ $code }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($report['rows'] as $row)
                            <tr class="border-b border-rule last:border-b-0 hover:bg-surface-2">
                                <td class="figure whitespace-nowrap px-3.5 py-2">{{ $row['period'] }}</td>
                                <td class="hidden px-3.5 py-2 text-right desk:table-cell"><x-money :cents="$row['capitalIn'] ?: null" :tone="false" /></td>
                                <td class="hidden px-3.5 py-2 text-right desk:table-cell"><x-money :cents="$row['returned'] ?: null" :tone="false" /></td>
                                <td class="px-3.5 py-2 text-right"><x-money :cents="$row['income'] ?: null" :tone="false" /></td>
                                <td class="px-3.5 py-2 text-right"><x-money :cents="$row['expenses'] ?: null" :tone="false" /></td>
                                <td class="px-3.5 py-2 text-right"><x-money :cents="$row['net']" :tone="false" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr class="border-t border-rule-strong bg-surface-2 font-medium">
                            <td class="px-3.5 py-2">Total</td>
                            <td class="hidden px-3.5 py-2 text-right desk:table-cell"><x-money :cents="$report['total']['capitalIn']" :tone="false" /></td>
                            <td class="hidden px-3.5 py-2 text-right desk:table-cell"><x-money :cents="$report['total']['returned']" :tone="false" /></td>
                            <td class="px-3.5 py-2 text-right"><x-money :cents="$report['total']['income']" :tone="false" /></td>
                            <td class="px-3.5 py-2 text-right"><x-money :cents="$report['total']['expenses']" :tone="false" /></td>
                            <td class="px-3.5 py-2 text-right"><x-money :cents="$report['total']['net']" :tone="false" /></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        @empty
            <p class="rounded-md border border-rule bg-surface px-3.5 py-2.5 text-slate">No money has moved through these investments yet. Link a transaction to an investment, as Capital in, Capital returned, Income or Expense, and it shows here.</p>
        @endforelse
        @if ($cashFlow !== [])
            <p class="text-xs text-slate desk:hidden">Capital in and returned are on a wider screen; Net counts them.</p>
        @endif
    </section>
</div>
