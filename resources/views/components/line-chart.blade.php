{{-- A balance over time (.specs/design.md: colour only for state): one
     line in --ink, one currency per chart so there is one axis, recessive
     hairline grid, and a readout above that follows the pointer (the latest
     point otherwise). The figures are in a table under it too, so the chart
     is never the only way to read them. Null points (no rate yet) are gaps.
     $dates: list of Carbon month ends; $points: list of int|null cents. --}}
@props(['dates', 'points', 'currency', 'label'])

@php
    $known = array_values(array_filter($points, fn ($p) => $p !== null));
    $max = $known === [] ? 0 : max(0, ...$known);
    $min = $known === [] ? 0 : min(0, ...$known);
    if ($max === $min) {
        $max = $min + 100;
    }
    // Round the axis out to whole steps of the range's own size, so its
    // labels read 400,000.00 rather than 412,018.37.
    $unit = (int) max(100, 10 ** floor(log10(max(1, $max - $min))));
    $top = (int) (ceil($max / $unit) * $unit);
    $bottom = (int) (floor($min / $unit) * $unit);
    if ($top === $max && $max > 0) {
        $top += $unit;
    }
    $w = 1000;
    $h = 240;
    $n = count($points);
    $x = fn (int $i) => $n > 1 ? round($i / ($n - 1) * $w, 2) : $w / 2;
    $y = fn (int $v) => round(($top - $v) / ($top - $bottom) * $h, 2);

    $path = '';
    $pen = false;
    foreach ($points as $i => $p) {
        if ($p === null) {
            $pen = false;
            continue;
        }
        $path .= ($pen ? ' L' : ' M').$x($i).' '.$y($p);
        $pen = true;
    }

    $readouts = [];
    foreach ($points as $i => $p) {
        $readouts[] = $dates[$i]->format('M j, Y').' · '.($p === null ? 'no exchange rate yet' : \App\Support\Money::format($p).' '.$currency);
    }
    $lastKnown = null;
    foreach ($points as $i => $p) {
        if ($p !== null) {
            $lastKnown = $i;
        }
    }
    $mid = (int) round(($top + $bottom) / 2);
@endphp

<figure {{ $attributes->class('rounded-md border border-rule bg-surface px-4 pb-3 pt-3.5') }} x-data="{ at: null, readouts: @js($readouts), last: @js($lastKnown) }" data-chart="{{ $currency }}">
    <figcaption class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
        <span class="text-xs font-medium text-slate">{{ $label }}</span>
        <span class="figure text-ink" aria-live="polite" x-text="readouts[at ?? last] ?? ''">{{ $lastKnown !== null ? $readouts[$lastKnown] : '' }}</span>
    </figcaption>

    @if ($known === [])
        <p class="mt-3 text-sm text-slate">No figures for this yet.</p>
    @else
        <div class="mt-3 grid grid-cols-[auto_minmax(0,1fr)] gap-x-2">
            <div class="figure flex h-[180px] flex-col justify-between text-right text-xs text-slate-soft" aria-hidden="true">
                <span>{{ \App\Support\Money::format($top) }}</span>
                <span>{{ \App\Support\Money::format($mid) }}</span>
                <span>{{ \App\Support\Money::format($bottom) }}</span>
            </div>
            <div class="relative h-[180px]">
                <svg viewBox="0 0 {{ $w }} {{ $h }}" preserveAspectRatio="none" class="absolute inset-0 size-full overflow-visible" role="img" aria-label="{{ $label }}, from {{ $dates[0]->format('M Y') }} to {{ end($dates)->format('M Y') }}">
                    @foreach ([0, $h / 2, $h] as $gy)
                        <line x1="0" x2="{{ $w }}" y1="{{ $gy }}" y2="{{ $gy }}" class="stroke-rule" stroke-width="1" vector-effect="non-scaling-stroke" />
                    @endforeach
                    @if ($bottom < 0 && $top > 0)
                        <line x1="0" x2="{{ $w }}" y1="{{ $y(0) }}" y2="{{ $y(0) }}" class="stroke-rule-strong" stroke-width="1" vector-effect="non-scaling-stroke" />
                    @endif
                    <path d="{{ trim($path) }}" fill="none" class="stroke-ink" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" vector-effect="non-scaling-stroke" />
                    <template x-if="at !== null">
                        <line :x1="{{ $n > 1 ? "at / ".($n - 1)." * $w" : $w / 2 }}" :x2="{{ $n > 1 ? "at / ".($n - 1)." * $w" : $w / 2 }}" y1="0" y2="{{ $h }}" class="stroke-slate-soft" stroke-width="1" vector-effect="non-scaling-stroke" />
                    </template>
                </svg>
                <div class="absolute inset-0 flex" x-on:mouseleave="at = null">
                    @foreach ($points as $i => $p)
                        <div class="h-full flex-1" x-on:mouseenter="at = {{ $i }}"></div>
                    @endforeach
                </div>
            </div>
            <div></div>
            <div class="figure mt-1.5 flex justify-between text-xs text-slate-soft" aria-hidden="true">
                <span>{{ $dates[0]->format('M Y') }}</span>
                <span>{{ end($dates)->format('M Y') }}</span>
            </div>
        </div>

        <details class="mt-2 text-xs text-slate">
            <summary class="cursor-pointer hover:text-ink">The figures</summary>
            <table class="mt-2 w-full">
                <thead><tr class="border-b border-rule"><th scope="col" class="py-1 text-left font-medium">Month end</th><th scope="col" class="py-1 text-right font-medium">{{ $currency }}</th></tr></thead>
                <tbody>
                    @foreach (array_reverse(array_keys($points)) as $i)
                        <tr class="border-b border-rule last:border-b-0">
                            <td class="figure py-1">{{ $dates[$i]->format('M j, Y') }}</td>
                            <td class="py-1 text-right"><x-money :cents="$points[$i]" class="text-ink" /></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </details>
    @endif
</figure>
