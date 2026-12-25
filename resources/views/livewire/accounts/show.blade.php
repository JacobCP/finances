<?php

use App\Enums\AccountKind;
use App\Enums\EntryKind;
use App\Enums\Standing;
use App\Models\Account;
use App\Models\Entity;
use App\Models\Envelope;
use App\Models\Posting;
use App\Support\Balances;
use App\Support\Ledger;
use App\Support\Money;
use App\Support\Reconciliation;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/*
 * One account: its details, its opening balance, how it stands against the
 * bank (or a balance read off a statement), and every entry on it with the
 * running balance, newest first.
 */
new class extends Component {
    public Account $account;

    public string $name = '';

    public ?int $entity_id = null;

    public string $kind = '';

    public ?int $usual_envelope_id = null;

    public string $standing = '';

    public string $opening = '';

    public string $opening_date = '';

    public ?string $saved = null;

    public string $check_amount = '';

    public string $check_date = '';

    public ?int $correction_envelope_id = null;

    public string $correction_note = '';

    public ?string $checked = null;

    public function mount(Account $account): void
    {
        $this->account = $account;
        $this->fill($account->only('name', 'entity_id', 'usual_envelope_id'));
        $this->kind = $account->kind->value;
        $this->standing = $account->standing->value;

        $opening = Ledger::opening($account, $account->currency);
        $this->opening = $opening ? Money::input($opening->postings->first()->amount) : '';
        $this->opening_date = $opening?->date->toDateString() ?? now(config('finances.timezone'))->toDateString();
        $this->check_date = now(config('finances.timezone'))->toDateString();
        $this->correction_envelope_id = $account->usual_envelope_id;
    }

    #[On('ledger-changed')]
    public function refresh(): void {}

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Checked only on a new name, so two accounts that shared one
            // before names were unique can still be saved until renamed.
            'name' => ['required', 'string', 'max:100', ...(\App\Support\Name::key($this->name) === \App\Support\Name::key($this->account->name) ? [] : [new \App\Rules\UniqueName('accounts', 'There is already an account by that name. Pick another, such as one with the last four digits.', $this->account->id)])],
            'entity_id' => ['required', 'exists:entities,id'],
            'kind' => ['required', Rule::enum(AccountKind::class)],
            'usual_envelope_id' => ['nullable', 'exists:envelopes,id'],
            'standing' => ['required', Rule::enum(Standing::class)],
            'opening' => ['nullable', 'string', function ($attribute, $value, $fail) {
                if ($value !== '' && $value !== null && Money::parse($value) === null) {
                    $fail('Type the opening balance as an amount, such as 1,250.00 or -80.');
                }
            }],
            'opening_date' => ['required', 'date'],
            'check_amount' => ['required', 'string', function ($attribute, $value, $fail) {
                if (Money::parse($value) === null) {
                    $fail('Type the balance as an amount, such as 1,250.00 or -80.');
                }
            }],
            'check_date' => ['required', 'date', 'before_or_equal:'.now(config('finances.timezone'))->toDateString()],
            'correction_envelope_id' => ['nullable', 'exists:envelopes,id'],
            'correction_note' => ['required', 'string', 'max:500'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Name the account, such as TD Chequing.',
            'name.max' => 'Keep the name to 100 characters.',
            'usual_envelope_id.exists' => 'That envelope is gone. Pick another, or None.',
            'kind.enum' => 'Pick a kind from the list.',
            'standing.enum' => 'Pick Confirmed or Provisional.',
            'entity_id.required' => 'Pick who owns it.',
            'opening_date.required' => 'Give the date the account held its opening balance.',
            'opening_date.date' => 'Give the date as a date, such as 2026-12-01.',
            'check_amount.required' => 'Type the balance the statement shows.',
            'check_date.required' => 'Give the date of that balance.',
            'check_date.date' => 'Give the date as a date, such as 2026-12-01.',
            'check_date.before_or_equal' => 'Give a balance you have seen: today or earlier.',
            'correction_envelope_id.exists' => 'That envelope is gone. Pick another, or Not placed yet.',
            'correction_note.required' => 'Say why, in a few words: the correction keeps this note.',
            'correction_note.max' => 'Keep the note to 500 characters.',
        ];
    }

    public function save(): void
    {
        $this->name = \App\Support\Name::clean($this->name);
        $this->validate(array_diff_key($this->rules(), array_flip(['check_amount', 'check_date', 'correction_envelope_id', 'correction_note'])));

        $this->account->update([
            'name' => trim($this->name),
            'entity_id' => $this->entity_id,
            'kind' => $this->kind,
            'usual_envelope_id' => $this->usual_envelope_id ?: null,
            'standing' => $this->standing,
        ]);

        Ledger::setOpening($this->account, $this->account->currency, Money::parse($this->opening) ?? 0, Carbon::parse($this->opening_date));

        $this->saved = 'Saved.';
        $this->dispatch('ledger-changed');
    }

    /** Record a balance read off a statement, to check the books against. */
    public function enterBalance(): void
    {
        $this->checked = null;
        $this->validateOnly('check_amount');
        $this->validateOnly('check_date');

        Reconciliation::enter($this->account, Carbon::parse($this->check_date), Money::parse($this->check_amount));
        $this->reset('check_amount');
        $this->checked = 'Balance noted.';
    }

    /** Clear the difference against the latest check with a correction entry. */
    public function correct(): void
    {
        $this->checked = null;
        $this->correction_note = trim($this->correction_note);
        $this->validateOnly('correction_envelope_id');
        $this->validateOnly('correction_note');

        $status = Reconciliation::status($this->account);
        if (! $status || $status['difference'] === 0) {
            return;
        }

        Ledger::correct($this->account, Carbon::parse($status['check']->date), $status['difference'], $this->correction_note, $this->correction_envelope_id ?: null);
        $this->reset('correction_note');
        $this->checked = $this->correction_envelope_id ? 'Corrected.' : 'Corrected. The correction waits in Review for its envelope.';
        $this->dispatch('ledger-changed');
    }

    public function delete(): void
    {
        $hasTransactions = $this->account->postings()
            ->whereHas('entry', fn ($entry) => $entry->where('kind', '!=', EntryKind::Opening))
            ->exists();

        if ($hasTransactions) {
            $this->addError('delete', 'This account has transactions. Delete or move them first; an account with history stays.');

            return;
        }

        Ledger::setOpening($this->account, $this->account->currency, 0, now());
        $this->account->delete();

        $this->redirectRoute('accounts', navigate: true);
    }

    public function with(): array
    {
        $postings = Posting::query()
            ->where('account_id', $this->account->id)
            ->join('entries', 'entries.id', '=', 'postings.entry_id')
            ->orderByDesc('entries.date')->orderByDesc('entries.id')
            ->select('postings.*')
            ->with('entry.postings.envelope')
            ->limit(200)
            ->get();

        // Running balance, newest first: start at today's and walk back.
        $running = Balances::account($this->account);
        $rows = $postings->map(function (Posting $posting) use (&$running) {
            $row = ['posting' => $posting, 'balance' => $running];
            $running -= $posting->amount;

            return $row;
        });

        return [
            'balance' => Balances::account($this->account),
            'status' => Reconciliation::status($this->account),
            'rows' => $rows,
            'entities' => Entity::query()->orderBy('name')->get(),
            'envelopes' => Envelope::query()->orderBy('name')->get(),
        ];
    }

    public function rendering($view): void
    {
        $view->title($this->account->name.' · Finances');
    }
}; ?>

<div class="grid gap-8">
    <header>
        <p class="text-xs text-slate"><a href="{{ route('accounts') }}" class="hover:text-ink" wire:navigate>Accounts</a> · {{ $account->entity->name }}</p>
        <div class="mt-1 flex flex-wrap items-baseline justify-between gap-3">
            <h1>{{ $account->name }}</h1>
            <p class="text-title"><x-money :cents="$balance" :currency="$account->currency" class="text-heading!" /></p>
        </div>
    </header>

    <section aria-labelledby="check-heading" @class(['rounded-md border bg-surface p-4', 'border-flag shadow-[inset_3px_0_var(--flag)]' => $status && $status['difference'] !== 0, 'border-rule' => ! $status || $status['difference'] === 0])>
        <div class="mb-3 flex flex-wrap items-baseline justify-between gap-3">
            <h2 id="check-heading">{{ $account->isFed() ? 'Against the bank' : 'Against a statement' }}</h2>
            @if ($account->isFed())
                <a href="{{ route('connections') }}" class="text-xs text-slate underline-offset-2 hover:text-ink hover:underline" wire:navigate>{{ $account->bankConnection?->institution }} · {{ $account->bankConnection?->last_synced_at ? 'synced '.$account->bankConnection->last_synced_at->diffForHumans() : 'not synced yet' }}</a>
            @endif
        </div>

        @if (! $status)
            <p class="text-sm text-slate">
                @if ($account->isFed())
                    The bank's balance arrives with the first sync, and is checked against the books every sync after.
                @else
                    Enter the balance a statement shows to check the books against it.
                @endif
            </p>
        @else
            <p class="text-title font-medium tracking-tight" role="status">
                @if ($status['difference'] === 0)
                    <span class="text-ok">✓ Matches</span>
                @else
                    <span class="text-flag tabular-nums">Off by {{ Money::format(abs($status['difference'])) }}</span>
                @endif
            </p>
            <dl class="mt-1 grid grid-cols-[auto_1fr] gap-x-4 text-sm text-slate">
                <dt>{{ $status['check']->source->getLabel() }}, {{ $status['check']->date->format('M j') }}</dt>
                <dd class="text-right desk:text-left"><x-money :cents="$status['check']->amount" :currency="$account->currency" /></dd>
                <dt>Books, same day</dt>
                <dd class="text-right desk:text-left"><x-money :cents="$status['books']" :currency="$account->currency" /></dd>
            </dl>

            @if ($status['difference'] !== 0)
                <form wire:submit="correct" class="mt-4 grid gap-3 border-t border-rule pt-4 sm:grid-cols-[1fr_1.5fr_auto] sm:items-end">
                    <flux:select wire:model="correction_envelope_id" label="From envelope">
                        <option value="">Not placed yet</option>
                        @foreach ($envelopes as $envelope)
                            <option value="{{ $envelope->id }}">{{ $envelope->name }}</option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model="correction_note" label="Why" placeholder="Bank fee not in the feed" autocomplete="off" />
                    <flux:button type="submit" variant="primary">Correct {{ $status['difference'] > 0 ? '+' : '−' }}{{ Money::format(abs($status['difference'])) }}</flux:button>
                </form>
                <p class="mt-1.5 text-xs text-slate">A correction entry on {{ $status['check']->date->format('M j') }} makes the books match. Look for a missing or doubled transaction first.{{ $account->kind === \App\Enums\AccountKind::Brokerage && $account->isFed() ? ' After a sale the bank may leave the money out of its cash for a day or two, so wait for that before correcting.' : '' }}</p>
            @endif
        @endif

        @unless ($account->isFed())
            <form wire:submit="enterBalance" class="mt-4 grid gap-3 border-t border-rule pt-4 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
                <flux:input wire:model="check_amount" label="Statement balance" placeholder="0.00" inputmode="decimal" autocomplete="off" class:input="font-mono" />
                <flux:input wire:model="check_date" type="date" label="On" />
                <flux:button type="submit">Check</flux:button>
            </form>
        @endunless

        @if ($checked)
            <p class="mt-2 text-sm text-ok" role="status">✓ {{ $checked }}</p>
        @endif
        @foreach (['check_amount', 'check_date', 'correction_envelope_id', 'correction_note'] as $field)
            @error($field)
                <p class="mt-2 text-sm text-alert" role="alert">{{ $message }}</p>
            @enderror
        @endforeach
    </section>

    <section aria-labelledby="entries-heading">
        <h2 id="entries-heading" class="mb-2.5">Entries <span class="ml-1 text-sm font-normal text-slate-soft">{{ $rows->count() }}</span></h2>
        @if ($rows->isEmpty())
            <p class="rounded-md border border-rule bg-surface px-3.5 py-2.5 text-slate">Nothing on this account yet. Type an entry in the bar above, such as 84.20 Kroger {{ $account->name }}.</p>
        @else
            <div class="overflow-hidden rounded-md border border-rule bg-surface">
                <table class="w-full">
                    <thead>
                        <tr class="border-b border-rule text-xs text-slate">
                            <th scope="col" class="px-3.5 py-2 text-left font-medium">Date</th>
                            <th scope="col" class="px-3.5 py-2 text-left font-medium">Payee</th>
                            <th scope="col" class="hidden px-3.5 py-2 text-left font-medium desk:table-cell">Envelope</th>
                            <th scope="col" class="px-3.5 py-2 text-right font-medium">Amount {{ $account->currency->value }}</th>
                            <th scope="col" class="hidden px-3.5 py-2 text-right font-medium desk:table-cell">Balance</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            @php($entry = $row['posting']->entry)
                            <tr class="border-b border-rule last:border-b-0 hover:bg-surface-2">
                                <td class="figure whitespace-nowrap px-3.5 py-2 text-slate">{{ $entry->date->format('M j') }}</td>
                                <td class="px-3.5 py-2">
                                    <a href="{{ route('transactions.show', $entry) }}" class="hover:underline" wire:navigate>{{ $entry->kind === \App\Enums\EntryKind::Opening ? 'Opening balance' : ($entry->payee ?? 'No payee') }}</a>
                                </td>
                                <td class="hidden px-3.5 py-2 text-slate desk:table-cell">
                                    @include('partials.placed', ['entry' => $entry])
                                </td>
                                <td class="px-3.5 py-2 text-right"><x-money :cents="$row['posting']->amount" :tone="false" /></td>
                                <td class="hidden px-3.5 py-2 text-right desk:table-cell"><x-money :cents="$row['balance']" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <section aria-labelledby="details-heading" class="rounded-md border border-rule bg-surface p-4">
        <h2 id="details-heading" class="mb-4">Details</h2>
        <form wire:submit="save" class="grid gap-4 sm:grid-cols-2">
            <flux:input wire:model="name" label="Name" autocomplete="off" />
            <flux:select wire:model="entity_id" label="Owned by">
                @foreach ($entities as $entity)
                    <option value="{{ $entity->id }}">{{ $entity->name }}</option>
                @endforeach
            </flux:select>
            <flux:select wire:model="kind" label="Kind">
                @foreach (\App\Enums\AccountKind::cases() as $case)
                    <option value="{{ $case->value }}">{{ $case->getLabel() }}</option>
                @endforeach
            </flux:select>
            <flux:input :value="$account->currency->value.' · '.$account->currency->getLabel()" label="Currency" disabled description="An account keeps the currency it was opened in." />
            <flux:select wire:model="usual_envelope_id" label="Usual envelope">
                <option value="">None</option>
                @foreach ($envelopes as $envelope)
                    <option value="{{ $envelope->id }}">{{ $envelope->name }}</option>
                @endforeach
            </flux:select>
            <flux:select wire:model="standing" label="Starting balance is">
                @foreach (\App\Enums\Standing::cases() as $case)
                    <option value="{{ $case->value }}">{{ $case->getLabel() }}</option>
                @endforeach
            </flux:select>
            <flux:input wire:model="opening" label="Opening balance" placeholder="0.00" inputmode="decimal" autocomplete="off" class:input="font-mono" />
            <flux:input wire:model="opening_date" type="date" label="Held on" />

            <div class="flex flex-wrap items-center gap-3 sm:col-span-2">
                <flux:button variant="primary" type="submit">Save</flux:button>
                @if ($saved)
                    <span class="text-sm text-ok" role="status">✓ {{ $saved }}</span>
                @endif
                <flux:button variant="ghost" class="ml-auto" wire:click="delete" wire:confirm="Delete {{ $account->name }}?">Delete account</flux:button>
            </div>
            @error('delete')
                <p class="text-sm text-alert sm:col-span-2" role="alert">{{ $message }}</p>
            @enderror
        </form>
    </section>
</div>
