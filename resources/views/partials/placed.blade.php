{{-- Where an entry's money went: its envelope, "Split 3" for several, or
     that it still waits to be placed. Expects $entry with postings.envelope
     loaded. --}}
@php
    $inLine = $entry->combined_id !== null;
    $placed = $entry->postings->whereNotNull('envelope_id')->where('bucket', \App\Enums\Bucket::Cash);
    $toPlace = $entry->kind->isPlacedLikeATransaction() ? $entry->toPlace() : 0;
@endphp
@if ($inLine && $entry->combinedLine?->kind === \App\Enums\EntryKind::Transfer)
    <a href="{{ route('transfers.show', $entry->combined_id) }}" class="hover:text-ink hover:underline" wire:navigate>Transfer</a>
@elseif ($inLine)
    <a href="{{ route('combined.show', $entry->combined_id) }}" class="hover:text-ink hover:underline" wire:navigate>In a combined line</a>
@elseif ($placed->count() === 1)
    {{ $placed->first()->envelope->name }}
@elseif ($placed->count() > 1)
    Split {{ $placed->count() }}
@endif
@if ($toPlace !== 0)
    @if ($placed->isEmpty())
        <span class="text-flag">Not placed yet</span>
    @elseif ($toPlace * $entry->postings->whereNotNull('account_id')->sum('amount') > 0)
        <span class="text-flag">· {{ \App\Support\Money::format(abs($toPlace)) }} left to place</span>
    @else
        <span class="text-alert">· {{ \App\Support\Money::format(abs($toPlace)) }} placed beyond the amount</span>
    @endif
@endif
