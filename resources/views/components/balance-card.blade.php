{{-- One currency's balance check (.specs/design.md, Balance cards): all
     envelopes' Cash against all accounts. "✓ Balanced", or the amount still
     to place in --flag with a flagged border. No button: the action lives
     where the money waits. $check is one entry of Balances::check(). --}}
@props(['check'])

@php($balanced = $check['balanced'])
<div @class([
    'rounded-md border bg-surface px-[18px] py-4',
    'border-rule' => $balanced,
    'border-flag shadow-[inset_3px_0_var(--flag)]' => ! $balanced,
]) data-balance="{{ $check['currency']->value }}">
    <p class="text-xs font-medium text-slate">{{ $check['currency']->getLabel() }}</p>
    <p @class(['mb-2.5 mt-1 flex items-center gap-2 text-title font-medium tabular-nums tracking-tight', 'text-ok' => $balanced, 'text-flag' => ! $balanced])>
        @if ($balanced)
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" class="size-[18px] shrink-0" aria-hidden="true"><path d="M5 12l5 5 9-10" /></svg>
            Balanced
        @else
            {{-- Negative when spending is not yet taken from an envelope. --}}
            {{ \App\Support\Money::format($check['toPlace']) }} to place
        @endif
    </p>
    <dl class="flex gap-6 text-xs text-slate">
        <div><dt>Envelopes</dt><dd><x-money :cents="$check['envelopes']" class="text-ink" /></dd></div>
        <div><dt>Accounts</dt><dd><x-money :cents="$check['accounts']" class="text-ink" /></dd></div>
    </dl>
</div>
