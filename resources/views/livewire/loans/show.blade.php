<?php

use App\Enums\Bucket;
use App\Enums\CategoryKind;
use App\Enums\EntryKind;
use App\Enums\LoanDirection;
use App\Enums\Standing;
use App\Models\Account;
use App\Models\Category;
use App\Models\Entry;
use App\Models\Envelope;
use App\Models\Investment;
use App\Models\Loan;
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
 * One loan: what is still owed, every payment with the balance after it,
 * recording a payment (with any interest) or more lent or borrowed,
 * linking a bank transaction, and its details. It reads Closed at zero.
 */
new class extends Component {
    public Loan $loan;

    public string $kind = 'payment';

    public $account_id = null;

    public string $amount = '';

    public string $interest = '';

    public $interest_category_id = null;

    public string $date = '';

    public string $payee = '';

    public $link_entry_id = null;

    public string $link_interest = '';

    public $link_category_id = null;

    public string $name = '';

    public $envelope_id = null;

    public $investment_id = null;

    public string $standing = '';

    public string $notes = '';

    public string $opening = '';

    public string $opening_date = '';

    public ?string $said = null;

    public function mount(Loan $loan): void
    {
        $this->loan = $loan;
        $this->date = now(config('finances.timezone'))->toDateString();
        $this->account_id = Account::query()->where('currency', $loan->currency)->orderBy('name')->value('id');
        $this->fillDetails();
    }

    private function fillDetails(): void
    {
        $loan = $this->loan->refresh();
        $this->name = $loan->name;
        $this->envelope_id = $loan->envelope_id;
        $this->investment_id = $loan->investment_id;
        $this->standing = $loan->standing->value;
        $this->notes = (string) $loan->notes;
        $opening = Ledger::holdingOpening($loan);
        $this->opening = $opening ? Money::input(abs((int) $opening->postings->sum('amount'))) : '';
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
            'kind' => ['required', 'in:payment,more'],
            'account_id' => ['required', Rule::exists('accounts', 'id')->where('currency', $this->loan->currency)],
            'amount' => ['required', $this->amountRule('Type the amount above zero, such as 500.')],
            'interest' => ['nullable', $this->amountRule('Type the interest part as an amount, such as 40, or leave it blank.', zero: true)],
            'interest_category_id' => ['nullable', 'exists:categories,id'],
            'date' => ['required', 'date'],
            'payee' => ['nullable', 'string', 'max:255'],
            'link_entry_id' => ['required', 'exists:entries,id'],
            'link_interest' => ['nullable', $this->amountRule('Type the interest part as an amount, such as 40, or leave it blank.', zero: true)],
            'link_category_id' => ['nullable', 'exists:categories,id'],
            'name' => ['required', 'string', 'max:100'],
            'envelope_id' => ['required', 'exists:envelopes,id'],
            'investment_id' => ['nullable', Rule::exists('investments', 'id')->where('currency', $this->loan->currency)],
            'standing' => ['required', Rule::enum(Standing::class)],
            'notes' => ['nullable', 'string', 'max:5000'],
            'opening' => ['nullable', $this->amountRule('Type what was still owed, such as 186,400, or leave it blank.', zero: true)],
            'opening_date' => ['required', 'date'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'kind.in' => 'Pick a payment, or more lent or borrowed.',
            'account_id.required' => 'Pick the account the money went through.',
            'account_id.exists' => 'Pick an account in '.$this->loan->currency->value.'.',
            'amount.required' => 'Type the amount, such as 500.',
            'interest_category_id.exists' => 'That category is gone. Pick another.',
            'date.required' => 'Give the date.',
            'date.date' => 'Give the date as a date, such as 2026-12-01.',
            'payee.max' => 'Keep the description to 255 characters.',
            'link_entry_id.required' => 'Pick the transaction to link.',
            'link_entry_id.exists' => 'That transaction is gone. Pick another.',
            'link_category_id.exists' => 'That category is gone. Pick another.',
            'name.required' => 'Say who the loan is with.',
            'name.max' => 'Keep it to 100 characters.',
            'envelope_id.required' => 'Pick the envelope it belongs to.',
            'envelope_id.exists' => 'That envelope is gone. Pick another.',
            'investment_id.exists' => 'Pick an investment in '.$this->loan->currency->value.', or none.',
            'standing.enum' => 'Pick Confirmed or Provisional.',
            'notes.max' => 'Keep the notes to 5,000 characters.',
            'opening_date.required' => 'Give the date it stood at that.',
            'opening_date.date' => 'Give the date as a date, such as 2026-12-01.',
        ];
    }

    /** Cents above zero (or zero too when $zero), else the message. */
    private function amountRule(string $say, bool $zero = false): Closure
    {
        return function ($attribute, $value, $fail) use ($say, $zero) {
            if ($zero && trim((string) $value) === '') {
                return;
            }
            $cents = Money::parse($value);
            if ($cents === null || $cents < 0 || (! $zero && $cents === 0)) {
                $fail($say);
            }
        };
    }

    public function record(): void
    {
        $this->said = null;
        $this->validate(array_intersect_key($this->rules(), array_flip(['kind', 'account_id', 'amount', 'interest', 'interest_category_id', 'date', 'payee'])));

        $amount = Money::parse($this->amount);
        // A payment on a loan given is money in; on a loan taken, money out.
        $signed = ($this->kind === 'payment' ? 1 : -1) * $this->loan->direction->sign() * $amount;
        $interest = $this->kind === 'payment' ? (Money::parse($this->interest) ?? 0) : 0;

        try {
            Ledger::recordLoanMoney($this->loan, Account::findOrFail($this->account_id), Carbon::parse($this->date), $signed, $interest,
                $this->interest_category_id ? (int) $this->interest_category_id : null, trim($this->payee) ?: null);
        } catch (InvalidArgumentException $error) {
            $this->addError('interest', $error->getMessage());

            return;
        }

        $balance = Loans::balance($this->loan);
        $this->said = $balance === 0 ? 'Recorded. Nothing is owed now, so the loan is closed.' : 'Recorded.';
        $this->reset('amount', 'interest', 'payee');
        $this->dispatch('ledger-changed');
    }

    public function link(): void
    {
        $this->said = null;
        $this->validate(array_intersect_key($this->rules(), array_flip(['link_entry_id', 'link_interest', 'link_category_id'])));

        try {
            Ledger::linkLoan(Entry::findOrFail($this->link_entry_id), $this->loan, Money::parse($this->link_interest) ?? 0,
                $this->link_category_id ? (int) $this->link_category_id : null);
        } catch (InvalidArgumentException $error) {
            $this->addError('link_entry_id', $error->getMessage());

            return;
        }

        $this->said = 'Linked. Its money now lands in '.$this->loan->envelope->name.'.';
        $this->reset('link_entry_id', 'link_interest', 'link_category_id');
        $this->dispatch('ledger-changed');
    }

    public function unlink(int $id): void
    {
        $entry = Entry::query()->where('loan_id', $this->loan->id)->find($id);
        if (! $entry) {
            return;
        }
        try {
            Ledger::unlink($entry);
        } catch (InvalidArgumentException $error) {
            $this->addError('history', $error->getMessage());

            return;
        }
        $this->said = 'Unlinked. The transaction stays where its money was placed.';
        $this->dispatch('ledger-changed');
    }

    public function saveDetails(): void
    {
        $this->said = null;
        $this->name = Name::clean($this->name);
        $this->validate(array_intersect_key($this->rules(), array_flip(['name', 'envelope_id', 'investment_id', 'standing', 'notes', 'opening', 'opening_date'])));

        DB::transaction(function () {
            $this->loan->update([
                'name' => $this->name,
                'investment_id' => $this->investment_id ?: null,
                'standing' => $this->standing,
                'notes' => trim($this->notes) ?: null,
            ]);
            if ((int) $this->envelope_id !== $this->loan->envelope_id) {
                Ledger::moveLoan($this->loan, Envelope::findOrFail($this->envelope_id));
            }
            Ledger::setHoldingOpening($this->loan, Money::parse($this->opening) ?? 0, Carbon::parse($this->opening_date));
        });

        $this->said = 'Saved.';
        $this->fillDetails();
        $this->dispatch('ledger-changed');
    }

    public function deleteLoan(): void
    {
        try {
            Ledger::deleteHolding($this->loan);
        } catch (InvalidArgumentException $error) {
            $this->addError('delete', $error->getMessage());

            return;
        }

        $this->dispatch('ledger-changed');
        $this->redirectRoute('loans', navigate: true);
    }

    public function rendering($view): void
    {
        $view->title($this->loan->name.' · Finances');
    }

    public function with(): array
    {
        $loan = $this->loan->load(['envelope', 'investment']);
        $balance = Loans::balance($loan);
        $currency = $loan->currency;

        // Oldest first for the running balance, shown newest first.
        $running = 0;
        $history = Entry::query()->where('loan_id', $loan->id)
            ->with('postings')
            ->orderBy('date')->orderBy('id')
            ->get()
            ->map(function (Entry $entry) use (&$running) {
                $change = (int) $entry->postings->where('bucket', Bucket::Loans)->sum('amount');
                $running += $change;

                return ['entry' => $entry, 'change' => $change, 'after' => $running];
            })
            ->reverse()->values();

        $categories = Category::query()->with('parent')->get()->sortBy(fn (Category $c) => $c->fullName());

        return [
            'balance' => $balance,
            'closed' => Loans::isClosed($loan, $balance),
            'history' => $history,
            'accounts' => Account::query()->where('currency', $currency)->orderBy('name')->get(),
            'envelopes' => Envelope::query()->orderBy('name')->get(),
            'investments' => Investment::query()->where('currency', $currency)->orderBy('name')->get(),
            'interestCategories' => $categories->where('kind', $loan->direction === LoanDirection::Given ? CategoryKind::Income : CategoryKind::Expense),
            'linkable' => Entry::query()
                ->whereIn('kind', [EntryKind::Transaction, EntryKind::Correction])
                ->whereNull('combined_id')->whereNull('investment_id')->whereNull('loan_id')
                ->whereHas('postings', fn ($q) => $q->whereNotNull('account_id')->where('currency', $currency))
                ->with('postings.account')
                ->orderByDesc('date')->orderByDesc('id')
                ->limit(60)
                ->get(),
            'given' => $loan->direction === LoanDirection::Given,
        ];
    }
}; ?>

<div class="grid grid-cols-1 gap-8">
    <header>
        <p class="flex justify-between gap-3 text-xs text-slate"><a href="{{ route('loans') }}" class="hover:text-ink" wire:navigate>Loans</a><a href="{{ route('todos', ['loan' => $loan->id]) }}" class="hover:text-ink" wire:navigate>Add a to-do</a></p>
        <h1 class="mt-1">{{ $loan->name }}</h1>
        <p class="mt-1 text-sm text-slate">
            {{ $given ? 'Lent' : 'Borrowed' }} · in <a href="{{ route('envelopes.show', $loan->envelope) }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>{{ $loan->envelope->name }}</a>
            · {{ $loan->currency->getLabel() }}
            @if ($loan->investment) · on <a href="{{ route('investments.show', $loan->investment) }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>{{ $loan->investment->name }}</a>@endif
            @if ($loan->standing === \App\Enums\Standing::Provisional) · <span class="text-flag">Provisional</span>@endif
        </p>
    </header>

    @if ($said)
        <p class="-mt-4 text-sm text-ok" role="status">✓ {{ $said }}</p>
    @endif

    <section aria-label="Still owed" class="rounded-md border border-rule bg-surface px-4 py-3">
        <p class="text-xs font-medium text-slate">Still owed</p>
        <p class="mt-1 text-title font-medium tabular-nums tracking-tight">
            @if ($closed)
                <span class="text-ok">✓ Closed</span> <span class="text-sm text-slate">Paid off; nothing is owed.</span>
            @elseif ($balance === 0)
                <span class="text-slate">Nothing yet</span>
            @else
                <span class="mr-1 text-sm text-slate">{{ $balance > 0 ? 'lent' : 'owed' }}</span>{{ \App\Support\Money::format(abs($balance)) }}<span class="currency">{{ $loan->currency->value }}</span>
            @endif
        </p>
    </section>

    <section aria-labelledby="history-heading">
        <h2 id="history-heading" class="mb-2.5">History <span class="ml-1 text-sm font-normal text-slate-soft">{{ $history->count() }}</span></h2>
        @error('history')
            <p class="mb-2 text-sm text-alert" role="alert">{{ $message }}</p>
        @enderror
        @if ($history->isEmpty())
            <p class="rounded-md border border-rule bg-surface px-3.5 py-2.5 text-slate">Nothing yet. Record the money lent or borrowed below, or set what is still owed under Details.</p>
        @else
            <div class="overflow-hidden rounded-md border border-rule bg-surface">
                <table class="w-full">
                    <thead>
                        <tr class="border-b border-rule text-xs text-slate">
                            <th scope="col" class="hidden px-3.5 py-2 text-left font-medium desk:table-cell">Date</th>
                            <th scope="col" class="px-3.5 py-2 text-left font-medium">Line</th>
                            <th scope="col" class="px-3.5 py-2 text-right font-medium">Owed changed by</th>
                            <th scope="col" class="hidden px-3.5 py-2 text-right font-medium desk:table-cell">Owed after</th>
                            <th scope="col" class="px-3.5 py-2"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($history as $row)
                            @php($entry = $row['entry'])
                            <tr class="border-b border-rule last:border-b-0 hover:bg-surface-2" wire:key="history-{{ $entry->id }}">
                                <td class="figure hidden whitespace-nowrap px-3.5 py-2 text-slate desk:table-cell">{{ $entry->date->format('M j, Y') }}</td>
                                <td class="px-3.5 py-2">
                                    @if ($entry->kind === \App\Enums\EntryKind::Opening)
                                        Still owed then
                                    @else
                                        <a href="{{ $entry->url() }}" class="hover:underline" wire:navigate>{{ $entry->payee ?? 'No payee' }}</a>
                                    @endif
                                    <span class="figure block text-xs text-slate desk:hidden">{{ $entry->date->format('M j, Y') }}</span>
                                    @if ($entry->loan_interest > 0)
                                        <span class="block text-xs text-slate">With <x-money :cents="$entry->loan_interest" :tone="false" /> interest</span>
                                    @endif
                                </td>
                                <td class="px-3.5 py-2 text-right"><x-money :cents="$row['change'] * $loan->direction->sign()" :tone="false" /></td>
                                <td class="hidden px-3.5 py-2 text-right desk:table-cell"><x-money :cents="abs($row['after'])" :tone="false" /></td>
                                <td class="px-3.5 py-2 text-right text-sm"><div class="flex flex-col items-end gap-1 desk:flex-row desk:justify-end desk:gap-3">
                                    @if ($entry->kind->isPlacedLikeATransaction())
                                        <button type="button" wire:click="unlink({{ $entry->id }})" wire:confirm="Unlink this from the loan? The transaction stays." class="text-slate underline underline-offset-2 hover:text-ink">Unlink</button>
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
        <section aria-labelledby="record-heading" class="rounded-md border border-rule bg-surface p-4">
            <h2 id="record-heading" class="mb-1">Record money</h2>
            <p class="mb-4 text-sm text-slate">Through one of your {{ $loan->currency->value }} accounts; Cash moves in {{ $loan->envelope->name }}.</p>
            @if ($accounts->isEmpty())
                <p class="text-slate">No account is kept in {{ $loan->currency->value }}. <a href="{{ route('accounts') }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>Add one</a>, or link a transaction.</p>
            @else
                <form wire:submit="record" class="grid gap-4 sm:grid-cols-2">
                    <flux:select wire:model.live="kind" label="It is">
                        <option value="payment">{{ $given ? 'A payment back to me' : 'A payment I made' }}</option>
                        <option value="more">{{ $given ? 'More lent' : 'More borrowed' }}</option>
                    </flux:select>
                    <flux:select wire:model="account_id" label="{{ ($kind === 'payment') === $given ? 'Into' : 'Out of' }}">
                        @foreach ($accounts as $account)
                            <option value="{{ $account->id }}">{{ $account->name }}</option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model="amount" label="Amount" placeholder="500.00" inputmode="decimal" autocomplete="off" class:input="font-mono" />
                    <flux:input wire:model="date" type="date" label="Date" />
                    @if ($kind === 'payment')
                        <flux:input wire:model="interest" label="Of which interest" placeholder="0.00" inputmode="decimal" autocomplete="off" class:input="font-mono" />
                        <flux:select wire:model="interest_category_id" label="Interest category">
                            <option value="">None</option>
                            @foreach ($interestCategories as $category)
                                <option value="{{ $category->id }}">{{ $category->fullName() }}</option>
                            @endforeach
                        </flux:select>
                    @endif
                    <flux:input wire:model="payee" label="Description" placeholder="{{ $loan->name }}" autocomplete="off" class="sm:col-span-2" />
                    <div class="sm:col-span-2">
                        <flux:button variant="primary" type="submit">Record</flux:button>
                    </div>
                </form>
            @endif
        </section>

        <section aria-labelledby="link-heading" class="rounded-md border border-rule bg-surface p-4">
            <h2 id="link-heading" class="mb-1">Link a transaction</h2>
            <p class="mb-4 text-sm text-slate">One from the bank or a file. Money {{ $given ? 'in is a payment and money out is more lent' : 'out is a payment and money in is more borrowed' }}.</p>
            @if ($linkable->isEmpty())
                <p class="text-slate">No {{ $loan->currency->value }} transaction is free to link.</p>
            @else
                <form wire:submit="link" class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <flux:select wire:model="link_entry_id" label="Transaction" class="sm:col-span-2">
                        <option value="">Pick one…</option>
                        @foreach ($linkable as $candidate)
                            @php($side = $candidate->postings->firstWhere('account_id', '!=', null))
                            <option value="{{ $candidate->id }}">{{ $candidate->date->format('M j') }} · {{ $candidate->payee ?? 'No payee' }} · {{ \App\Support\Money::format($side->amount) }} · {{ $side->account->name }}</option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model="link_interest" label="Of which interest" placeholder="0.00" inputmode="decimal" autocomplete="off" class:input="font-mono" />
                    <flux:select wire:model="link_category_id" label="Interest category">
                        <option value="">None</option>
                        @foreach ($interestCategories as $category)
                            <option value="{{ $category->id }}">{{ $category->fullName() }}</option>
                        @endforeach
                    </flux:select>
                    <div class="sm:col-span-2">
                        <flux:button variant="primary" type="submit">Link</flux:button>
                    </div>
                </form>
            @endif
        </section>
    </div>

    <section aria-labelledby="details-heading" class="rounded-md border border-rule bg-surface p-4">
        <h2 id="details-heading" class="mb-4">Details</h2>
        <form wire:submit="saveDetails" class="grid gap-4 sm:grid-cols-2">
            <flux:input wire:model="name" label="Who" autocomplete="off" />
            <flux:select wire:model="envelope_id" label="Envelope">
                @foreach ($envelopes as $envelope)
                    <option value="{{ $envelope->id }}">{{ $envelope->name }}</option>
                @endforeach
            </flux:select>
            <flux:input wire:model="opening" label="Still owed when you started tracking it" placeholder="0.00" inputmode="decimal" autocomplete="off" class:input="font-mono" />
            <flux:input wire:model="opening_date" type="date" label="As of" />
            <flux:select wire:model="standing" label="Starting balance is">
                @foreach (\App\Enums\Standing::cases() as $case)
                    <option value="{{ $case->value }}">{{ $case->getLabel() }}</option>
                @endforeach
            </flux:select>
            @if (! $given)
                <flux:select wire:model="investment_id" label="On the investment">
                    <option value="">None</option>
                    @foreach ($investments as $investment)
                        <option value="{{ $investment->id }}">{{ $investment->name }}</option>
                    @endforeach
                </flux:select>
            @endif
            <flux:textarea wire:model="notes" rows="2" label="Notes" class="sm:col-span-2" />
            <div class="flex flex-wrap items-center gap-3 sm:col-span-2">
                <flux:button variant="primary" type="submit">Save</flux:button>
                <flux:button variant="ghost" class="ml-auto" wire:click="deleteLoan" wire:confirm="Delete the loan with {{ $loan->name }}?">Delete loan</flux:button>
            </div>
            @error('delete')
                <p class="text-sm text-alert sm:col-span-2" role="alert">{{ $message }}</p>
            @enderror
        </form>
    </section>
</div>
