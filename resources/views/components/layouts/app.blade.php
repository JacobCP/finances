{{-- The app shell (.specs/design.md, Layout). Three columns on a wide screen:
     sidebar nav, main, accounts rail. Two between desk and wide, the rail
     under main. One on a phone, the nav a strip along the top with More.
     The command bar is the first thing in main on every page. --}}
@php
    $nav = \App\Support\Navigation::items();
    $user = auth()->user();
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen">
        <a href="#main" class="sr-only focus:not-sr-only focus:absolute focus:left-2 focus:top-2 focus:z-50 focus:rounded-sm focus:bg-surface focus:px-3 focus:py-2">Skip to content</a>

        <div class="flex min-h-screen flex-col desk:grid desk:grid-cols-[216px_minmax(0,1fr)] desk:grid-rows-[1fr_auto] wide:grid-cols-[216px_minmax(0,1fr)_304px] wide:grid-rows-1">
            {{-- Phone: a strip along the top. --}}
            <header class="flex items-center gap-0.5 overflow-x-auto border-b border-rule px-2 py-2 desk:hidden">
                <a href="{{ route('dashboard') }}" class="px-2 py-1.5 text-heading font-semibold" wire:navigate>{{ config('app.name') }}</a>

                @foreach (array_filter($nav, fn ($item) => $item['phone']) as $item)
                    @php($current = request()->routeIs($item['route'], $item['route'].'.*'))
                    <a
                        href="{{ route($item['route']) }}"
                        @class(['flex items-center gap-1.5 whitespace-nowrap rounded-sm px-2 py-1.5', 'bg-surface-2 font-medium text-ink' => $current, 'text-slate' => ! $current])
                        @if ($current) aria-current="page" @endif
                        wire:navigate
                    >
                        {{ $item['label'] }}
                        @if ($item['count'])
                            <span class="font-mono text-xs font-medium text-flag">{{ $item['count'] }}</span>
                        @endif
                    </a>
                @endforeach

                <flux:dropdown position="bottom" align="end" class="ml-auto">
                    <button type="button" class="whitespace-nowrap rounded-sm px-2 py-1.5 text-slate">More</button>

                    <flux:menu class="min-w-48 border-rule! bg-surface!">
                        @foreach (array_filter($nav, fn ($item) => ! $item['phone']) as $item)
                            <flux:menu.item :href="route($item['route'])" wire:navigate>{{ $item['label'] }}</flux:menu.item>
                        @endforeach
                        @if (array_filter($nav, fn ($item) => ! $item['phone']))
                            <flux:menu.separator />
                        @endif
                        <flux:menu.item :href="route('settings.profile')" wire:navigate>Settings</flux:menu.item>
                        @if ($user->is_admin)
                            <flux:menu.item href="/admin">Admin</flux:menu.item>
                        @endif
                        <form method="POST" action="{{ route('logout') }}" class="w-full">
                            @csrf
                            <flux:menu.item as="button" type="submit" class="w-full">Sign out</flux:menu.item>
                        </form>
                    </flux:menu>
                </flux:dropdown>
            </header>

            {{-- Desk: the sidebar. --}}
            <aside class="hidden border-r border-rule px-2 py-4 desk:row-span-2 desk:flex desk:flex-col wide:row-span-1">
                <nav aria-label="Main" class="sticky top-4 flex flex-col gap-0.5">
                    <a href="{{ route('dashboard') }}" class="px-2.5 pb-4 pt-0.5 text-heading font-semibold" wire:navigate>{{ config('app.name') }}</a>

                    @foreach ($nav as $item)
                        @php($current = request()->routeIs($item['route'], $item['route'].'.*'))
                        <a
                            href="{{ route($item['route']) }}"
                            @class(['flex items-center gap-2.5 rounded-sm px-2.5 py-1.5 hover:bg-surface-2 hover:text-ink', 'bg-surface-2 font-medium text-ink' => $current, 'text-slate' => ! $current])
                            @if ($current) aria-current="page" @endif
                            wire:navigate
                        >
                            <x-shell.icon :name="$item['icon']" />
                            {{ $item['label'] }}
                            @if ($item['count'])
                                <span class="ml-auto font-mono text-xs font-medium text-flag">{{ $item['count'] }}</span>
                            @endif
                        </a>
                    @endforeach
                </nav>

                <div class="sticky bottom-4 mt-auto flex flex-col gap-0.5 border-t border-rule pt-3">
                    <p class="truncate px-2.5 pb-1 text-xs text-slate">{{ $user->name }}</p>
                    @php($current = request()->routeIs('settings.*'))
                    <a
                        href="{{ route('settings.profile') }}"
                        @class(['flex items-center gap-2.5 rounded-sm px-2.5 py-1.5 hover:bg-surface-2 hover:text-ink', 'bg-surface-2 font-medium text-ink' => $current, 'text-slate' => ! $current])
                        wire:navigate
                    >
                        <x-shell.icon name="settings" /> Settings
                    </a>
                    @if ($user->is_admin)
                        <a href="/admin" class="flex items-center gap-2.5 rounded-sm px-2.5 py-1.5 text-slate hover:bg-surface-2 hover:text-ink">
                            <x-shell.icon name="admin" /> Admin
                        </a>
                    @endif
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" class="flex w-full items-center gap-2.5 rounded-sm px-2.5 py-1.5 text-left text-slate hover:bg-surface-2 hover:text-ink">
                            <x-shell.icon name="logout" /> Sign out
                        </button>
                    </form>
                </div>
            </aside>

            <main id="main" class="flex-1 w-full min-w-0 max-w-[1000px] px-4 pb-10 pt-4 desk:px-8 desk:pb-14">
                <livewire:command-bar />

                <div class="mt-6">
                    {{ $slot }}
                </div>
            </main>

            <livewire:accounts-rail />
        </div>

        @fluxScripts
    </body>
</html>
