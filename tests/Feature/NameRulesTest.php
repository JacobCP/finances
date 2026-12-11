<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\Envelope;
use App\Models\Tag;
use App\Models\User;
use App\Support\EntryLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * Two bugs from part 1: envelope names that differ only by case collided in
 * the command bar, and a trailing space got a name past the unique checks
 * on categories, tags and envelopes.
 */
class NameRulesTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_envelope_differing_only_by_case_or_spaces_is_refused(): void
    {
        Envelope::factory()->create(['name' => 'Month Money']);
        $user = User::factory()->create();

        foreach (['month money', 'Month Money ', ' MONTH   money'] as $name) {
            Volt::actingAs($user)->test('envelopes.index')->set('name', $name)->call('add')->assertHasErrors('name');
        }

        $this->assertSame(1, Envelope::query()->count());
    }

    public function test_renaming_an_envelope_onto_another_by_case_is_refused(): void
    {
        Envelope::factory()->create(['name' => 'Month Money']);
        $other = Envelope::factory()->create(['name' => 'Savings']);

        Volt::actingAs(User::factory()->create())->test('envelopes.show', ['envelope' => $other])
            ->set('name', 'MONTH MONEY')->call('save')->assertHasErrors('name');

        Volt::actingAs(User::factory()->create())->test('envelopes.show', ['envelope' => $other])
            ->set('name', 'savings ')->call('save')->assertHasNoErrors();
        $this->assertSame('savings', $other->fresh()->name);
    }

    public function test_names_are_kept_clean_and_a_trailing_space_is_no_new_name(): void
    {
        $user = User::factory()->create();
        Volt::actingAs($user)->test('envelopes.index')->set('name', '  Long   Term ')->call('add')->assertHasNoErrors();
        $this->assertTrue(Envelope::query()->where('name', 'Long Term')->exists());

        Category::factory()->create(['name' => 'Groceries', 'kind' => 'expense']);
        Volt::actingAs($user)->test('categories.index')->set('name', 'Groceries ')->set('kind', 'expense')->call('addCategory')->assertHasErrors('name');
        Volt::actingAs($user)->test('categories.index')->set('name', 'groceries')->set('kind', 'expense')->call('addCategory')->assertHasErrors('name');

        Tag::factory()->create(['name' => 'Pesach']);
        Volt::actingAs($user)->test('categories.index')->set('tag', 'pesach ')->call('addTag')->assertHasErrors('tag');

        $this->assertSame(1, Category::query()->count());
        $this->assertSame(1, Tag::query()->count());
    }

    public function test_the_command_bar_says_so_when_two_old_envelopes_share_a_name(): void
    {
        Account::factory()->create(['name' => 'Amex']);
        Envelope::factory()->create(['name' => 'Gifts']);
        Envelope::factory()->create(['name' => 'gifts ']);

        $this->assertStringContainsString('Two envelopes are called Gifts', EntryLine::parse('20 Florist Amex gifts'));
    }
}
