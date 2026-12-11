<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Navigation;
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

    public function test_the_nav_links_every_page_once_all_exist(): void
    {
        $html = $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk()->getContent();

        $this->assertStringContainsString('aria-current="page"', $html);
        foreach (Navigation::all() as $item) {
            $this->assertStringContainsString('href="'.route($item['route']).'"', $html, $item['label'].' is not linked.');
        }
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
