{{-- The ma'aser panel on a transaction with income (transactions.edit):
     what is due, what was set aside, and where saving sets the rest. --}}
<section aria-labelledby="maaser-heading" class="grid gap-3 rounded-md border border-rule bg-surface p-4">
    <div class="flex flex-wrap items-baseline justify-between gap-3">
        <h2 id="maaser-heading">Ma'aser</h2>
        @if ($maaser)
            <p class="text-sm text-slate">
                <span class="text-ink">Due <x-money :cents="$maaser['due']" :currency="$currency" /></span>
                @if ($maaser['custom'])
                    · a custom amount
                @elseif ($maaser['rate'] !== null)
                    · {{ \App\Support\Maaser::formatRate($maaser['rate']) }} of <x-money :cents="$maaser['income'] - $maaser['deduction']" />
                @else
                    · at each part's rate
                @endif
                @if ($maaser['deduction'])
                    after taking off <x-money :cents="$maaser['deduction']" />
                @endif
            </p>
        @endif
    </div>

    @if ($entry && $maaser)
        <p class="text-sm" role="status">
            Taken <x-money :cents="$maaser['taken']" :currency="$currency" :tone="false" />
            ·
            @if ($maaser['left'] > 0)
                <span class="text-flag"><x-money :cents="$maaser['left']" :currency="$currency" :tone="false" /> still to take</span>
            @elseif ($maaser['left'] < 0)
                <x-money :cents="-$maaser['left']" :currency="$currency" :tone="false" /> taken beyond what is due
            @else
                <span class="text-ok">✓ All taken</span>
            @endif
        </p>
    @endif

    @if ($maaser)
        @if ($maaserEnvelopes->isEmpty())
            <p class="text-sm text-slate">Mark the envelope that holds ma'aser on <a href="{{ route('maaser') }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>the Ma'aser page</a>, and saving will set it aside there.</p>
        @else
            <div class="grid gap-3 sm:grid-cols-2">
                <flux:select wire:model="maaser_into" label="Set aside into">
                    @foreach ($maaserEnvelopes as $envelope)
                        <option value="{{ $envelope->id }}">{{ $envelope->name }}</option>
                    @endforeach
                </flux:select>
                <div>
                    <flux:input wire:model="maaser_set_aside" label="Amount to set aside" :placeholder="$entry ? '0.00' : \App\Support\Money::input(max(0, $maaser['left']))" inputmode="decimal" autocomplete="off" class:input="font-mono" />
                    <p class="mt-1.5 text-xs text-slate">{{ $entry ? 'Blank sets nothing aside now.' : 'Blank sets aside all that is due. Type less to leave the rest still to take.' }}</p>
                </div>
            </div>
        @endif
    @endif

    @if ($setAsides->isNotEmpty())
        <ul class="border-t border-rule pt-2 text-sm" aria-label="Set aside">
            @foreach ($setAsides as $move)
                @php($in = $move->postings->firstWhere('amount', '>', 0))
                <li class="flex flex-wrap items-baseline gap-x-3 py-1" wire:key="set-aside-{{ $move->id }}">
                    <span class="figure text-slate">{{ $move->date->format('M j') }}</span>
                    <a href="{{ route('moves.show', $move) }}" class="min-w-0 flex-1 hover:underline" wire:navigate>Set aside into {{ $in?->envelope->name }}</a>
                    <x-money :cents="$in?->amount" :currency="$in?->currency" :tone="false" />
                </li>
            @endforeach
        </ul>
    @endif

    @if ($entry && $maaser)
        <p class="text-xs text-slate"><a href="{{ route('maaser.show', $entry) }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>Change the rate, take off a deduction or give a custom amount</a></p>
    @endif
</section>
