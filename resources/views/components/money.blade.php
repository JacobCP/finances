{{-- A money figure (.specs/design.md, Tables): mono, red with a minus sign
     when negative, the currency after it when the column does not name it.
     Null is an empty cell, shown as a soft dash. A transaction's amount
     passes :tone="false": money out is not something wrong, so it keeps its
     minus sign but not the red, which is for a balance below zero. --}}
@props(['cents', 'currency' => null, 'tone' => true])

@if ($cents === null)
    <span {{ $attributes->merge(['class' => 'figure text-slate-soft']) }}>–</span>
@else
    <span {{ $attributes->class(['figure whitespace-nowrap', 'text-alert' => $tone && $cents < 0]) }}>{{ \App\Support\Money::format($cents) }}@if ($currency)<span class="currency">{{ $currency instanceof \App\Enums\Currency ? $currency->value : $currency }}</span>@endif</span>
@endif
