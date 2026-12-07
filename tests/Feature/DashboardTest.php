<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $response = $this->get('/dashboard');
        $response->assertRedirect('/login');
    }

    public function test_authenticated_users_can_visit_the_dashboard(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->get('/dashboard');
        $response->assertStatus(200);
    }

    public function test_it_counts_the_users_messages_by_state(): void
    {
        $user = User::factory()->create();
        Message::factory()->for($user)->count(2)->create();
        Message::factory()->for($user)->sent()->create();
        Message::factory()->for(User::factory())->count(4)->create();

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertOk()
            ->assertViewHas('counts', fn ($counts) => $counts['queued'] === 2 && $counts['sent'] === 1)
            ->assertSee('3 messages in all');
    }

    public function test_it_says_so_when_there_is_nothing_to_show(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/dashboard')
            ->assertOk()
            ->assertSee('Nothing has moved through here yet.');
    }

    public function test_it_lists_the_five_most_recent_messages(): void
    {
        $user = User::factory()->create();
        Message::factory()->for($user)->count(6)->sequence(fn ($sequence) => [
            'body' => "Message {$sequence->index}",
            'created_at' => now()->subMinutes(10 - $sequence->index),
        ])->create();

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertOk()
            ->assertViewHas('recent', fn ($recent) => $recent->count() === 5)
            ->assertSee('Message 5')
            ->assertDontSee('Message 0');
    }
}
