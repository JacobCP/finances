<?php

use App\Enums\Currency;
use App\Models\Entity;
use App\Support\Balances;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/*
 * The accounts rail (.specs/design.md, Components): every account's balance,
 * always in view. Grouped by entity, totals per currency at the foot on
 * --surface-2. It redraws when the command bar records an entry. The line
 * about bank feeds arrives with the feeds.
 */
new class extends Component {
    #[On('ledger-changed')]
    public function refresh(): void {}

    public function with(): array
    {
        $balances = Balances::accounts();
        $entities = Entity::query()
            ->with(['accounts' => fn ($query) => $query->orderBy('currency')->orderBy('name')])
            ->whereHas('accounts')
            ->orderByRaw("case kind when 'personal' then 0 when 'business' then 1 else 2 end")
            ->orderBy('name')
            ->get();

        $totals = [];
        foreach ($entities as $entity) {
            foreach ($entity->accounts as $account) {
                $totals[$account->currency->value] = ($totals[$account->currency->value] ?? 0) + ($balances[$account->id] ?? 0);
            }
        }

        return [
            'entities' => $entities,
            'balances' => $balances,
            'totals' => array_filter(
                array_map(fn (Currency $c) => $totals[$c->value] ?? null, array_combine(array_column(Currency::cases(), 'value'), Currency::cases())),
                fn ($total) => $total !== null,
            ),
        ];
    }
}; ?>

<aside aria-labelledby="rail-heading" class="border-t border-rule bg-surface px-4 py-4 desk:col-start-2 desk:px-8 wide:col-start-3 wide:border-l wide:border-t-0 wide:px-5">
    <div class="wide:sticky wide:top-4">
        <h2 id="rail-heading" class="mb-2">Accounts</h2>

        @if ($entities->isEmpty())
            <p class="text-slate">No accounts yet.</p>
            <p class="mt-1 text-xs text-slate">
                @if (Route::has('accounts'))
                    <a href="{{ route('accounts') }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>Add an account</a> and it shows here with its balance.
                @else
                    Each account you add shows here with its balance.
                @endif
            </p>
        @else
            @foreach ($entities as $entity)
                <h3 class="mb-1 mt-4 first-of-type:mt-2">{{ $entity->name }}</h3>
                <ul>
                    @foreach ($entity->accounts as $account)
                        @php($balance = $balances[$account->id] ?? 0)
                        <li>
                            <a href="{{ route('accounts.show', $account) }}" class="-mx-1.5 flex items-baseline justify-between gap-2 rounded-xs px-1.5 py-1 hover:bg-surface-2" wire:navigate>
                                <span class="min-w-0 truncate">{{ $account->name }}</span>
                                <span @class(['figure whitespace-nowrap', 'text-alert' => $balance < 0])>{{ \App\Support\Money::format($balance) }}<span class="currency">{{ $account->currency->value }}</span></span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endforeach

            <dl class="-mx-2.5 mt-3 rounded-b-sm border-t border-rule-strong bg-surface-2 px-2.5 py-1.5 font-medium">
                @foreach ($totals as $code => $total)
                    <div class="flex items-baseline justify-between gap-2 py-1">
                        <dt>@if ($loop->first) All accounts @else <span class="sr-only">All accounts</span> @endif</dt>
                        <dd @class(['figure', 'text-alert' => $total < 0])>{{ \App\Support\Money::format($total) }}<span class="currency">{{ $code }}</span></dd>
                    </div>
                @endforeach
            </dl>
        @endif
    </div>
</aside>
