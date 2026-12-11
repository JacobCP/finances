@props([
    'title',
    'description' => null,
])

<div class="flex w-full flex-col gap-1">
    <h1>{{ $title }}</h1>
    @if ($description)
        <p class="text-slate">{{ $description }}</p>
    @endif
</div>
