{{-- Every envelope's Cash in CAD and USD, with Assets and Loans on wide
     screens once any envelope has them, and the total row. Shared by the
     Overview and Envelopes. $table is App\Support\Overview::envelopes(). --}}
@props(['table'])

@php
    ['envelopes' => $envelopes, 'cash' => $cash, 'holdings' => $holdings, 'totals' => $totals, 'assetTotals' => $assetTotals, 'hasAssets' => $hasAssets, 'hasLoans' => $hasLoans] = $table;
@endphp
<div class="overflow-hidden rounded-md border border-rule bg-surface">
    <table class="w-full">
        <thead>
            <tr class="border-b border-rule text-xs text-slate">
                <th scope="col" class="px-3.5 py-2 text-left font-medium">Envelope</th>
                <th scope="col" class="px-3.5 py-2 text-right font-medium">Cash CAD</th>
                <th scope="col" class="px-3.5 py-2 text-right font-medium">Cash USD</th>
                @if ($hasAssets)
                    <th scope="col" class="hidden px-3.5 py-2 text-right font-medium desk:table-cell">Assets</th>
                @endif
                @if ($hasLoans)
                    <th scope="col" class="hidden px-3.5 py-2 text-right font-medium desk:table-cell">Loans</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @foreach ($envelopes as $envelope)
                <tr class="border-b border-rule last:border-b-0 hover:bg-surface-2">
                    <td class="px-3.5 py-2">
                        <a href="{{ route('envelopes.show', $envelope) }}" class="hover:underline" wire:navigate>{{ $envelope->name }}</a>
                        @if ($envelope->standing === \App\Enums\Standing::Provisional)
                            <span class="ml-1.5 text-xs text-flag">Provisional</span>
                        @endif
                    </td>
                    <td class="px-3.5 py-2 text-right"><x-money :cents="$cash[$envelope->id]['CAD'] ?? null" /></td>
                    <td class="px-3.5 py-2 text-right"><x-money :cents="$cash[$envelope->id]['USD'] ?? null" /></td>
                    @if ($hasAssets)
                        <td class="hidden px-3.5 py-2 text-right desk:table-cell">
                            @forelse ($holdings[$envelope->id]['assets'] ?? [] as $code => $amount)
                                <span class="block"><x-money :cents="$amount" :currency="$code" /></span>
                            @empty
                                <x-money :cents="null" />
                            @endforelse
                        </td>
                    @endif
                    @if ($hasLoans)
                        <td class="hidden px-3.5 py-2 text-right desk:table-cell">
                            @forelse ($holdings[$envelope->id]['loans'] ?? [] as $code => $amount)
                                <span class="block"><span class="mr-1 text-xs text-slate">{{ $amount > 0 ? 'lent' : 'owed' }}</span><x-money :cents="abs($amount)" :currency="$code" :tone="false" /></span>
                            @empty
                                <x-money :cents="null" />
                            @endforelse
                        </td>
                    @endif
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr class="border-t border-rule-strong bg-surface-2 font-medium">
                <td class="px-3.5 py-2">In envelopes</td>
                <td class="px-3.5 py-2 text-right"><x-money :cents="$totals['CAD']" /></td>
                <td class="px-3.5 py-2 text-right"><x-money :cents="$totals['USD']" /></td>
                @if ($hasAssets)
                    <td class="hidden px-3.5 py-2 text-right desk:table-cell">
                        @foreach ($assetTotals as $code => $amount)
                            <span class="block"><x-money :cents="$amount" :currency="$code" /></span>
                        @endforeach
                    </td>
                @endif
                @if ($hasLoans)
                    <td class="hidden px-3.5 py-2 text-right desk:table-cell"><x-money :cents="null" /></td>
                @endif
            </tr>
        </tfoot>
    </table>
</div>
@if ($hasAssets || $hasLoans)
    <p class="mt-2 text-xs text-slate desk:hidden">Assets and loans are on each envelope's page.</p>
@endif
