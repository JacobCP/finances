<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

class CommandBarTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_empty_line_says_what_to_type(): void
    {
        Volt::actingAs(User::factory()->create())
            ->test('command-bar')
            ->set('line', '')
            ->call('run')
            ->assertHasErrors(['line' => 'required'])
            ->assertSee('Type an entry, such as 84.20 Kroger Month Money.');
    }

    public function test_a_line_is_kept_and_answered(): void
    {
        Volt::actingAs(User::factory()->create())
            ->test('command-bar')
            ->set('line', '84.20 Kroger Month Money')
            ->call('run')
            ->assertHasNoErrors()
            ->assertSet('line', '84.20 Kroger Month Money')
            ->assertSee('Nothing runs from here yet.');
    }
}
