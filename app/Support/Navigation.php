<?php

namespace App\Support;

use App\Models\Entry;
use App\Models\Todo;
use Illuminate\Support\Facades\Route;

/**
 * What the app shell links to: the sidebar, the phone strip and the key hints
 * under the command bar all read from here, so a page appears in all of them
 * the day its route exists.
 *
 * An entry whose route is not defined yet is left out (nav) or shown without
 * a link (hints), so the shell never offers a page that 404s. A later part
 * adds its page by defining a route with the name listed here; nothing in the
 * layout changes. Counts (Review 7, To-dos 2) come from `counts()`; Review's
 * is what waits to be placed, Ma'aser's the incomes with ma'aser still to
 * take, To-dos' those due within the week, overdue included.
 */
class Navigation
{
    /**
     * Sidebar order, from .specs/design.md and its mockup. `phone` marks the
     * two that stay on the phone strip; the rest go under More.
     *
     * @return list<array{label: string, route: string, icon: string, phone: bool}>
     */
    public static function all(): array
    {
        return [
            ['label' => 'Overview', 'route' => 'dashboard', 'icon' => 'overview', 'phone' => true],
            ['label' => 'Review', 'route' => 'review', 'icon' => 'review', 'phone' => true],
            ['label' => 'Transactions', 'route' => 'transactions', 'icon' => 'transactions', 'phone' => false],
            ['label' => 'Accounts', 'route' => 'accounts', 'icon' => 'accounts', 'phone' => false],
            ['label' => 'Envelopes', 'route' => 'envelopes', 'icon' => 'envelopes', 'phone' => false],
            ['label' => 'Investments', 'route' => 'investments', 'icon' => 'investments', 'phone' => false],
            ['label' => 'Loans', 'route' => 'loans', 'icon' => 'loans', 'phone' => false],
            ['label' => "Ma'aser", 'route' => 'maaser', 'icon' => 'maaser', 'phone' => false],
            ['label' => 'Reports', 'route' => 'reports', 'icon' => 'reports', 'phone' => false],
            ['label' => 'To-dos', 'route' => 'todos', 'icon' => 'todos', 'phone' => false],
        ];
    }

    /**
     * The entries whose page exists.
     *
     * @return list<array{label: string, route: string, icon: string, phone: bool, count: int|null}>
     */
    public static function items(): array
    {
        $counts = static::counts();

        return array_values(array_map(
            fn (array $item): array => $item + ['count' => $counts[$item['route']] ?? null],
            array_filter(static::all(), fn (array $item): bool => Route::has($item['route'])),
        ));
    }

    /**
     * Numbers beside a nav item, keyed by route name. Shown only when above
     * zero, in --flag, because a count here always means something waits.
     *
     * @return array<string, int>
     */
    public static function counts(): array
    {
        if (! auth()->check()) {
            return [];
        }

        return [
            'review' => Entry::query()->waiting()->count(),
            'maaser' => Maaser::owingCount(),
            'todos' => Todo::query()->dueSoon()->count(),
        ];
    }

    /**
     * The key hints under the command bar. A key always means the same command
     * everywhere. `route` null means the key acts on the command bar itself.
     *
     * @return list<array{key: string, label: string, route: string|null}>
     */
    public static function shortcuts(): array
    {
        return [
            ['key' => 'n', 'label' => 'New entry', 'route' => null],
            ['key' => 'm', 'label' => 'Move between envelopes', 'route' => 'moves.create'],
            ['key' => 'x', 'label' => 'Exchange currency', 'route' => 'exchanges.create'],
            ['key' => 'i', 'label' => 'Import a file', 'route' => 'imports.create'],
            ['key' => 'r', 'label' => 'Review', 'route' => 'review'],
        ];
    }
}
