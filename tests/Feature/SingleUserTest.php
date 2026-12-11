<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Session\Middleware\StartSession;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * .specs/finances.md: one user, Jacob. Registration closes once the account
 * exists; every page needs sign-in.
 */
class SingleUserTest extends TestCase
{
    use RefreshDatabase;

    /** Pages a signed-out visitor may see. Everything else needs sign-in. */
    private const GUEST_PAGES = ['/login', '/register', '/forgot-password'];

    public function test_the_first_account_can_be_created_and_is_the_admin(): void
    {
        Volt::test('auth.register')
            ->set('name', 'Jacob')
            ->set('email', 'jacob@example.com')
            ->set('password', 'password')
            ->set('password_confirmation', 'password')
            ->call('register')
            ->assertHasNoErrors()
            ->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticated();
        $this->assertTrue(User::sole()->is_admin);
    }

    public function test_registration_closes_once_the_account_exists(): void
    {
        User::factory()->create();

        $this->get('/register')
            ->assertRedirect('/login')
            ->assertSessionHas('status', 'Finances already has its account. Sign in with it.');

        $this->get('/login')->assertOk()->assertDontSee('Set up your account');
    }

    public function test_the_register_action_refuses_once_the_account_exists(): void
    {
        // A Livewire call arrives on /livewire/update, past the route's
        // middleware, so the component has to refuse on its own.
        $component = Volt::test('auth.register');

        User::factory()->create();

        $component
            ->set('name', 'Someone Else')
            ->set('email', 'else@example.com')
            ->set('password', 'password')
            ->set('password_confirmation', 'password')
            ->call('register')
            ->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertSame(1, User::count());
        $this->assertDatabaseMissing('users', ['email' => 'else@example.com']);
    }

    public function test_sign_up_is_open_while_there_is_no_account(): void
    {
        $this->get('/register')->assertOk()->assertSee('Set up your account');
        $this->get('/login')->assertOk()->assertSee('Set up your account');
    }

    public function test_every_page_needs_sign_in(): void
    {
        User::factory()->create();

        $paths = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn (Route $route): bool => in_array('GET', $route->methods(), true)
                // The web group, or the admin panel's own stack, which lists
                // its middleware by class instead of by group.
                && array_intersect(['web', StartSession::class], $route->gatherMiddleware()) !== [])
            ->map(fn (Route $route): string => '/'.ltrim(preg_replace('/\{[^}]+\}/', 'x', $route->uri()), '/'))
            ->reject(fn (string $path): bool => in_array($path, self::GUEST_PAGES, true)
                || str_starts_with($path, '/reset-password/'))
            ->values();

        $this->assertContains('/dashboard', $paths);
        $this->assertContains('/admin', $paths);

        foreach ($paths as $path) {
            $response = $this->get($path);

            $this->assertTrue(
                $response->isRedirect() || in_array($response->getStatusCode(), [401, 403, 404], true),
                "{$path} answered a signed-out visitor with {$response->getStatusCode()}.",
            );

            if ($response->isRedirect() && $path !== '/') {
                $this->assertStringEndsWith('/login', (string) $response->headers->get('Location'), "{$path} did not send a signed-out visitor to sign in.");
            }
        }
    }
}
