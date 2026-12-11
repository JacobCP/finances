<?php

use App\Enums\CategoryKind;
use App\Enums\Currency;
use App\Enums\EntryKind;
use App\Enums\InvestmentRole;
use App\Enums\Standing;
use App\Models\Account;
use App\Models\Category;
use App\Models\Commitment;
use App\Models\Entry;
use App\Models\Envelope;
use App\Models\Investment;
use App\Models\InvestmentGroup;
use App\Rules\UniqueName;
use App\Support\Balances;
use App\Support\Investments;
use App\Support\Ledger;
use App\Support\Loans;
use App\Support\Money;
use App\Support\Name;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/*
 * One investment: what it is worth, what it has returned (profit, % and a
 * year, each split into cash flow and appreciation) with the lines under
 * it, and the forms that add to it: a valuation, money in or out, linking
 * a bank transaction, commitments. Then its ma'aser, the loans on it and
 * its details.
 */
new class extends Component {
    public Investment $investment;

    // A valuation, new or being changed.
    public ?int $valuation_id = null;

    public string $valuation_date = '';

    public string $valuation_value = '';

    public $valuation_category_id = null;

    public string $valuation_notes = '';

    // Money in or out through an account.
    public string $role = 'capital_in';

    public $account_id = null;

    public string $money_date = '';

    public string $money_amount = '';

    public string $money_payee = '';

    public $money_category_id = null;

    public $money_commitment_id = null;

    // Linking a transaction already here.
    public $link_entry_id = null;

    public string $link_role = 'capital_in';

    public $link_category_id = null;

    // A commitment.
    public string $commitment_amount = '';

    public string $commitment_due = '';

    public string $commitment_description = '';

    // Details.
    public string $name = '';

    public $envelope_id = null;

    public string $currency = '';

    public string $standing = '';

    public string $sold_on = '';

    public string $notes = '';

    /** @var list<int|string> */
    public array $group_ids = [];

    public string $opening = '';

    public string $opening_date = '';

    public ?string $said = null;

    public function mount(Investment $investment): void
    {
        $this->investment = $investment;
        $today = now(config('finances.timezone'))->toDateString();
        $this->valuation_date = $today;
        $this->money_date = $today;
        $this->account_id = Account::query()->where('currency', $investment->currency)->orderBy('name')->value('id');
        $this->fillDetails();
    }

    private function fillDetails(): void
    {
        $investment = $this->investment->refresh();
        $this->name = $investment->name;
        $this->envelope_id = $investment->envelope_id;
        $this->currency = $investment->currency->value;
        $this->standing = $investment->standing->value;
        $this->sold_on = $investment->sold_on?->toDateString() ?? '';
        $this->notes = (string) $investment->notes;
        $this->group_ids = $investment->groups()->pluck('investment_groups.id')->all();
        $opening = Ledger::holdingOpening($investment);
        $this->opening = $opening ? Money::input((int) $opening->postings->sum('amount')) : '';
        $this->opening_date = $opening?->date->toDateString() ?? now(config('finances.timezone'))->toDateString();
    }

    #[On('ledger-changed')]
    public function refresh(): void {}

    /**
     * Every form's rules; each action validates its own fields.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'valuation_date' => ['required', 'date'],
            'valuation_value' => ['required', $this->amountRule('Type what it is worth, zero or more, such as 412,000.', zero: true)],
            'valuation_category_id' => ['nullable', Rule::exists('categories', 'id')->where('kind', CategoryKind::Income)],
            'valuation_notes' => ['nullable', 'string', 'max:5000'],
            'role' => ['required', Rule::enum(InvestmentRole::class)],
            'account_id' => ['required', 'exists:accounts,id'],
            'money_date' => ['required', 'date'],
            'money_amount' => ['required', $this->amountRule('Type the amount, above zero, such as 25,000.')],
            'money_payee' => ['nullable', 'string', 'max:255'],
            'money_category_id' => ['nullable', 'exists:categories,id'],
            'money_commitment_id' => ['nullable', Rule::exists('commitments', 'id')->where('investment_id', $this->investment->id)],
            'link_entry_id' => ['required', 'exists:entries,id'],
            'link_role' => ['required', Rule::enum(InvestmentRole::class)],
            'link_category_id' => ['nullable', 'exists:categories,id'],
            'commitment_amount' => ['required', $this->amountRule('Type the amount promised, above zero, such as 25,000.')],
            'commitment_due' => ['nullable', 'date'],
            'commitment_description' => ['nullable', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:100', new UniqueName('investments', 'There is already an investment by that name. Pick another.', $this->investment->id)],
            'envelope_id' => ['required', 'exists:envelopes,id'],
            'currency' => ['required', Rule::enum(Currency::class)],
            'standing' => ['required', Rule::enum(Standing::class)],
            'sold_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'group_ids' => ['array'],
            'group_ids.*' => ['integer', 'exists:investment_groups,id'],
            'opening' => ['nullable', 'string', function ($attribute, $value, $fail) {
                $cents = Money::parse($value);
                if ($value !== '' && ($cents === null || $cents < 0)) {
                    $fail('Type the value it started at, such as 412,000.00, or leave it blank.');
                }
            }],
            'opening_date' => ['required', 'date'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'valuation_date.required' => 'Give the date it was worth that.',
            'valuation_date.date' => 'Give the date as a date, such as 2026-12-01.',
            'valuation_value.required' => 'Type what it is worth, such as 412,000.',
            'valuation_category_id.exists' => 'That category is gone. Pick another.',
            'valuation_notes.max' => 'Keep the notes to 5,000 characters.',
            'role.enum' => 'Pick what the money is to the investment.',
            'account_id.required' => 'Pick the account the money went through.',
            'account_id.exists' => 'That account is gone. Pick another.',
            'money_date.required' => 'Give the date of the payment.',
            'money_date.date' => 'Give the date as a date, such as 2026-12-01.',
            'money_amount.required' => 'Type the amount, such as 25,000.',
            'money_payee.max' => 'Keep the description to 255 characters.',
            'money_category_id.exists' => 'That category is gone. Pick another.',
            'money_commitment_id.exists' => 'That commitment is gone. Pick another, or none.',
            'link_entry_id.required' => 'Pick the transaction to link.',
            'link_entry_id.exists' => 'That transaction is gone. Pick another.',
            'link_role.enum' => 'Pick what the transaction is to the investment.',
            'link_category_id.exists' => 'That category is gone. Pick another.',
            'commitment_amount.required' => 'Type the amount promised, such as 25,000.',
            'commitment_due.date' => 'Give the due date as a date, such as 2027-03-01, or leave it blank.',
            'commitment_description.max' => 'Keep the description to 255 characters.',
            'name.required' => 'Name the investment.',
            'name.max' => 'Keep the name to 100 characters.',
            'envelope_id.required' => 'Pick the envelope it belongs to.',
            'envelope_id.exists' => 'That envelope is gone. Pick another.',
            'currency.enum' => 'Pick CAD or USD.',
            'standing.enum' => 'Pick Confirmed or Provisional.',
            'sold_on.date' => 'Give the sale date as a date, such as 2026-12-01, or leave it blank.',
            'notes.max' => 'Keep the notes to 5,000 characters.',
            'group_ids.*' => 'That group is gone. Reload the page.',
            'opening_date.required' => 'Give the date it stood at that value.',
            'opening_date.date' => 'Give the date as a date, such as 2026-12-01.',
        ];
    }

    /** An amount rule: above zero, or zero too when $zero. */
    private function amountRule(string $say, bool $zero = false): Closure
    {
        return function ($attribute, $value, $fail) use ($say, $zero) {
            $cents = Money::parse($value);
            if ($cents === null || $cents < 0 || (! $zero && $cents === 0)) {
                $fail($say);
            }
        };
    }

    public function saveValuation(): void
    {
        $this->said = null;
        $this->validate(array_intersect_key($this->rules(), array_flip(['valuation_date', 'valuation_value', 'valuation_category_id', 'valuation_notes'])));

        $existing = $this->valuation_id ? Entry::query()->where('investment_id', $this->investment->id)->find($this->valuation_id) : null;
        try {
            Ledger::value($this->investment, Carbon::parse($this->valuation_date), Money::parse($this->valuation_value),
                $this->valuation_category_id ? (int) $this->valuation_category_id : null, trim($this->valuation_notes) ?: null, $existing);
        } catch (InvalidArgumentException $error) {
            $this->addError('valuation_value', $error->getMessage());

            return;
        }

        $this->said = $existing ? 'Valuation saved.' : 'Valued at '.Money::format(Money::parse($this->valuation_value)).' '.$this->investment->currency->value.'.';
        $this->reset('valuation_id', 'valuation_value', 'valuation_notes');
        $this->dispatch('ledger-changed');
    }

    public function editValuation(int $id): void
    {
        $entry = Entry::query()->where('investment_id', $this->investment->id)->where('kind', EntryKind::Revaluation)->where('payee', '!=', Ledger::SOLD)->with('postings')->find($id);
        if (! $entry) {
            return;
        }
        $this->valuation_id = $entry->id;
        $this->valuation_date = $entry->date->toDateString();
        $this->valuation_value = Money::input((int) $entry->valuation);
        $this->valuation_category_id = $entry->postings->first()?->category_id;
        $this->valuation_notes = (string) $entry->notes;
    }

    public function cancelValuation(): void
    {
        $this->reset('valuation_id', 'valuation_value', 'valuation_notes', 'valuation_category_id');
    }

    public function deleteValuation(int $id): void
    {
        $entry = Entry::query()->where('investment_id', $this->investment->id)->where('kind', EntryKind::Revaluation)->where('payee', '!=', Ledger::SOLD)->find($id);
        if ($entry) {
            Ledger::deleteValuation($entry);
            $this->said = 'Valuation deleted.';
            $this->cancelValuation();
            $this->dispatch('ledger-changed');
        }
    }

    public function recordMoney(): void
    {
        $this->said = null;
        $this->validate(array_intersect_key($this->rules(), array_flip(['role', 'account_id', 'money_date', 'money_amount', 'money_payee', 'money_category_id', 'money_commitment_id'])));

        $role = InvestmentRole::from($this->role);
        $commitment = $role === InvestmentRole::CapitalIn && $this->money_commitment_id ? Commitment::find($this->money_commitment_id) : null;
        try {
            $entry = Ledger::recordInvestmentMoney($this->investment, Account::findOrFail($this->account_id), Carbon::parse($this->money_date), $role,
                Money::parse($this->money_amount), trim($this->money_payee) ?: null, $this->money_category_id ? (int) $this->money_category_id : null, null, $commitment);
        } catch (InvalidArgumentException $error) {
            $this->addError('account_id', $error->getMessage());

            return;
        }

        $this->said = $role->getLabel().' of '.Money::format(abs($entry->realAmount())).' '.$this->investment->currency->value.' recorded.';
        $this->reset('money_amount', 'money_payee', 'money_commitment_id');
        $this->dispatch('ledger-changed');
    }

    public function link(): void
    {
        $this->said = null;
        $this->validate(array_intersect_key($this->rules(), array_flip(['link_entry_id', 'link_role', 'link_category_id'])));

        try {
            Ledger::linkInvestment(Entry::findOrFail($this->link_entry_id), $this->investment, InvestmentRole::from($this->link_role),
                $this->link_category_id ? (int) $this->link_category_id : null);
        } catch (InvalidArgumentException $error) {
            $this->addError('link_entry_id', $error->getMessage());

            return;
        }

        $this->said = 'Linked. Its money now lands in '.$this->investment->envelope->name.'.';
        $this->reset('link_entry_id', 'link_category_id');
        $this->dispatch('ledger-changed');
    }

    public function unlink(int $id): void
    {
        $entry = Entry::query()->where('investment_id', $this->investment->id)->find($id);
        if (! $entry) {
            return;
        }
        try {
            Ledger::unlink($entry);
        } catch (InvalidArgumentException $error) {
            $this->addError('lines', $error->getMessage());

            return;
        }
        $this->said = 'Unlinked. The transaction stays where its money was placed.';
        $this->dispatch('ledger-changed');
    }

    public function addCommitment(): void
    {
        $this->said = null;
        $this->validate(array_intersect_key($this->rules(), array_flip(['commitment_amount', 'commitment_due', 'commitment_description'])));

        Commitment::create([
            'investment_id' => $this->investment->id,
            'amount' => Money::parse($this->commitment_amount),
            'due_on' => $this->commitment_due ?: null,
            'description' => trim($this->commitment_description) ?: null,
        ]);

        $this->reset('commitment_amount', 'commitment_due', 'commitment_description');
        $this->dispatch('ledger-changed');
    }

    public function settleCommitment(int $id): void
    {
        $this->investment->commitments()->whereKey($id)->whereNull('entry_id')->update(['settled_on' => now(config('finances.timezone'))->toDateString()]);
        $this->dispatch('ledger-changed');
    }

    public function reopenCommitment(int $id): void
    {
        $this->investment->commitments()->whereKey($id)->update(['settled_on' => null, 'entry_id' => null]);
        $this->dispatch('ledger-changed');
    }

    public function deleteCommitment(int $id): void
    {
        $this->investment->commitments()->whereKey($id)->delete();
        $this->dispatch('ledger-changed');
    }

    public function saveDetails(): void
    {
        $this->said = null;
        $this->name = Name::clean($this->name);
        $this->validate(array_intersect_key($this->rules(), array_flip(['name', 'envelope_id', 'currency', 'standing', 'sold_on', 'notes', 'group_ids', 'group_ids.*', 'opening', 'opening_date'])));

        $investment = $this->investment;
        $currency = Currency::from($this->currency);
        $onlyOpening = ! $investment->entries()->where('kind', '!=', EntryKind::Opening)->exists();
        if ($currency !== $investment->currency && (! $onlyOpening || $investment->loans()->exists())) {
            $this->addError('currency', 'Money has moved through it in '.$investment->currency->value.', so its currency stays. Make a new investment for the other currency.');

            return;
        }

        DB::transaction(function () use ($investment, $currency) {
            if ($currency !== $investment->currency) {
                // Only the opening exists: it goes and comes back in the new currency.
                Ledger::setHoldingOpening($investment, 0, Carbon::parse($this->opening_date));
            }
            $investment->update([
                'name' => $this->name,
                'currency' => $currency,
                'standing' => $this->standing,
                'notes' => trim($this->notes) ?: null,
            ]);
            if ((int) $this->envelope_id !== $investment->envelope_id) {
                Ledger::moveInvestment($investment, Envelope::findOrFail($this->envelope_id));
            }
            $investment->groups()->sync(array_map('intval', $this->group_ids));
            Ledger::setHoldingOpening($investment, Money::parse($this->opening) ?? 0, Carbon::parse($this->opening_date));
            // Sold: what is left of its value goes to nothing at the sale.
            Ledger::markSold($investment, $this->sold_on ? Carbon::parse($this->sold_on) : null);
        });

        $this->said = 'Saved.';
        $this->fillDetails();
        $this->dispatch('ledger-changed');
    }

    public function deleteInvestment(): void
    {
        try {
            Ledger::deleteHolding($this->investment);
        } catch (InvalidArgumentException $error) {
            $this->addError('delete', $error->getMessage());

            return;
        }

        $this->dispatch('ledger-changed');
        $this->redirectRoute('investments', navigate: true);
    }

    public function rendering($view): void
    {
        $view->title($this->investment->name.' · Finances');
    }

    public function with(): array
    {
        $investment = $this->investment->load(['envelope', 'groups', 'loans']);
        $returns = Investments::returns($investment);
        $value = Investments::value($investment);
        $currency = $investment->currency;
        $cash = Balances::envelope($investment->envelope_id, $currency);
        $promised = Investments::promised()[$investment->envelope_id][$currency->value] ?? 0;
        $categories = Category::query()->with('parent')->get()->sortBy(fn (Category $c) => $c->fullName());

        return [
            'returns' => $returns,
            'value' => $value,
            'equity' => $investment->loans->isNotEmpty() ? Investments::equity($investment, $value) : null,
            'loanBalances' => Loans::balances(),
            'cash' => $cash,
            'promised' => $promised,
            'commitments' => $investment->commitments()->with('entry')->get(),
            'maaser' => Investments::maaser($investment),
            'accounts' => Account::query()->where('currency', $currency)->orderBy('name')->get(),
            'envelopes' => Envelope::query()->orderBy('name')->get(),
            'groups' => InvestmentGroup::query()->orderBy('name')->get(),
            'incomeCategories' => $categories->where('kind', CategoryKind::Income),
            'categories' => $categories,
            'linkable' => Entry::query()
                ->whereIn('kind', [EntryKind::Transaction, EntryKind::Correction])
                ->whereNull('combined_id')->whereNull('investment_id')->whereNull('loan_id')
                ->whereHas('postings', fn ($q) => $q->whereNotNull('account_id')->where('currency', $currency))
                ->with('postings.account')
                ->orderByDesc('date')->orderByDesc('id')
                ->limit(60)
                ->get(),
            'roles' => InvestmentRole::cases(),
        ];
    }
}; ?>

<div class="grid grid-cols-1 gap-8">
    <header>
        <p class="flex justify-between gap-3 text-xs text-slate"><a href="{{ route('investments') }}" class="hover:text-ink" wire:navigate>Investments</a><a href="{{ route('todos', ['investment' => $investment->id]) }}" class="hover:text-ink" wire:navigate>Add a to-do</a></p>
        <h1 class="mt-1">{{ $investment->name }}</h1>
        <p class="mt-1 text-sm text-slate">
            In <a href="{{ route('envelopes.show', $investment->envelope) }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>{{ $investment->envelope->name }}</a>
            · {{ $investment->currency->getLabel() }}
            @foreach ($investment->groups as $g) · <a href="{{ route('investments', ['group' => $g->id]) }}" class="hover:text-ink" wire:navigate>{{ $g->name }}</a>@endforeach
            @if ($returns['sold']) · Sold {{ $investment->sold_on->format('M j, Y') }}@endif
            @if ($investment->standing === \App\Enums\Standing::Provisional) · <span class="text-flag">Provisional</span>@endif
        </p>
    </header>

    @if ($said)
        <p class="-mt-4 text-sm text-ok" role="status">✓ {{ $said }}</p>
    @endif

    <section aria-label="Summary" class="grid grid-cols-2 gap-3 desk:grid-cols-4">
        @foreach ([
            [$returns['sold'] ? 'Put in' : 'Value', $returns['sold'] ? $returns['putIn'] : $value, true],
            ['Profit', $returns['profit'], true],
            ['Total return', \App\Support\Investments::percent($returns['totalPct'], true), false],
            ['A year', \App\Support\Investments::percent($returns['xirr']), false],
        ] as [$label, $figure, $isMoney])
            <div class="min-w-0 rounded-md border border-rule bg-surface px-4 py-3">
                <p class="text-xs font-medium text-slate">{{ $label }}</p>
                <p class="mt-1">
                    @if ($isMoney)
                        <x-money :cents="$figure" :currency="$investment->currency" class="desk:text-heading!" />
                    @else
                        <span @class(['figure desk:text-heading!', 'text-alert' => str_starts_with($figure, '−'), 'text-slate-soft' => $figure === '–'])>{{ $figure }}</span>
                    @endif
                </p>
            </div>
        @endforeach
    </section>

    @if ($equity || $promised > 0)
        <section aria-label="Equity and promised" class="-mt-5 grid gap-x-6 gap-y-1 text-sm text-slate sm:grid-flow-col sm:justify-start">
            @if ($equity)
                <p class="flex flex-wrap gap-x-1.5"><span>Loans on it owe <x-money :cents="$equity['owed']" :currency="$investment->currency" :tone="false" class="text-ink" /></span><span>· equity <x-money :cents="$equity['equity']" :currency="$investment->currency" class="text-ink" /></span></p>
            @endif
            @if ($promised > 0)
                <p class="flex flex-wrap gap-x-1.5"><span>{{ $investment->envelope->name }} has <x-money :cents="$promised" :currency="$investment->currency" :tone="false" class="text-ink" /> promised</span><span>· available <x-money :cents="$cash - $promised" :currency="$investment->currency" class="text-ink" /></span></p>
            @endif
        </section>
    @endif

    <section aria-labelledby="return-heading">
        <h2 id="return-heading" class="mb-2.5">{{ $returns['sold'] ? 'At sale' : 'So far' }} <span class="ml-1 text-sm font-normal text-slate-soft">to {{ $returns['asOf']->format('M j, Y') }}</span></h2>
        <div class="overflow-hidden rounded-md border border-rule bg-surface">
            <table class="w-full">
                <thead>
                    <tr class="border-b border-rule text-xs text-slate">
                        <th scope="col" class="px-3.5 py-2 text-left font-medium"></th>
                        <th scope="col" class="px-3.5 py-2 text-right font-medium">Profit {{ $investment->currency->value }}</th>
                        <th scope="col" class="hidden px-3.5 py-2 text-right font-medium desk:table-cell">Of put in</th>
                        <th scope="col" class="whitespace-nowrap px-3.5 py-2 text-right font-medium">A year</th>
                    </tr>
                </thead>
                <tbody>
                    <tr class="border-b border-rule">
                        <td class="px-3.5 py-2">Cash flow<span class="block text-xs text-slate">Income <x-money :cents="$returns['income']" :tone="false" /> less expenses <x-money :cents="$returns['expenses']" :tone="false" /></span></td>
                        <td class="px-3.5 py-2 text-right"><x-money :cents="$returns['cashFlow']" /></td>
                        <td class="figure hidden px-3.5 py-2 text-right desk:table-cell">{{ \App\Support\Investments::percent($returns['cashFlowPct'], true) }}</td>
                        <td class="figure px-3.5 py-2 text-right">{{ \App\Support\Investments::percent($returns['cashFlowXirr']) }}</td>
                    </tr>
                    <tr class="border-b border-rule">
                        <td class="px-3.5 py-2">Appreciation<span class="block text-xs text-slate">{{ $returns['sold'] ? 'Worth' : 'Worth now' }} <x-money :cents="$returns['value']" :tone="false" /> plus returned <x-money :cents="$returns['returned']" :tone="false" /> less put in <x-money :cents="$returns['putIn']" :tone="false" /></span></td>
                        <td class="px-3.5 py-2 text-right"><x-money :cents="$returns['appreciation']" /></td>
                        <td class="figure hidden px-3.5 py-2 text-right desk:table-cell">{{ \App\Support\Investments::percent($returns['appreciationPct'], true) }}</td>
                        <td class="figure px-3.5 py-2 text-right">{{ \App\Support\Investments::percent($returns['appreciationXirr']) }}</td>
                    </tr>
                </tbody>
                <tfoot>
                    <tr class="border-t border-rule-strong bg-surface-2 font-medium">
                        <td class="px-3.5 py-2">Total</td>
                        <td class="px-3.5 py-2 text-right"><x-money :cents="$returns['profit']" /></td>
                        <td class="figure hidden px-3.5 py-2 text-right desk:table-cell">{{ \App\Support\Investments::percent($returns['totalPct'], true) }}</td>
                        <td class="figure px-3.5 py-2 text-right">{{ \App\Support\Investments::percent($returns['xirr']) }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <p class="mt-2 text-xs text-slate">Put in is the starting value and capital in. A year is the annualized return (XIRR){{ $returns['sold'] ? '' : ', as if it were sold today at its latest value' }}.</p>
    </section>

    <section aria-labelledby="lines-heading">
        <h2 id="lines-heading" class="mb-2.5">Lines <span class="ml-1 text-sm font-normal text-slate-soft">{{ $returns['lines']->count() }}</span></h2>
        @error('lines')
            <p class="mb-2 text-sm text-alert" role="alert">{{ $message }}</p>
        @enderror
        @if ($returns['lines']->isEmpty())
            <p class="rounded-md border border-rule bg-surface px-3.5 py-2.5 text-slate">Nothing yet. Record the money you put in below, or link a bank transaction, then value it from time to time.</p>
        @else
            <div class="overflow-hidden rounded-md border border-rule bg-surface">
                <table class="w-full">
                    <thead>
                        <tr class="border-b border-rule text-xs text-slate">
                            <th scope="col" class="hidden px-3.5 py-2 text-left font-medium desk:table-cell">Date</th>
                            <th scope="col" class="px-3.5 py-2 text-left font-medium">Line</th>
                            <th scope="col" class="px-3.5 py-2 text-right font-medium">{{ $investment->currency->value }}</th>
                            <th scope="col" class="px-3.5 py-2"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($returns['lines'] as $line)
                            @php($entry = $line['entry'])
                            <tr class="border-b border-rule last:border-b-0 hover:bg-surface-2" wire:key="line-{{ $entry->id }}">
                                <td class="figure hidden whitespace-nowrap px-3.5 py-2 text-slate desk:table-cell">{{ $entry->date->format('M j, Y') }}</td>
                                <td class="px-3.5 py-2">
                                    @if ($entry->kind->isPlacedLikeATransaction())
                                        <a href="{{ $entry->url() }}" class="hover:underline" wire:navigate>{{ $entry->payee ?? 'No payee' }}</a>
                                    @else
                                        {{ $entry->kind === \App\Enums\EntryKind::Revaluation ? $entry->payee : 'Opening value' }}
                                    @endif
                                    <span class="block text-xs text-slate"><span class="desk:hidden">{{ $entry->date->format('M j, Y') }} · </span>{{ $line['what'] }}@if ($entry->notes) · {{ \Illuminate\Support\Str::limit($entry->notes, 60) }}@endif</span>
                                </td>
                                <td class="px-3.5 py-2 text-right"><x-money :cents="$line['amount']" :tone="false" /></td>
                                <td class="px-3.5 py-2 text-right text-sm"><div class="flex flex-col items-end gap-1 desk:flex-row desk:justify-end desk:gap-3">
                                    @if ($entry->kind === \App\Enums\EntryKind::Revaluation && $entry->payee === \App\Support\Ledger::SOLD)
                                        <span class="text-xs text-slate">Clear Sold on to undo</span>
                                    @elseif ($entry->kind === \App\Enums\EntryKind::Revaluation)
                                        <button type="button" wire:click="editValuation({{ $entry->id }})" class="text-slate underline underline-offset-2 hover:text-ink">Change</button>
                                        <button type="button" wire:click="deleteValuation({{ $entry->id }})" wire:confirm="Delete this valuation? Ma'aser set aside for it goes too." class="text-slate underline underline-offset-2 hover:text-ink">Delete</button>
                                    @elseif ($entry->kind->isPlacedLikeATransaction())
                                        <button type="button" wire:click="unlink({{ $entry->id }})" wire:confirm="Unlink this from {{ $investment->name }}? The transaction stays." class="text-slate underline underline-offset-2 hover:text-ink">Unlink</button>
                                    @endif
                                </div></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <div class="grid grid-cols-1 gap-4 desk:grid-cols-2">
        <section aria-labelledby="value-heading" class="rounded-md border border-rule bg-surface p-4">
            <h2 id="value-heading" class="mb-1">{{ $valuation_id ? 'Change the valuation' : 'Value it' }}</h2>
            <p class="mb-4 text-sm text-slate">What it is worth on a day. The change since the value before is income or loss in {{ $investment->envelope->name }}'s Assets.</p>
            <form wire:submit="saveValuation" class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="valuation_value" label="Worth" placeholder="412,000.00" inputmode="decimal" autocomplete="off" class:input="font-mono" />
                <flux:input wire:model="valuation_date" type="date" label="On" />
                <flux:select wire:model="valuation_category_id" label="Counts toward ma'aser as" class="sm:col-span-2">
                    <option value="">Doesn't count</option>
                    @foreach ($incomeCategories as $category)
                        <option value="{{ $category->id }}">{{ $category->fullName() }}</option>
                    @endforeach
                </flux:select>
                <flux:input wire:model="valuation_notes" label="Notes" placeholder="Appraisal, broker statement…" autocomplete="off" class="sm:col-span-2" />
                <div class="flex gap-2 sm:col-span-2">
                    <flux:button variant="primary" type="submit">{{ $valuation_id ? 'Save valuation' : 'Record valuation' }}</flux:button>
                    @if ($valuation_id)
                        <flux:button variant="ghost" wire:click="cancelValuation">Cancel</flux:button>
                    @endif
                </div>
            </form>
        </section>

        <section aria-labelledby="money-heading" class="rounded-md border border-rule bg-surface p-4">
            <h2 id="money-heading" class="mb-1">Money in or out</h2>
            <p class="mb-4 text-sm text-slate">Through one of your {{ $investment->currency->value }} accounts. Cash lands in or leaves {{ $investment->envelope->name }}.</p>
            @if ($accounts->isEmpty())
                <p class="text-slate">No account is kept in {{ $investment->currency->value }}. <a href="{{ route('accounts') }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>Add one</a>, or link a transaction below.</p>
            @else
                <form wire:submit="recordMoney" class="grid gap-4 sm:grid-cols-2">
                    <flux:select wire:model.live="role" label="It is">
                        @foreach ($roles as $case)
                            <option value="{{ $case->value }}">{{ $case->getLabel() }}</option>
                        @endforeach
                    </flux:select>
                    <flux:select wire:model="account_id" label="{{ in_array($role, ['capital_in', 'expense']) ? 'Out of' : 'Into' }}">
                        @foreach ($accounts as $account)
                            <option value="{{ $account->id }}">{{ $account->name }}</option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model="money_amount" label="Amount" placeholder="25,000.00" inputmode="decimal" autocomplete="off" class:input="font-mono" />
                    <flux:input wire:model="money_date" type="date" label="Date" />
                    <flux:input wire:model="money_payee" label="Description" placeholder="{{ $investment->name }}" autocomplete="off" />
                    <flux:select wire:model="money_category_id" label="Category">
                        <option value="">None</option>
                        @foreach ($categories->where('kind', in_array($role, ['income', 'capital_returned']) ? \App\Enums\CategoryKind::Income : \App\Enums\CategoryKind::Expense) as $category)
                            <option value="{{ $category->id }}">{{ $category->fullName() }}</option>
                        @endforeach
                    </flux:select>
                    @if ($role === 'capital_in' && $commitments->contains(fn ($c) => $c->isPromised()))
                        <flux:select wire:model="money_commitment_id" label="Pays the commitment" class="sm:col-span-2">
                            <option value="">None</option>
                            @foreach ($commitments->filter(fn ($c) => $c->isPromised()) as $commitment)
                                <option value="{{ $commitment->id }}">{{ $commitment->description ?? 'Commitment' }} · {{ \App\Support\Money::format($commitment->amount) }}{{ $commitment->due_on ? ' · due '.$commitment->due_on->format('M j, Y') : '' }}</option>
                            @endforeach
                        </flux:select>
                    @endif
                    <div class="sm:col-span-2">
                        <flux:button variant="primary" type="submit">Record</flux:button>
                    </div>
                </form>
            @endif
        </section>
    </div>

    <section aria-labelledby="link-heading" class="rounded-md border border-rule bg-surface p-4">
        <h2 id="link-heading" class="mb-1">Link a transaction</h2>
        <p class="mb-4 text-sm text-slate">One that came from the bank or a file. Its money moves to {{ $investment->envelope->name }}.</p>
        @if ($linkable->isEmpty())
            <p class="text-slate">No {{ $investment->currency->value }} transaction is free to link.</p>
        @else
            <form wire:submit="link" class="grid grid-cols-1 gap-4 desk:grid-cols-[2fr_1fr_1fr_auto] desk:items-end">
                <flux:select wire:model="link_entry_id" label="Transaction">
                    <option value="">Pick one…</option>
                    @foreach ($linkable as $candidate)
                        @php($side = $candidate->postings->firstWhere('account_id', '!=', null))
                        <option value="{{ $candidate->id }}">{{ $candidate->date->format('M j') }} · {{ $candidate->payee ?? 'No payee' }} · {{ \App\Support\Money::format($side->amount) }} · {{ $side->account->name }}</option>
                    @endforeach
                </flux:select>
                <flux:select wire:model="link_role" label="It is">
                    @foreach ($roles as $case)
                        <option value="{{ $case->value }}">{{ $case->getLabel() }}</option>
                    @endforeach
                </flux:select>
                <flux:select wire:model="link_category_id" label="Category">
                    <option value="">As it is</option>
                    @foreach ($categories as $category)
                        <option value="{{ $category->id }}">{{ $category->fullName() }}</option>
                    @endforeach
                </flux:select>
                <flux:button variant="primary" type="submit">Link</flux:button>
            </form>
        @endif
    </section>

    <section aria-labelledby="commitments-heading">
        <h2 id="commitments-heading" class="mb-2.5">Commitments <span class="ml-1 text-sm font-normal text-slate-soft">{{ $commitments->filter(fn ($c) => $c->isPromised())->count() }} promised</span></h2>
        <div class="overflow-hidden rounded-md border border-rule bg-surface">
            @if ($commitments->isNotEmpty())
                <table class="w-full">
                    <thead>
                        <tr class="border-b border-rule text-xs text-slate">
                            <th scope="col" class="hidden px-3.5 py-2 text-left font-medium desk:table-cell">Due</th>
                            <th scope="col" class="px-3.5 py-2 text-left font-medium">For</th>
                            <th scope="col" class="px-3.5 py-2 text-right font-medium">{{ $investment->currency->value }}</th>
                            <th scope="col" class="px-3.5 py-2"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($commitments as $commitment)
                            <tr class="border-b border-rule hover:bg-surface-2" wire:key="commitment-{{ $commitment->id }}">
                                <td class="figure hidden whitespace-nowrap px-3.5 py-2 text-slate desk:table-cell">{{ $commitment->due_on?->format('M j, Y') ?? '–' }}</td>
                                <td class="px-3.5 py-2">
                                    {{ $commitment->description ?? 'Commitment' }}
                                    <span class="block text-xs text-slate">
                                        @if ($commitment->due_on)<span class="desk:hidden">Due {{ $commitment->due_on->format('M j, Y') }} · </span>@endif
                                        @if ($commitment->entry)
                                            Paid by <a href="{{ $commitment->entry->url() }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>{{ $commitment->entry->payee ?? 'a payment' }}</a> on {{ $commitment->entry->date->format('M j, Y') }}
                                        @elseif ($commitment->settled_on)
                                            Marked settled {{ $commitment->settled_on->format('M j, Y') }}
                                        @else
                                            Promised
                                        @endif
                                    </span>
                                </td>
                                <td class="px-3.5 py-2 text-right"><x-money :cents="$commitment->amount" :tone="false" :class="$commitment->isPromised() ? '' : 'text-slate'" /></td>
                                <td class="px-3.5 py-2 text-right text-sm"><div class="flex flex-col items-end gap-1 desk:flex-row desk:justify-end desk:gap-3">
                                    @if ($commitment->isPromised())
                                        <button type="button" wire:click="settleCommitment({{ $commitment->id }})" class="text-slate underline underline-offset-2 hover:text-ink">Settled</button>
                                    @else
                                        <button type="button" wire:click="reopenCommitment({{ $commitment->id }})" class="text-slate underline underline-offset-2 hover:text-ink">Promised again</button>
                                    @endif
                                    <button type="button" wire:click="deleteCommitment({{ $commitment->id }})" wire:confirm="Remove this commitment?" class="text-slate underline underline-offset-2 hover:text-ink">Remove</button>
                                </div></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
            <form wire:submit="addCommitment" class="grid gap-4 p-4 sm:grid-cols-[1fr_1fr_2fr_auto] sm:items-end">
                <flux:input wire:model="commitment_amount" label="Promised" placeholder="25,000.00" inputmode="decimal" autocomplete="off" class:input="font-mono" />
                <flux:input wire:model="commitment_due" type="date" label="Due" />
                <flux:input wire:model="commitment_description" label="For" placeholder="Second deposit" autocomplete="off" />
                <flux:button type="submit">Add</flux:button>
            </form>
        </div>
        <p class="mt-2 text-xs text-slate">A promised payment is held back from what {{ $investment->envelope->name }} has available until a payment is tied to it or you mark it settled.</p>
    </section>

    <section aria-labelledby="maaser-heading">
        <h2 id="maaser-heading" class="mb-2.5">Ma'aser</h2>
        @if ($maaser['rows']->isEmpty())
            <p class="rounded-md border border-rule bg-surface px-3.5 py-2.5 text-slate">No earnings count toward ma'aser yet. Income with an income category counts, and so does a valuation you give one.</p>
        @else
            <div class="overflow-hidden rounded-md border border-rule bg-surface">
                <table class="w-full">
                    <thead>
                        <tr class="border-b border-rule text-xs text-slate">
                            <th scope="col" class="px-3.5 py-2 text-left font-medium">Earnings</th>
                            <th scope="col" class="hidden px-3.5 py-2 text-right font-medium desk:table-cell">Income</th>
                            <th scope="col" class="px-3.5 py-2 text-right font-medium">Due</th>
                            <th scope="col" class="hidden px-3.5 py-2 text-right font-medium desk:table-cell">Taken</th>
                            <th scope="col" class="px-3.5 py-2 text-right font-medium">To take</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($maaser['rows'] as $row)
                            <tr class="border-b border-rule last:border-b-0 hover:bg-surface-2" wire:key="maaser-{{ $row['entry']->id }}">
                                <td class="px-3.5 py-2"><a href="{{ route('maaser.show', $row['entry']) }}" class="hover:underline" wire:navigate>{{ $row['entry']->payee ?? 'Income' }}</a><span class="figure block text-xs text-slate">{{ $row['entry']->date->format('M j, Y') }}</span></td>
                                <td class="hidden px-3.5 py-2 text-right desk:table-cell"><x-money :cents="$row['income']" :tone="false" /></td>
                                <td class="px-3.5 py-2 text-right"><x-money :cents="$row['due']" :tone="false" /></td>
                                <td class="hidden px-3.5 py-2 text-right desk:table-cell"><x-money :cents="$row['taken']" :tone="false" /></td>
                                <td @class(['px-3.5 py-2 text-right', 'text-flag' => $row['left'] > 0])><x-money :cents="max(0, $row['left'])" :tone="false" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr class="border-t border-rule-strong bg-surface-2 font-medium">
                            <td class="px-3.5 py-2">In all <span class="text-xs font-normal text-slate">{{ $investment->currency->value }}</span></td>
                            <td class="hidden px-3.5 py-2 text-right desk:table-cell"><x-money :cents="$maaser['income']" :tone="false" /></td>
                            <td class="px-3.5 py-2 text-right"><x-money :cents="$maaser['due']" :tone="false" /></td>
                            <td class="hidden px-3.5 py-2 text-right desk:table-cell"><x-money :cents="$maaser['taken']" :tone="false" /></td>
                            <td @class(['px-3.5 py-2 text-right', 'text-flag' => $maaser['left'] > 0])><x-money :cents="$maaser['left']" :tone="false" /></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        @endif
    </section>

    <section aria-labelledby="loans-heading">
        <div class="mb-2.5 flex flex-wrap items-baseline justify-between gap-3">
            <h2 id="loans-heading">Loans on it <span class="ml-1 text-sm font-normal text-slate-soft">{{ $investment->loans->count() }}</span></h2>
            <a href="{{ route('loans', ['investment' => $investment->id]) }}" class="text-sm text-slate underline-offset-2 hover:text-ink hover:underline" wire:navigate>Add a mortgage or line of credit</a>
        </div>
        @if ($investment->loans->isEmpty())
            <p class="rounded-md border border-rule bg-surface px-3.5 py-2.5 text-slate">None. A mortgage or line of credit on it is a loan taken, linked here, so it shows equity.</p>
        @else
            <ul class="overflow-hidden rounded-md border border-rule bg-surface">
                @foreach ($investment->loans as $loan)
                    @php($balance = $loanBalances[$loan->id] ?? 0)
                    <li class="flex items-baseline justify-between gap-3 border-b border-rule px-3.5 py-2 last:border-b-0" wire:key="loan-{{ $loan->id }}">
                        <a href="{{ route('loans.show', $loan) }}" class="hover:underline" wire:navigate>{{ $loan->name }}</a>
                        <span class="text-right">@if ($balance === 0)<span class="text-xs text-slate">Closed</span>@else<span class="mr-1 text-xs text-slate">{{ $balance > 0 ? 'lent' : 'owed' }}</span><x-money :cents="abs($balance)" :currency="$loan->currency" :tone="false" />@endif</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <section aria-labelledby="details-heading" class="rounded-md border border-rule bg-surface p-4">
        <h2 id="details-heading" class="mb-4">Details</h2>
        <form wire:submit="saveDetails" class="grid gap-4 sm:grid-cols-2">
            <flux:input wire:model="name" label="Name" autocomplete="off" />
            <flux:select wire:model="envelope_id" label="Envelope">
                @foreach ($envelopes as $envelope)
                    <option value="{{ $envelope->id }}">{{ $envelope->name }}</option>
                @endforeach
            </flux:select>
            <flux:select wire:model="currency" label="Currency">
                @foreach (\App\Enums\Currency::cases() as $case)
                    <option value="{{ $case->value }}">{{ $case->getLabel() }}</option>
                @endforeach
            </flux:select>
            <flux:select wire:model="standing" label="Starting value is">
                @foreach (\App\Enums\Standing::cases() as $case)
                    <option value="{{ $case->value }}">{{ $case->getLabel() }}</option>
                @endforeach
            </flux:select>
            <flux:input wire:model="opening" label="Value it started at" placeholder="0.00" inputmode="decimal" autocomplete="off" class:input="font-mono" />
            <flux:input wire:model="opening_date" type="date" label="Stood at that value on" />
            <flux:input wire:model="sold_on" type="date" label="Sold on" description="Record the sale price as Capital returned first. Its value then goes to nothing on that day." />
            @if ($groups->isNotEmpty())
                <fieldset>
                    <legend class="mb-2 text-sm font-medium text-ink">Groups</legend>
                    <div class="flex flex-wrap gap-x-4 gap-y-2">
                        @foreach ($groups as $g)
                            <label class="inline-flex items-center gap-2 text-sm" wire:key="detail-group-{{ $g->id }}">
                                <input type="checkbox" wire:model="group_ids" value="{{ $g->id }}" class="rounded-sm border-rule-strong">
                                {{ $g->name }}
                            </label>
                        @endforeach
                    </div>
                </fieldset>
            @endif
            <flux:textarea wire:model="notes" rows="2" label="Notes" class="sm:col-span-2" />
            <div class="flex flex-wrap items-center gap-3 sm:col-span-2">
                <flux:button variant="primary" type="submit">Save</flux:button>
                <flux:button variant="ghost" class="ml-auto" wire:click="deleteInvestment" wire:confirm="Delete {{ $investment->name }}? Its valuations and commitments go with it.">Delete investment</flux:button>
            </div>
            @error('delete')
                <p class="text-sm text-alert sm:col-span-2" role="alert">{{ $message }}</p>
            @enderror
        </form>
    </section>
</div>
