<?php

use App\Enums\AccountKind;
use App\Enums\Currency;
use App\Enums\EntityKind;
use App\Enums\Standing;
use App\Models\Account;
use App\Models\Entity;
use App\Models\Envelope;
use App\Support\Balances;
use App\Support\Ledger;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/*
 * Accounts: every real account, grouped by who owns it, and where new ones
 * and new entities are added. An opening balance can come with a new account,
 * dated when it held that amount.
 */
new #[Title('Accounts · Finances')] class extends Component {
    public bool $adding = false;

    public string $name = '';

    public ?int $entity_id = null;

    public string $kind = 'bank';

    public string $currency = 'CAD';

    public ?int $usual_envelope_id = null;

    public string $standing = 'confirmed';

    public string $opening = '';

    public string $opening_date = '';

    public string $entity_name = '';

    public string $entity_kind = 'business';

    public function mount(): void
    {
        $this->opening_date = now(config('finances.timezone'))->toDateString();
        $this->entity_id = Entity::query()->orderBy('id')->value('id');
        $this->adding = ! Account::query()->exists();
    }

    #[On('ledger-changed')]
    public function refresh(): void {}

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100', new \App\Rules\UniqueName('accounts', 'There is already an account by that name. Pick another, such as one with the last four digits.')],
            'entity_id' => ['required', 'exists:entities,id'],
            'kind' => ['required', Rule::enum(AccountKind::class)],
            'currency' => ['required', Rule::enum(Currency::class)],
            'usual_envelope_id' => ['nullable', 'exists:envelopes,id'],
            'standing' => ['required', Rule::enum(Standing::class)],
            'opening' => ['nullable', 'string', function ($attribute, $value, $fail) {
                if ($value !== '' && $value !== null && Money::parse($value) === null) {
                    $fail('Type the opening balance as an amount, such as 1,250.00 or -80.');
                }
            }],
            'opening_date' => ['required_with:opening', 'nullable', 'date'],
            'entity_name' => ['required', 'string', 'max:100', new \App\Rules\UniqueName('entities', 'There is already an entity by that name.')],
            'entity_kind' => ['required', Rule::enum(EntityKind::class)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Name the account, such as TD Chequing.',
            'name.max' => 'Keep the name to 100 characters.',
            'entity_name.max' => 'Keep the name to 100 characters.',
            'usual_envelope_id.exists' => 'That envelope is gone. Pick another, or None.',
            'kind.enum' => 'Pick a kind from the list.',
            'currency.enum' => 'Pick CAD or USD.',
            'standing.enum' => 'Pick Confirmed or Provisional.',
            'entity_kind.enum' => 'Pick a kind from the list.',
            'entity_id.required' => 'Pick who owns it. Add an entity below if it is not listed.',
            'entity_id.exists' => 'Pick who owns it. Add an entity below if it is not listed.',
            'opening_date.required_with' => 'Give the date the account held that balance.',
            'opening_date.date' => 'Give the date as a date, such as 2026-12-01.',
            'entity_name.required' => 'Name the entity, such as the business name.',
            'entity_name.unique' => 'There is already an entity by that name.',
        ];
    }

    public function addAccount(): void
    {
        // The command bar finds an account by its name, so two can't share one.
        $this->name = \App\Support\Name::clean($this->name);
        $this->validate(array_intersect_key($this->rules(), array_flip([
            'name', 'entity_id', 'kind', 'currency', 'usual_envelope_id', 'standing', 'opening', 'opening_date',
        ])));

        DB::transaction(function () {
            $account = Account::create([
                'name' => trim($this->name),
                'entity_id' => $this->entity_id,
                'kind' => $this->kind,
                'currency' => $this->currency,
                'usual_envelope_id' => $this->usual_envelope_id ?: null,
                'standing' => $this->standing,
            ]);

            $opening = Money::parse($this->opening) ?? 0;
            if ($opening !== 0) {
                Ledger::setOpening($account, $account->currency, $opening, Carbon::parse($this->opening_date));
            }
        });

        $this->reset('name', 'opening', 'usual_envelope_id');
        $this->adding = false;
        $this->dispatch('ledger-changed');
    }

    public function addEntity(): void
    {
        $this->entity_name = \App\Support\Name::clean($this->entity_name);
        $this->validate(array_intersect_key($this->rules(), array_flip(['entity_name', 'entity_kind'])));

        $entity = Entity::create(['name' => trim($this->entity_name), 'kind' => $this->entity_kind]);

        $this->entity_id ??= $entity->id;
        $this->reset('entity_name');
    }

    public function with(): array
    {
        return [
            'entities' => Entity::query()
                ->with(['accounts' => fn ($query) => $query->with('usualEnvelope')->orderBy('currency')->orderBy('name')])
                ->orderByRaw("case kind when 'personal' then 0 when 'business' then 1 else 2 end")
                ->orderBy('name')
                ->get(),
            'envelopes' => Envelope::query()->orderBy('name')->get(),
            'balances' => Balances::accounts(),
            'off' => \App\Support\Reconciliation::differences(),
            'count' => Account::query()->count(),
        ];
    }
}; ?>

<div class="grid gap-8">
    <header class="flex flex-wrap items-baseline justify-between gap-3">
        <h1>Accounts <span class="ml-1 text-sm font-normal text-slate-soft">{{ $count }}</span></h1>
        <div class="flex items-center gap-4">
            <a href="{{ route('connections') }}" class="text-sm text-slate underline-offset-2 hover:text-ink hover:underline" wire:navigate>Bank feeds</a>
            @unless ($adding)
                <flux:button variant="primary" size="sm" wire:click="$set('adding', true)">New account</flux:button>
            @endunless
        </div>
    </header>

    @if ($adding)
        <section aria-labelledby="new-account" class="rounded-md border border-rule bg-surface p-4">
            <h2 id="new-account" class="mb-4">New account</h2>

            @if ($entities->isEmpty())
                <p class="text-slate">First add who owns accounts, under Entities below: yourself, each business, the charity.</p>
            @else
                <form wire:submit="addAccount" class="grid gap-4 sm:grid-cols-2">
                    <flux:input wire:model="name" label="Name" placeholder="TD Chequing" autocomplete="off" />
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
                    <flux:select wire:model="currency" label="Currency">
                        @foreach (\App\Enums\Currency::cases() as $case)
                            <option value="{{ $case->value }}">{{ $case->value }} · {{ $case->getLabel() }}</option>
                        @endforeach
                    </flux:select>
                    <flux:select wire:model="usual_envelope_id" label="Usual envelope" description="Filled in for you when one of its transactions waits to be placed.">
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

                    <div class="flex gap-2 sm:col-span-2">
                        <flux:button variant="primary" type="submit">Add account</flux:button>
                        @if ($count > 0)
                            <flux:button variant="ghost" wire:click="$set('adding', false)">Cancel</flux:button>
                        @endif
                    </div>
                </form>
            @endif
        </section>
    @endif

    @if ($count > 0)
        <section aria-labelledby="all-accounts">
            <h2 id="all-accounts" class="sr-only">All accounts</h2>
            <div class="overflow-hidden rounded-md border border-rule bg-surface">
                <table class="w-full">
                    <thead>
                        <tr class="border-b border-rule text-xs text-slate">
                            <th scope="col" class="px-3.5 py-2 text-left font-medium">Account</th>
                            <th scope="col" class="hidden px-3.5 py-2 text-left font-medium desk:table-cell">Usual envelope</th>
                            <th scope="col" class="px-3.5 py-2 text-right font-medium">Balance</th>
                        </tr>
                    </thead>
                    @foreach ($entities as $entity)
                        @continue($entity->accounts->isEmpty())
                        <tbody>
                            <tr class="border-b border-rule">
                                <th scope="rowgroup" colspan="3" class="px-3.5 pb-1 pt-3 text-left text-xs font-medium text-slate">{{ $entity->name }}</th>
                            </tr>
                            @foreach ($entity->accounts as $account)
                                <tr class="border-b border-rule last:border-b-0 hover:bg-surface-2">
                                    <td class="px-3.5 py-2">
                                        <a href="{{ route('accounts.show', $account) }}" class="hover:underline" wire:navigate>{{ $account->name }}</a>
                                        <span class="ml-1.5 text-xs text-slate">{{ $account->kind->getLabel() }}</span>
                                        @if ($account->standing === \App\Enums\Standing::Provisional)
                                            <span class="ml-1.5 text-xs text-flag">Provisional</span>
                                        @endif
                                        @isset($off[$account->id])
                                            <span class="block text-xs text-flag">Off from the {{ $account->bank_connection_id ? 'bank' : 'statement' }} by {{ \App\Support\Money::format(abs($off[$account->id])) }}</span>
                                        @endisset
                                    </td>
                                    <td class="hidden px-3.5 py-2 text-slate desk:table-cell">{{ $account->usualEnvelope?->name ?? '–' }}</td>
                                    <td class="px-3.5 py-2 text-right"><x-money :cents="$balances[$account->id] ?? 0" :currency="$account->currency" /></td>
                                </tr>
                            @endforeach
                        </tbody>
                    @endforeach
                </table>
            </div>
        </section>
    @endif

    <section aria-labelledby="entities">
        <h2 id="entities" class="mb-1">Entities</h2>
        <p class="mb-3 text-sm text-slate">Who owns each account: you, each business, the charity.</p>

        @if ($entities->isNotEmpty())
            <ul class="mb-4 flex flex-wrap gap-2">
                @foreach ($entities as $entity)
                    <li class="rounded-sm border border-rule bg-surface px-2.5 py-1 text-sm">{{ $entity->name }} <span class="ml-1 text-xs text-slate">{{ $entity->kind->getLabel() }}</span></li>
                @endforeach
            </ul>
        @endif

        <form wire:submit="addEntity" class="flex flex-wrap items-end gap-3">
            <div class="min-w-48 flex-1"><flux:input wire:model="entity_name" label="Name" placeholder="Personal" autocomplete="off" /></div>
            <div class="w-40">
                <flux:select wire:model="entity_kind" label="Kind">
                    @foreach (\App\Enums\EntityKind::cases() as $case)
                        <option value="{{ $case->value }}">{{ $case->getLabel() }}</option>
                    @endforeach
                </flux:select>
            </div>
            <flux:button type="submit">Add entity</flux:button>
        </form>
    </section>
</div>
