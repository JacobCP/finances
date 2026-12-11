<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The app shell around every signed-in page (.specs/design.md, Layout and
 * Components), seen on the Overview.
 */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_the_overview_says_when_nothing_needs_him(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/dashboard')
            ->assertOk()
            ->assertSee('<title>Overview · Finances</title>', false)
            ->assertSee('Nothing needs you.');
    }

    public function test_the_shell_has_the_command_bar_its_keys_and_the_accounts_rail(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/dashboard')
            ->assertOk()
            ->assertSee('data-command-bar', false)
            ->assertSeeInOrder(['New entry', 'Move between envelopes', 'Exchange currency', 'Import a file', 'Review'])
            ->assertSee('data-shortcut="n"', false)
            ->assertSee('id="rail-heading"', false)
            ->assertSee('No accounts yet.');
    }

    public function test_the_nav_links_only_pages_that_exist(): void
    {
        $html = $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk()->getContent();

        $this->assertStringContainsString('href="'.url('/dashboard').'"', $html);
        $this->assertStringContainsString('aria-current="page"', $html);
        // No page for these yet, so no link to one: a nav entry never 404s.
        $this->assertStringNotContainsString('href="'.url('/reports').'"', $html);
        // The pages built so far are in.
        $this->assertStringContainsString('href="'.url('/investments').'"', $html);
        $this->assertStringContainsString('href="'.url('/loans').'"', $html);
        $this->assertStringContainsString('href="'.url('/review').'"', $html);
        $this->assertStringContainsString('href="'.url('/envelopes').'"', $html);
        $this->assertStringContainsString('href="'.url('/accounts').'"', $html);
        $this->assertStringContainsString('href="'.url('/transactions').'"', $html);
    }

    public function test_admin_is_offered_only_to_an_admin(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]))
            ->get('/dashboard')
            ->assertDontSee('href="/admin"', false);

        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->get('/dashboard')
            ->assertSee('href="/admin"', false);
    }
}
