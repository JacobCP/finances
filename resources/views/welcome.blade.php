{{-- The placeholder landing page. scripts/rename.sh deletes this file on a new
     clone and redirects `/` to the dashboard, so it is only ever seen in the
     starter itself. Built from tokens like every other screen. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen antialiased">
        <main class="mx-auto flex min-h-svh w-full max-w-2xl flex-col justify-center gap-10 px-6 py-16">
            <header>
                <p class="text-sm text-slate">Laravel starter</p>
                <h1 class="mt-2 text-3xl">{{ config('app.name', 'Laravel') }}</h1>
                <p class="mt-3 text-slate">
                    Accounts, a database, an admin panel, email, SMS and design tokens, already
                    wired together. Rename it and it is your app.
                </p>
            </header>

            <dl class="grid gap-3 sm:grid-cols-2">
                <div class="rounded-md border border-rule bg-surface px-4 py-3">
                    <dt class="text-sm font-medium text-ink">Sign in</dt>
                    <dd class="mt-1 text-sm text-slate">Livewire, Volt and Flux, with the auth screens already built.</dd>
                </div>
                <div class="rounded-md border border-rule bg-surface px-4 py-3">
                    <dt class="text-sm font-medium text-ink">Admin</dt>
                    <dd class="mt-1 text-sm text-slate">Filament at <span class="font-mono">/admin</span>, gated on one boolean.</dd>
                </div>
                <div class="rounded-md border border-rule bg-surface px-4 py-3">
                    <dt class="text-sm font-medium text-ink">Delivery</dt>
                    <dd class="mt-1 text-sm text-slate">Email and SMS that log instead of failing until you add keys.</dd>
                </div>
                <div class="rounded-md border border-rule bg-surface px-4 py-3">
                    <dt class="text-sm font-medium text-ink">Design</dt>
                    <dd class="mt-1 text-sm text-slate">One token file for colour and type, and a guard that keeps every screen on it. The look itself is yours to set.</dd>
                </div>
            </dl>

            @if (Route::has('login'))
                <div class="flex flex-wrap items-center gap-3">
                    @auth
                        <flux:button :href="route('dashboard')" variant="primary">Dashboard</flux:button>
                    @else
                        <flux:button :href="route('login')" variant="primary">Log in</flux:button>

                        @if (Route::has('register'))
                            <flux:button :href="route('register')" variant="filled">Create an account</flux:button>
                        @endif
                    @endauth
                </div>
            @endif

            <p class="text-sm text-slate-soft">
                Reading this in your own app? Run <span class="font-mono">scripts/rename.sh</span> —
                it deletes this page and sends <span class="font-mono">/</span> to the dashboard.
            </p>
        </main>

        @fluxScripts
    </body>
</html>
