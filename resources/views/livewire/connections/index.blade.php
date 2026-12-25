<?php

use App\Enums\AccountKind;
use App\Enums\BankProvider;
use App\Enums\ConnectionStatus;
use App\Enums\Currency;
use App\Enums\InvestmentAccess;
use App\Enums\Standing;
use App\Jobs\RemovePlaidItem;
use App\Jobs\SyncBankConnection;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\Entity;
use App\Support\Bank\BankError;
use App\Support\Bank\PlaidClient;
use App\Support\Bank\SimpleFinClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/*
 * Bank feeds: Plaid first, SimpleFIN Bridge when Plaid refuses or a bank
 * won't connect (.specs/finances.md). Each bank login is a connection; each
 * account the bank holds is tied to one of Jacob's accounts, made new, or
 * left out. An account takes nothing dated before its "take from" day, so a
 * feed never runs over an opening balance. Syncs run on the queue every
 * four hours, and on Sync now.
 */
new #[Title('Bank feeds · Finances')] class extends Component {
    public string $setup_token = '';

    /** @var array<string, array{account: string, entity_id: int|string|null, from: string}> keyed "{connection}:{bank account}" */
    public array $mapping = [];

    public ?string $said = null;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'setup_token' => ['required', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'setup_token.required' => 'Paste the setup token from the SimpleFIN Bridge.',
            'setup_token.max' => 'That is longer than a setup token. Copy the token alone.',
        ];
    }

    /** For Plaid Link: a token to open it with, or null with the reason shown. */
    public function linkToken(?int $reconnect = null, bool $investments = false): ?string
    {
        $this->resetErrorBag('plaid');
        $connection = $reconnect ? BankConnection::query()->where('provider', BankProvider::Plaid)->find($reconnect) : null;

        try {
            return app(PlaidClient::class)->linkToken((string) auth()->id(), $connection?->credentials, $investments);
        } catch (BankError $error) {
            $this->addError('plaid', $error->getMessage());

            return null;
        }
    }

    /** Plaid Link finished with a new bank: keep its token and list its accounts. */
    public function linked(string $publicToken, string $institution = ''): void
    {
        $this->resetErrorBag('plaid');
        if ($publicToken === '' || strlen($publicToken) > 200) {
            $this->addError('plaid', 'Plaid did not finish. Try Connect with Plaid again.');

            return;
        }

        try {
            $plaid = app(PlaidClient::class);
            $item = $plaid->exchange($publicToken);
            $bank = $plaid->look($item['access_token']);
        } catch (BankError $error) {
            $this->addError('plaid', $error->getMessage());

            return;
        }

        BankConnection::query()->updateOrCreate(['item_id' => $item['item_id']], [
            'provider' => BankProvider::Plaid,
            'institution' => mb_substr(trim($institution), 0, 100) ?: 'Bank',
            'credentials' => $item['access_token'],
            'feed_accounts' => $bank['accounts'],
            'investments' => $bank['investments'],
            'status' => ConnectionStatus::Connected,
            'last_error' => null,
        ]);

        $this->said = 'Connected. Tie each account below to one of yours, and its transactions start coming in.';
    }

    /** Plaid Link finished signing an existing bank in again. */
    public function reconnected(int $id): void
    {
        $connection = BankConnection::query()->find($id);
        if (! $connection) {
            return;
        }

        $connection->update(['status' => ConnectionStatus::Connected, 'last_error' => null]);
        SyncBankConnection::dispatch($connection->id);
        $this->said = "Signed in again at {$connection->institution}. A sync is on its way.";
    }

    public function addSimpleFin(): void
    {
        $this->said = null;
        $this->setup_token = trim($this->setup_token);
        $this->validate();

        try {
            $client = app(SimpleFinClient::class);
            $accessUrl = $client->claim($this->setup_token);
            $accounts = $client->fetch($accessUrl, now()->subDays(1))->accounts;
        } catch (BankError $error) {
            $this->addError('setup_token', $error->getMessage());

            return;
        }

        BankConnection::create([
            'provider' => BankProvider::SimpleFin,
            'institution' => 'SimpleFIN Bridge',
            'credentials' => $accessUrl,
            'feed_accounts' => $accounts,
            'status' => ConnectionStatus::Connected,
        ]);

        $this->reset('setup_token');
        $this->said = 'Connected to SimpleFIN. Tie each account below to one of yours.';
    }

    /** Tie one of the bank's accounts to one of Jacob's, a new one, or leave it out. */
    public function bringIn(int $connectionId, string $feedId): void
    {
        $this->said = null;
        $key = "$connectionId:$feedId";
        $connection = BankConnection::query()->findOrFail($connectionId);
        $feed = $connection->feedAccount($feedId);
        if (! $feed) {
            return;
        }

        $choice = $this->mapping[$key] ?? [];
        $pick = (string) ($choice['account'] ?? 'new');

        if ($pick === 'ignore') {
            $connection->update(['ignored' => array_values(array_unique([...($connection->ignored ?? []), $feedId]))]);
            unset($this->mapping[$key]);

            return;
        }

        $from = (string) ($choice['from'] ?? '');
        if (strtotime($from) === false || $from === '') {
            $this->addError("mapping.$key.from", 'Give the first day to take transactions from, such as today.');

            return;
        }

        $currency = Currency::tryFrom((string) $feed['currency']);

        if ($pick === 'new') {
            if (! $currency) {
                $this->addError("mapping.$key.account", 'The bank did not say this account is in CAD or USD. Make the account under Accounts first, then tie it here.');

                return;
            }
            $entityId = Entity::query()->whereKey((int) ($choice['entity_id'] ?? 0))->value('id');
            if (! $entityId) {
                $this->addError("mapping.$key.entity_id", 'Pick who owns it. Add an entity under Accounts if it is not listed.');

                return;
            }

            DB::transaction(function () use ($connection, $feed, $feedId, $currency, $entityId, $from) {
                // Account names are unique ignoring case and spaces, since
                // the command bar finds an account by its name.
                $taken = Account::query()->pluck('name')->map(fn ($n) => \App\Support\Name::key($n))->flip();
                $base = mb_substr(\App\Support\Name::clean($feed['name'].($feed['mask'] ? ' '.$feed['mask'] : '')), 0, 80);
                $name = $base;
                for ($n = 1; isset($taken[\App\Support\Name::key($name)]); $n++) {
                    $name = $n === 1 ? $base.' ('.mb_substr((string) $connection->institution, 0, 15).')' : $base.' '.$n;
                }
                Account::create([
                    'entity_id' => $entityId,
                    'name' => mb_substr($name, 0, 100),
                    'kind' => match ($feed['type']) {
                        'credit' => AccountKind::Card,
                        'investment' => AccountKind::Brokerage,
                        default => AccountKind::Bank,
                    },
                    'currency' => $currency,
                    'standing' => Standing::Provisional,
                    'bank_connection_id' => $connection->id,
                    'feed_account_id' => $feedId,
                    'feed_from' => Carbon::parse($from)->toDateString(),
                ]);
            });
        } else {
            $account = Account::query()->whereNull('bank_connection_id')->find((int) $pick);
            if (! $account) {
                $this->addError("mapping.$key.account", 'That account is gone or already has a feed. Pick another.');

                return;
            }
            if ($currency && $account->currency !== $currency) {
                $this->addError("mapping.$key.account", "The bank keeps this one in {$currency->value}, and {$account->name} is in {$account->currency->value}. Pick an account in {$currency->value}, or make a new one.");

                return;
            }
            $account->update(['bank_connection_id' => $connection->id, 'feed_account_id' => $feedId, 'feed_from' => Carbon::parse($from)->toDateString()]);
        }

        // Start from the beginning, so the new account gets its history:
        // Plaid from no cursor, SimpleFIN from the earliest Take from. Lines
        // already here are skipped by their keys.
        // One statement, so a sync running now sees the reset whole.
        $connection->update(['cursor' => null, 'last_synced_at' => null, 'investments_synced_at' => null, 'resets' => DB::raw('resets + 1')]);
        SyncBankConnection::dispatch($connection->id);
        unset($this->mapping[$key]);
        $this->said = 'Tied. Its transactions arrive with the sync now running: through your rules, or in Review.';
        $this->dispatch('ledger-changed');
    }

    /** Stop feeding one account. Its transactions stay. */
    public function stopFeed(int $accountId): void
    {
        $account = Account::query()->whereNotNull('bank_connection_id')->find($accountId);
        $account?->update(['bank_connection_id' => null, 'feed_account_id' => null]);
        $this->said = $account ? "{$account->name} no longer gets its bank feed. Its transactions stay." : null;
    }

    public function syncNow(int $id): void
    {
        $connection = BankConnection::query()->find($id);
        if (! $connection) {
            return;
        }

        SyncBankConnection::dispatch($connection->id);
        $this->said = "Syncing {$connection->institution}. New transactions show up in Review in a minute or so.";
    }

    public function remove(int $id): void
    {
        $connection = BankConnection::query()->find($id);
        if (! $connection) {
            return;
        }

        $token = $connection->provider === BankProvider::Plaid ? $connection->credentials : null;
        $name = $connection->institution;
        $connection->delete();

        if ($token !== null) {
            RemovePlaidItem::dispatch($token);
        }

        $this->said = "Removed {$name}. Its accounts and their transactions stay; they just stop syncing.";
    }

    public function with(): array
    {
        $connections = BankConnection::query()->with(['accounts' => fn ($q) => $q->orderBy('name')])->orderBy('institution')->get();
        // Personal first, as the accounts list orders them.
        $entities = Entity::query()->orderByRaw("case kind when 'personal' then 0 when 'business' then 1 else 2 end")->orderBy('name')->get();
        $today = now(config('finances.timezone'))->toDateString();

        foreach ($connections as $connection) {
            foreach ($connection->unmapped() as $feed) {
                $this->mapping["{$connection->id}:{$feed['id']}"] ??= ['account' => $feed['type'] === 'investment' && $connection->investments === InvestmentAccess::Unsupported ? 'ignore' : 'new', 'entity_id' => $entities->first()?->id, 'from' => $today];
            }
        }

        return [
            'connections' => $connections,
            'entities' => $entities,
            'unfed' => Account::query()->whereNull('bank_connection_id')->orderBy('name')->get(),
            'plaidReady' => PlaidClient::configured(),
        ];
    }
}; ?>

<div class="grid gap-8" x-data="{ trouble: '', opening: false }" x-on:plaid-trouble.window="trouble = $event.detail" x-init="window.plaidLink?.resume($wire)">
    <header>
        <p class="text-xs text-slate"><a href="{{ route('accounts') }}" class="hover:text-ink" wire:navigate>Accounts</a></p>
        <div class="mt-1 flex flex-wrap items-baseline justify-between gap-3">
            <h1>Bank feeds <span class="ml-1 text-sm font-normal text-slate-soft">{{ $connections->count() }}</span></h1>
            @if ($plaidReady)
                <flux:button variant="primary" size="sm" x-on:click="opening = true; window.plaidLink.open($wire).finally(() => opening = false)" x-bind:disabled="opening">Connect with Plaid</flux:button>
            @endif
        </div>
    </header>

    @if ($said)
        <p class="text-sm text-slate" role="status">{{ $said }}</p>
    @endif
    <p class="text-sm text-alert" role="alert" x-cloak x-show="trouble" x-text="trouble"></p>
    @error('plaid')
        <p class="text-sm text-alert" role="alert">{{ $message }}</p>
    @enderror

    @if ($connections->isEmpty())
        <p class="rounded-md border border-rule bg-surface px-3.5 py-2.5 text-slate">No bank is connected yet. {{ $plaidReady ? 'Connect with Plaid above,' : 'Plaid is not set up on this server yet, so' }} or paste a SimpleFIN token below. Files can be imported for any account either way.</p>
    @endif

    @foreach ($connections as $connection)
        @php($unmapped = $connection->unmapped())
        <section aria-labelledby="connection-{{ $connection->id }}" class="overflow-hidden rounded-md border bg-surface {{ $connection->status === ConnectionStatus::Connected ? 'border-rule' : 'border-flag' }}" wire:key="connection-{{ $connection->id }}">
            <div class="flex flex-wrap items-baseline justify-between gap-3 border-b border-rule px-3.5 py-2.5">
                <div class="min-w-0">
                    <h2 id="connection-{{ $connection->id }}" class="truncate">{{ $connection->institution }}</h2>
                    <p class="text-xs text-slate">
                        {{ $connection->provider->getLabel() }} ·
                        @if ($connection->status === ConnectionStatus::Connected)
                            <span class="text-ok">Connected</span>
                        @else
                            <span class="text-flag">{{ $connection->status->getLabel() }}</span>
                        @endif
                        · {{ $connection->last_synced_at ? 'synced '.$connection->last_synced_at->diffForHumans() : 'not synced yet' }}
                    </p>
                </div>
                <div class="flex items-center gap-3 text-sm">
                    @if ($connection->status === ConnectionStatus::Expired && $connection->provider === BankProvider::Plaid && $plaidReady)
                        <flux:button size="sm" variant="primary" x-on:click="opening = true; window.plaidLink.open($wire, {{ $connection->id }}).finally(() => opening = false)" x-bind:disabled="opening">Sign in again</flux:button>
                    @elseif ($connection->accounts->isNotEmpty())
                        <flux:button size="sm" wire:click="syncNow({{ $connection->id }})">Sync now</flux:button>
                    @endif
                    <button type="button" wire:click="remove({{ $connection->id }})" wire:confirm="Remove {{ $connection->institution }}? Its accounts and transactions stay; they stop syncing." class="text-slate underline underline-offset-2 hover:text-ink">Remove</button>
                </div>
            </div>

            @if ($connection->last_error)
                <p class="border-b border-rule px-3.5 py-2 text-sm text-flag" role="alert">{{ $connection->last_error }}</p>
            @endif

            @if ($connection->wantsInvestmentAccess() && $plaidReady)
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-rule px-3.5 py-2">
                    <p class="min-w-0 flex-1 basis-64 text-sm text-slate">Allow {{ $connection->institution }} to share your investment account's cash transactions. It uses no new Plaid login. Keep every account ticked, or its feed stops.</p>
                    <flux:button size="sm" variant="primary" x-on:click="opening = true; window.plaidLink.open($wire, {{ $connection->id }}, true).finally(() => opening = false)" x-bind:disabled="opening">Allow cash transactions</flux:button>
                </div>
            @endif

            @if ($connection->accounts->isNotEmpty())
                <ul aria-label="Accounts fed by {{ $connection->institution }}">
                    @foreach ($connection->accounts as $account)
                        @php($feed = $connection->feedAccount((string) $account->feed_account_id))
                        <li class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 border-b border-rule px-3.5 py-2 last:border-b-0" wire:key="fed-{{ $account->id }}">
                            <span class="min-w-0">
                                <a href="{{ route('accounts.show', $account) }}" class="hover:underline" wire:navigate>{{ $account->name }}</a>
                                <span class="block text-xs text-slate">From the bank's {{ $feed['name'] ?? 'account' }}{{ ($feed['mask'] ?? null) ? ' ··'.$feed['mask'] : '' }} · taking from <span class="figure">{{ $account->feed_from?->format('M j, Y') ?? 'the start' }}</span></span>
                            </span>
                            <span class="flex items-baseline gap-3">
                                @if (($feed['balance'] ?? null) !== null)
                                    <span class="text-xs text-slate">Bank says{{ ($feed['type'] ?? null) === 'investment' ? ' cash' : '' }} <x-money :cents="$feed['balance']" :currency="$account->currency" /></span>
                                @endif
                                <button type="button" wire:click="stopFeed({{ $account->id }})" wire:confirm="Stop the feed for {{ $account->name }}? Its transactions stay." class="text-xs text-slate underline underline-offset-2 hover:text-ink">Stop feed</button>
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif

            @if ($unmapped !== [])
                <div class="border-t border-rule bg-surface-2 px-3.5 py-2 text-sm text-slate">The bank holds {{ count($unmapped) }} {{ count($unmapped) === 1 ? 'account' : 'accounts' }} not brought in yet.</div>
                <ul aria-label="Accounts to bring in from {{ $connection->institution }}">
                    @foreach ($unmapped as $feed)
                        @php($key = $connection->id.':'.$feed['id'])
                        <li class="grid gap-3 border-t border-rule px-3.5 py-3 desk:grid-cols-[minmax(0,1fr)_12rem_10rem_9rem_auto] desk:items-end" wire:key="feed-{{ $key }}">
                            <div class="min-w-0">
                                <p class="truncate">{{ $feed['name'] }}{{ $feed['mask'] ? ' ··'.$feed['mask'] : '' }}</p>
                                <p class="text-xs text-slate">{{ $feed['currency'] ?? 'Currency not given' }}@if ($feed['balance'] !== null) · bank says{{ $feed['type'] === 'investment' ? ' cash' : '' }} <x-money :cents="$feed['balance']" /> @endif</p>
                                @if ($feed['type'] === 'investment')
                                    <p class="text-xs text-slate">{{ $connection->investments === InvestmentAccess::Unsupported ? 'This bank does not share investment transactions. Leave it out, and keep its cash by hand under Accounts.' : 'Investment account: only its cash comes in, never what the investments are worth.' }}</p>
                                @endif
                            </div>
                            <flux:select size="sm" wire:model.live="mapping.{{ $key }}.account" label="Bring into" aria-label="Bring {{ $feed['name'] }} into">
                                <option value="new">A new account</option>
                                @foreach ($unfed->where('currency.value', $feed['currency'] ?? '') as $account)
                                    <option value="{{ $account->id }}">{{ $account->name }}</option>
                                @endforeach
                                <option value="ignore">Leave it out</option>
                            </flux:select>
                            @if (($mapping[$key]['account'] ?? 'new') === 'new')
                                <flux:select size="sm" wire:model="mapping.{{ $key }}.entity_id" label="Owned by">
                                    @foreach ($entities as $entity)
                                        <option value="{{ $entity->id }}">{{ $entity->name }}</option>
                                    @endforeach
                                </flux:select>
                            @else
                                <span class="hidden desk:block"></span>
                            @endif
                            @if (($mapping[$key]['account'] ?? 'new') !== 'ignore')
                                <flux:input size="sm" type="date" wire:model="mapping.{{ $key }}.from" label="Take from" />
                            @else
                                <span class="hidden desk:block"></span>
                            @endif
                            <flux:button size="sm" variant="primary" wire:click="bringIn({{ $connection->id }}, {{ Js::from($feed['id']) }})">{{ ($mapping[$key]['account'] ?? 'new') === 'ignore' ? 'Leave out' : 'Bring in' }}</flux:button>
                            @foreach (['account', 'entity_id', 'from'] as $field)
                                @error("mapping.$key.$field")
                                    <p class="text-sm text-alert desk:col-span-5" role="alert">{{ $message }}</p>
                                @enderror
                            @endforeach
                        </li>
                    @endforeach
                </ul>
                <p class="border-t border-rule px-3.5 py-2 text-xs text-slate">Take from the day after the opening balance you set, so nothing is counted twice. Nothing before that day comes in.</p>
            @endif
        </section>
    @endforeach

    <section aria-labelledby="simplefin-heading" class="rounded-md border border-rule bg-surface p-4">
        <h2 id="simplefin-heading" class="mb-1">Connect through SimpleFIN</h2>
        <p class="mb-4 text-sm text-slate">For a bank Plaid can't reach. Make a setup token in the SimpleFIN Bridge and paste it here. It works once.</p>
        <form wire:submit="addSimpleFin" class="grid gap-3 sm:grid-cols-[1fr_auto] sm:items-end">
            <flux:input wire:model="setup_token" label="Setup token" placeholder="aHR0cHM6Ly9…" autocomplete="off" class:input="font-mono" />
            <flux:button type="submit">Connect</flux:button>
        </form>
    </section>

    @unless ($plaidReady)
        <p class="text-xs text-slate">Plaid is not set up on this server. Once PLAID_CLIENT_ID and PLAID_SECRET are in the environment, a Connect with Plaid button appears here.</p>
    @endunless
</div>
