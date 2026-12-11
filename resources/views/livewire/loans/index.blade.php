<?php

use App\Enums\Currency;
use App\Enums\LoanDirection;
use App\Enums\Standing;
use App\Models\Account;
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
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/*
 * Loans, given and taken: what each still owes, open first and closed
 * below. A new loan starts either with money through an account (Cash
 * moves into Loans, or out of them for a loan taken) or, for one already
 * running, from what is still owed today. `?investment=` opens the form
 * for a mortgage on that investment.
 */
new #[Title('Loans · Finances')] class extends Component {
    #[Url(as: 'investment', history: false)]
    public $investment_id = null;

    public bool $adding = false;

    public string $name = '';

    public string $direction = 'given';

    public string $currency = 'CAD';

    public $envelope_id = null;

    public string $start = 'account';

    public $account_id = null;

    public string $amount = '';

    public string $date = '';

    public string $standing = 'confirmed';

    public function mount(): void
    {
        $this->date = now(config('finances.timezone'))->toDateString();
        $this->investment_id = is_numeric($this->investment_id) ? (int) $this->investment_id : null;
        $investment = $this->investment_id ? Investment::find($this->investment_id) : null;
        $this->investment_id = $investment?->id;

        if ($investment) {
            // A mortgage: borrowed against the property, already running.
            $this->adding = true;
            $this->direction = LoanDirection::Taken->value;
            $this->currency = $investment->currency->value;
            $this->envelope_id = $investment->envelope_id;
            $this->start = 'opening';
            $this->name = 'Mortgage on '.$investment->name;
        }

        $this->adding = $this->adding || ! Loan::query()->exists();
        $this->pickAccount();
    }

    #[On('ledger-changed')]
    public function refresh(): void {}

    public function updatedCurrency(): void
    {
        $this->pickAccount();
    }

    private function pickAccount(): void
    {
        if (! Account::query()->whereKey($this->account_id)->where('currency', $this->currency)->exists()) {
            $this->account_id = Account::query()->where('currency', $this->currency)->orderBy('name')->value('id');
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'direction' => ['required', Rule::enum(LoanDirection::class)],
            'currency' => ['required', Rule::enum(Currency::class)],
            'envelope_id' => ['required', 'exists:envelopes,id'],
            'investment_id' => ['nullable', Rule::exists('investments', 'id')->where('currency', $this->currency)],
            'start' => ['required', 'in:account,opening'],
            'account_id' => [Rule::requiredIf($this->start === 'account'), 'nullable', Rule::exists('accounts', 'id')->where('currency', $this->currency)],
            'amount' => ['required', function ($attribute, $value, $fail) {
                $cents = Money::parse($value);
                if ($cents === null || $cents <= 0) {
                    $fail('Type the amount above zero, such as 15,000.');
                }
            }],
            'date' => ['required', 'date'],
            'standing' => ['required', Rule::enum(Standing::class)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Say who the loan is with, such as Moshe or Bank of Montreal.',
            'name.max' => 'Keep it to 100 characters.',
            'direction.enum' => 'Pick Given or Taken.',
            'currency.enum' => 'Pick CAD or USD.',
            'envelope_id.required' => 'Pick the envelope the loan belongs to.',
            'envelope_id.exists' => 'That envelope is gone. Pick another.',
            'investment_id.exists' => 'Pick an investment in the loan\'s currency, or none.',
            'start.in' => 'Pick how the loan starts.',
            'account_id.required' => 'Pick the account the money went through.',
            'account_id.exists' => 'Pick an account in the loan\'s currency.',
            'amount.required' => 'Type the amount, such as 15,000.',
            'date.required' => 'Give the date.',
            'date.date' => 'Give the date as a date, such as 2026-12-01.',
            'standing.enum' => 'Pick Confirmed or Provisional.',
        ];
    }

    public function add(): void
    {
        $this->name = Name::clean($this->name);
        $this->validate();

        try {
            $loan = DB::transaction(function () {
                $loan = Loan::create([
                    'name' => $this->name,
                    'direction' => $this->direction,
                    'currency' => $this->currency,
                    'envelope_id' => (int) $this->envelope_id,
                    'investment_id' => $this->investment_id ?: null,
                    'standing' => $this->standing,
                ]);
                $amount = Money::parse($this->amount);
                $date = Carbon::parse($this->date);

                if ($this->start === 'opening') {
                    Ledger::setHoldingOpening($loan, $amount, $date);
                } else {
                    // Lent is money out of the account; borrowed is money in.
                    Ledger::recordLoanMoney($loan, Account::findOrFail($this->account_id), $date, -$loan->direction->sign() * $amount);
                }

                return $loan;
            });
        } catch (InvalidArgumentException $error) {
            $this->addError('amount', $error->getMessage());

            return;
        }

        $this->dispatch('ledger-changed');
        $this->redirectRoute('loans.show', $loan, navigate: true);
    }

    public function with(): array
    {
        $balances = Loans::balances();
        $loans = Loan::query()->with(['envelope', 'investment'])->withCount('entries')->orderBy('name')->get();
        [$closed, $open] = $loans->partition(fn (Loan $loan) => ($balances[$loan->id] ?? 0) === 0 && $loan->entries_count > 0);

        $totals = [];
        foreach ($open as $loan) {
            $balance = $balances[$loan->id] ?? 0;
            $key = $loan->currency->value;
            $totals[$key] ??= ['lent' => 0, 'owed' => 0];
            $totals[$key][$balance > 0 ? 'lent' : 'owed'] += abs($balance);
        }

        return [
            'open' => $open->values(),
            'closed' => $closed->values(),
            'balances' => $balances,
            'totals' => $totals,
            'envelopes' => Envelope::query()->orderBy('name')->get(),
            'accounts' => Account::query()->where('currency', $this->currency)->orderBy('name')->get(),
            'investments' => Investment::query()->where('currency', $this->currency)->orderBy('name')->get(),
            'count' => $loans->count(),
        ];
    }
}; ?>

<div class="grid grid-cols-1 gap-8">
    <header class="flex flex-wrap items-baseline justify-between gap-3">
        <h1>Loans <span class="ml-1 text-sm font-normal text-slate-soft">{{ $open->count() }} open</span></h1>
        @unless ($adding)
            <flux:button variant="primary" size="sm" wire:click="$set('adding', true)">New loan</flux:button>
        @endunless
    </header>

    @if ($adding)
        <section aria-labelledby="new-loan" class="rounded-md border border-rule bg-surface p-4">
            <h2 id="new-loan" class="mb-1">New loan</h2>
            <p class="mb-4 text-sm text-slate">Money lent leaves the envelope's Cash for its Loans; money borrowed is the reverse. Payments move it back.</p>
            @if ($envelopes->isEmpty())
                <p class="text-slate">A loan belongs to an envelope. <a href="{{ route('envelopes') }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>Add an envelope</a> first.</p>
            @else
                <form wire:submit="add" class="grid gap-4 sm:grid-cols-2">
                    <flux:input wire:model="name" label="Who" placeholder="Moshe" autocomplete="off" />
                    <flux:radio.group wire:model.live="direction" label="Which way" variant="segmented">
                        <flux:radio value="given" label="I lent" />
                        <flux:radio value="taken" label="I borrowed" />
                    </flux:radio.group>
                    <flux:select wire:model.live="currency" label="Currency">
                        @foreach (\App\Enums\Currency::cases() as $case)
                            <option value="{{ $case->value }}">{{ $case->getLabel() }}</option>
                        @endforeach
                    </flux:select>
                    <flux:select wire:model="envelope_id" label="Envelope">
                        <option value="">Envelope…</option>
                        @foreach ($envelopes as $envelope)
                            <option value="{{ $envelope->id }}">{{ $envelope->name }}</option>
                        @endforeach
                    </flux:select>
                    @if ($direction === 'taken' && $investments->isNotEmpty())
                        <flux:select wire:model="investment_id" label="On the investment" description="A mortgage or line of credit, so the investment shows its equity.">
                            <option value="">None</option>
                            @foreach ($investments as $investment)
                                <option value="{{ $investment->id }}">{{ $investment->name }}</option>
                            @endforeach
                        </flux:select>
                    @endif
                    <flux:radio.group wire:model.live="start" label="It starts" class="sm:col-span-2">
                        <flux:radio value="account" label="{{ $direction === 'given' ? 'With money out of an account' : 'With money into an account' }}" />
                        <flux:radio value="opening" label="Already running: from what is still owed" />
                    </flux:radio.group>
                    @if ($start === 'account')
                        @if ($accounts->isEmpty())
                            <p class="text-sm text-slate sm:col-span-2">No account is kept in {{ $currency }}. <a href="{{ route('accounts') }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>Add one</a>, or start from what is still owed.</p>
                        @else
                            <flux:select wire:model="account_id" label="{{ $direction === 'given' ? 'Out of' : 'Into' }}" class="sm:col-span-2">
                                @foreach ($accounts as $account)
                                    <option value="{{ $account->id }}">{{ $account->name }}</option>
                                @endforeach
                            </flux:select>
                        @endif
                    @endif
                    <flux:input wire:model="amount" label="{{ $start === 'opening' ? 'Still owed' : ($direction === 'given' ? 'Lent' : 'Borrowed') }}" placeholder="15,000.00" inputmode="decimal" autocomplete="off" class:input="font-mono" />
                    <flux:input wire:model="date" type="date" label="{{ $start === 'opening' ? 'As of' : 'On' }}" />
                    <flux:select wire:model="standing" label="Starting balance is">
                        @foreach (\App\Enums\Standing::cases() as $case)
                            <option value="{{ $case->value }}">{{ $case->getLabel() }}</option>
                        @endforeach
                    </flux:select>
                    <div class="flex items-end gap-2">
                        <flux:button variant="primary" type="submit">Add loan</flux:button>
                        @if ($count > 0)
                            <flux:button variant="ghost" wire:click="$set('adding', false)">Cancel</flux:button>
                        @endif
                    </div>
                </form>
            @endif
        </section>
    @endif

    @foreach (['open' => $open, 'closed' => $closed] as $which => $rows)
        @if ($rows->isNotEmpty())
            <section aria-labelledby="{{ $which }}-heading">
                <h2 id="{{ $which }}-heading" class="mb-2.5">{{ ucfirst($which) }} <span class="ml-1 text-sm font-normal text-slate-soft">{{ $rows->count() }}</span></h2>
                <div class="overflow-hidden rounded-md border border-rule bg-surface">
                    <table class="w-full">
                        <thead>
                            <tr class="border-b border-rule text-xs text-slate">
                                <th scope="col" class="px-3.5 py-2 text-left font-medium">Who</th>
                                <th scope="col" class="px-3.5 py-2 text-right font-medium">{{ $which === 'open' ? 'Still owed' : 'Paid off' }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $loan)
                                @php($balance = $balances[$loan->id] ?? 0)
                                <tr class="border-b border-rule last:border-b-0 hover:bg-surface-2" wire:key="loan-{{ $loan->id }}">
                                    <td class="px-3.5 py-2">
                                        <a href="{{ route('loans.show', $loan) }}" class="hover:underline" wire:navigate>{{ $loan->name }}</a>
                                        @if ($loan->standing === \App\Enums\Standing::Provisional)
                                            <span class="ml-1.5 text-xs text-flag">Provisional</span>
                                        @endif
                                        <span class="block text-xs text-slate">{{ $loan->direction === \App\Enums\LoanDirection::Given ? 'Lent' : 'Borrowed' }} · {{ $loan->envelope->name }}@if ($loan->investment) · on {{ $loan->investment->name }}@endif</span>
                                    </td>
                                    <td class="px-3.5 py-2 text-right">
                                        @if ($which === 'closed')
                                            <span class="text-sm text-slate">Closed</span>
                                        @elseif ($balance === 0)
                                            <span class="text-sm text-slate">Nothing yet</span>
                                        @else
                                            <span class="mr-1 text-xs text-slate">{{ $balance > 0 ? 'lent' : 'owed' }}</span><x-money :cents="abs($balance)" :currency="$loan->currency" :tone="false" />
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        @if ($which === 'open' && $totals !== [])
                            <tfoot>
                                @foreach ($totals as $code => $total)
                                    <tr class="border-t border-rule-strong bg-surface-2 font-medium">
                                        <td class="px-3.5 py-2">{{ \App\Enums\Currency::from($code)->getLabel() }}</td>
                                        <td class="px-3.5 py-2 text-right">
                                            @if ($total['lent'])<span class="block"><span class="mr-1 text-xs font-normal text-slate">lent</span><x-money :cents="$total['lent']" :currency="$code" :tone="false" /></span>@endif
                                            @if ($total['owed'])<span class="block"><span class="mr-1 text-xs font-normal text-slate">owed</span><x-money :cents="$total['owed']" :currency="$code" :tone="false" /></span>@endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tfoot>
                        @endif
                    </table>
                </div>
            </section>
        @endif
    @endforeach
</div>
