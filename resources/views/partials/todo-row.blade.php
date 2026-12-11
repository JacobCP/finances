{{-- One to-do on the list: a box to tick, the title with what it points at,
     the due day (flagged when due this week, red with "overdue" when past),
     and Edit and Delete. --}}
@php
    $link = $todo->link();
    $overdue = ! $todo->done_on && $todo->due_on && $todo->due_on->lt($today);
    $soon = ! $todo->done_on && $todo->due_on && ! $overdue && $todo->due_on->lte($today->copy()->addDays(7));
@endphp
<li class="flex items-start gap-3 border-t border-rule px-3.5 py-2.5 first:border-t-0" wire:key="todo-{{ $todo->id }}" data-todo="{{ $todo->id }}">
    <input type="checkbox" class="mt-1 size-4 accent-[var(--signal)]" wire:click="toggle({{ $todo->id }})" @checked($todo->done_on) aria-label="{{ $todo->done_on ? 'Mark not done' : 'Mark done' }}: {{ $todo->title }}">
    <div class="min-w-0 flex-1">
        <p @class(['text-slate line-through' => $todo->done_on])>{{ $todo->title }}</p>
        @if ($link)
            <p class="text-xs text-slate"><a href="{{ $link['url'] }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>{{ $link['label'] }}</a></p>
        @endif
    </div>
    <div class="shrink-0 text-right">
        @if ($todo->done_on)
            <p class="figure text-xs text-slate">Done {{ $todo->done_on->format('M j') }}</p>
        @elseif ($todo->due_on)
            <p @class(['figure', 'text-alert' => $overdue, 'text-flag' => $soon, 'text-slate' => ! $overdue && ! $soon])>{{ $todo->due_on->format('M j') }}@if ($overdue)<span class="ml-1 font-sans text-xs">overdue</span>@endif</p>
        @endif
        <p class="mt-0.5 flex justify-end gap-3 text-xs text-slate">
            @unless ($todo->done_on)
                <button type="button" wire:click="edit({{ $todo->id }})" class="underline-offset-2 hover:text-ink hover:underline">Edit</button>
            @endunless
            <button type="button" wire:click="delete({{ $todo->id }})" wire:confirm="Delete “{{ $todo->title }}”?" class="underline-offset-2 hover:text-ink hover:underline">Delete</button>
        </p>
    </div>
</li>
