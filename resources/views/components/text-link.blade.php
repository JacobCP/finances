<a
    {{ $attributes->merge(['class' => 'underline text-sm text-signal decoration-rule-strong underline-offset-2 duration-300 ease-out hover:decoration-signal']) }}
    wire:navigate
>
    {{ $slot }}
</a>
