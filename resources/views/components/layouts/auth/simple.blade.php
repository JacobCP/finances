{{-- Signed-out pages: one quiet panel, the app's name above it. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen">
        <main class="flex min-h-svh flex-col items-center px-4 pt-[12vh] pb-10 desk:pt-[18vh]">
            <div class="w-full max-w-sm">
                <p class="mb-4 px-1 text-heading font-semibold">{{ config('app.name') }}</p>
                <div class="rounded-md border border-rule bg-surface p-6">
                    {{ $slot }}
                </div>
            </div>
        </main>
        @fluxScripts
    </body>
</html>
