{{-- Covering part of a payment out of a ma'aser envelope from another
     envelope (transactions.edit). --}}
<section aria-labelledby="cover-heading" class="grid gap-3 rounded-md border border-rule bg-surface p-4">
    <div>
        <h2 id="cover-heading">Cover part of it</h2>
        <p class="mt-1 text-sm text-slate">This pays out of ma'aser. To pay part of it from another envelope instead, give a percent or an amount and the envelope.</p>
    </div>

    @if ($coverable > 0)
        <div class="grid gap-3 sm:grid-cols-2">
            <div>
                <flux:input wire:model="cover" label="Cover" placeholder="25% or 40.00" autocomplete="off" class:input="font-mono" />
                <p class="mt-1.5 text-xs text-slate">Of <x-money :cents="$coverable" :currency="$currency" :tone="false" /> out of ma'aser. Blank covers nothing.</p>
            </div>
            <flux:select wire:model="cover_from" label="From">
                <option value="">Envelope…</option>
                @foreach ($envelopes as $envelope)
                    <option value="{{ $envelope->id }}">{{ $envelope->name }}</option>
                @endforeach
            </flux:select>
        </div>
    @endif

    @if ($covers->isNotEmpty())
        <ul class="border-t border-rule pt-2 text-sm" aria-label="Covered">
            @foreach ($covers as $move)
                @php($out = $move->postings->firstWhere('amount', '<', 0))
                <li class="flex flex-wrap items-baseline gap-x-3 py-1" wire:key="cover-{{ $move->id }}">
                    <span class="figure text-slate">{{ $move->date->format('M j') }}</span>
                    <a href="{{ route('moves.show', $move) }}" class="min-w-0 flex-1 hover:underline" wire:navigate>Covered from {{ $out?->envelope->name }}</a>
                    <x-money :cents="-$out?->amount" :currency="$out?->currency" :tone="false" />
                </li>
            @endforeach
        </ul>
    @endif
</section>
