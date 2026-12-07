{{-- The first screen after login, for the Message example. Deliberately plain:
     it shows the data flowing, not how this app should look. That comes from
     the app's own brief. --}}
<x-layouts.app>
    <section class="grid gap-10">
        <header class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
            <h1 class="text-2xl">Dashboard</h1>
            <p class="text-sm text-slate">{{ $counts->sum() }} {{ Str::plural('message', $counts->sum()) }} in all</p>
        </header>

        <div>
            <h2 class="sr-only">Messages by state</h2>

            <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                @foreach ($statuses as $status)
                    <div class="rounded-md border bg-surface p-3">
                        <dt class="text-sm font-medium {{ $status->tone() }}">{{ $status->getLabel() }}</dt>
                        <dd class="mt-2 text-2xl leading-none text-ink" data-numeric>
                            {{ $counts[$status->value] ?? 0 }}
                        </dd>
                    </div>
                @endforeach
            </dl>
        </div>

        <div>
            <div class="flex items-baseline justify-between gap-4">
                <h2>Latest</h2>
                <a
                    href="{{ route('messages') }}"
                    class="text-sm text-signal underline-offset-2 hover:underline"
                    wire:navigate
                >
                    Open the queue
                </a>
            </div>

            @if ($recent->isEmpty())
                <p class="mt-4 border border-dashed border-rule-strong p-6 text-sm text-slate">
                    Nothing has moved through here yet. Queue a message and it will show up on this screen.
                </p>
            @else
                <ul class="mt-4 grid gap-3">
                    @foreach ($recent as $message)
                        <li class="rounded-md border bg-surface p-3">
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                                <span class="text-sm font-medium {{ $message->status->tone() }}">{{ $message->status->getLabel() }}</span>
                                <span class="text-sm" data-numeric>{{ $message->recipient }}</span>

                                <time
                                    class="ml-auto text-xs text-slate-soft"
                                    datetime="{{ $message->created_at->toIso8601String() }}"
                                >
                                    {{ $message->created_at->format('j M Y, H:i') }}
                                </time>
                            </div>

                            <p class="mt-2 text-sm text-ink">{{ $message->body }}</p>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </section>
</x-layouts.app>
