<?php

namespace Tests\Feature;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Session\Middleware\StartSession;
use Tests\TestCase;

/**
 * Every asset a page needs comes from this app's own build.
 *
 * scripts/guard.sh greps the Blade views for this, which is where a hand-written
 * <link> would go. It is not where these actually came from: the starter's font
 * CDN link was in a view, but Filament's font provider and its ui-avatars.com
 * default were configuration, and a package's next default will be somewhere
 * else again. So this asks the rendered HTML instead, which is the only place
 * all of them have to show up.
 *
 * It matters because the failure is silent. On a network that does not allow
 * the host — CI, an offline laptop, a cloud sandbox — the page still returns
 * 200 and still looks like a page; it has just lost its typeface, or its
 * avatars, with nothing logged. `composer shot` then reports failures on every
 * screen that have nothing to do with the screen, and the fastest way to make
 * that stop is to stop believing it.
 */
class SelfHostedAssetsTest extends TestCase
{
    use RefreshDatabase;

    /** Assets, not links: an <a> to laravel.com is a link, not a dependency. */
    private const ASSET_TAG = '/<(?:link|script|img|source|iframe|embed)\b[^>]*\b(?:src|href)\s*=\s*["\'](https?:\/\/[^"\']+)["\']/i';

    /** The same tags, but any URL — used to check the ones that point at us. */
    private const ANY_ASSET_TAG = '/<(?:link|script|img|source|iframe|embed)\b[^>]*\b(?:src|href)\s*=\s*["\']([^"\']+)["\']/i';

    /**
     * Every page this app has, taken from the router: each GET route without a
     * parameter, requested as a guest and, where that redirects, as an admin.
     *
     * An earlier version listed pages by hand: first /messages, then /dashboard
     * and /admin. Each time an app deleted or renamed one, this starter-owned
     * test broke on a data-provider line nothing pointed at, and was read as a
     * design-system regression; and the app's own public pages, the ones a
     * visitor actually sees, were never in the list. Asking the router means
     * there is no list to keep, and a new page is covered the day it exists.
     *
     * A route that answers neither way with 200 (a redirect, say) is skipped,
     * so the result has to show it reached the pages that matter: at least one
     * a guest sees, one behind sign-in, and the admin panel.
     *
     * @return array<string, string> path => HTML
     */
    private function pages(): array
    {
        $paths = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn (Route $route): bool => in_array('GET', $route->methods(), true)
                && ! str_contains($route->uri(), '{')
                // Pages people visit run in a session: the web group, or the
                // panel's own stack. Livewire's script and /up do not.
                && array_intersect(['web', StartSession::class], $route->gatherMiddleware()) !== [])
            ->map(fn (Route $route): string => '/'.ltrim($route->uri(), '/'))
            ->unique()
            ->values();

        $pages = [];
        $behindSignIn = [];

        foreach ($paths as $path) {
            $response = $this->get($path);

            if ($response->isOk()) {
                $pages[$path] = $response->getContent();
            } elseif ($response->isRedirect()) {
                $behindSignIn[] = $path;
            }
        }

        $guestPages = count($pages);
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        foreach ($behindSignIn as $path) {
            $response = $this->get($path);

            if ($response->isOk()) {
                $pages[$path] = $response->getContent();
            }
        }

        $panel = '/'.ltrim((string) parse_url(Filament::getDefaultPanel()->getUrl(), PHP_URL_PATH), '/');

        $this->assertGreaterThan(0, $guestPages, 'No page answered a guest, so nothing public was checked.');
        $this->assertGreaterThan($guestPages, count($pages), 'No page answered behind sign-in, so the app shell was not checked.');
        $this->assertArrayHasKey($panel, $pages, "The admin panel ({$panel}) was not checked.");

        return $pages;
    }

    public function test_no_page_loads_an_asset_from_another_host(): void
    {
        // Filament writes its own assets as absolute URLs on this app's host,
        // so the test is about the host, not about the URL being absolute.
        $ours = parse_url(url('/'), PHP_URL_HOST);
        $remote = [];

        foreach ($this->pages() as $path => $html) {
            preg_match_all(self::ASSET_TAG, $html, $matches);

            foreach ($matches[1] as $url) {
                if (parse_url($url, PHP_URL_HOST) !== $ours) {
                    $remote[] = "  {$path}: {$url}";
                }
            }
        }

        $this->assertSame([], $remote, implode("\n", [
            'A page loads an asset from outside this app:',
            ...array_unique($remote),
            '',
            'Install it (npm install, then @import it from resources/css/fonts.css',
            'or app.css) so Vite builds it into public/build. If a package put it',
            'there, override the package: see the font and avatar providers in',
            'app/Providers/Filament/AdminPanelProvider.php for the two that did.',
        ]));
    }

    /**
     * ...and the ones it points at itself are actually there.
     *
     * The admin panel's CSS and JS are not in git. They are published into
     * public/ by `php artisan filament:assets`, which composer runs from
     * post-autoload-dump — so they exist after an install and not otherwise.
     * Prime vendor/ some other way (a baked image, a restored cache, a copied
     * directory) and agent-setup.sh's fast path skips the install, the files
     * are never written, and /admin renders as an unstyled ruin.
     *
     * Nothing caught that. The panel still answers 200, so AdminPanelTest
     * passes, and `composer check` went green on a completely broken admin
     * panel — 53 tests, and `composer shot -- /admin` counted 36 console
     * errors on the same commit. That is the failure this repo names as the
     * dangerous one: not a check that goes red, one that goes green without
     * having tested anything.
     *
     * Two kinds of URL point at us, and only one is a file: Vite's build
     * output and Filament's published assets live under public/, while
     * /livewire/livewire.js and /flux/flux.js are routes the framework
     * serves. So a URL passes if it is either.
     */
    public function test_every_asset_a_page_points_at_is_actually_there(): void
    {
        $ours = parse_url(url('/'), PHP_URL_HOST);
        $missing = [];

        foreach ($this->pages() as $path => $html) {
            preg_match_all(self::ANY_ASSET_TAG, $html, $matches);

            foreach (array_unique($matches[1]) as $url) {
                $host = parse_url($url, PHP_URL_HOST);

                // Somebody else's problem, and the test above already forbids it.
                if ($host !== null && $host !== $ours) {
                    continue;
                }

                $urlPath = parse_url($url, PHP_URL_PATH);

                // Only root-relative paths name something this app serves. Note
                // that parse_url happily reports a "path" for a data: URI — the
                // whole base64 payload — so testing for a leading slash is the
                // check, not testing that a path exists.
                if (! is_string($urlPath) || ! str_starts_with($urlPath, '/')) {
                    continue;
                }

                if (is_file(public_path($urlPath)) || $this->isRoute($urlPath)) {
                    continue;
                }

                $missing[] = "  {$path}: {$urlPath}";
            }
        }

        $this->assertSame([], $missing, implode("\n", [
            'A page points at assets that do not exist:',
            ...array_unique($missing),
            '',
            'Under /build: run `npm run build`.',
            'Under /css, /js or /fonts/filament: run `php artisan filament:assets`.',
            'Both normally happen during setup — if they did not, scripts/agent-setup.sh',
            'took its fast path over an already-populated vendor/.',
        ]));
    }

    /** Is this path something the router will answer, rather than a file? */
    private function isRoute(string $path): bool
    {
        try {
            app('router')->getRoutes()->match(Request::create($path));

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
