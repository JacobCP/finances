<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Envelope;
use App\Models\Investment;
use App\Models\Todo;
use App\Models\User;
use App\Support\Ledger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\TestCase;

/** .specs/finances.md: a simple to-do list; an item can link to an investment, loan or transaction. */
class TodoTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_to_do_is_added_linked_ticked_off_and_deleted(): void
    {
        $this->actingAs(User::factory()->create());
        $investment = Investment::factory()->create(['name' => 'Pine Street']);

        Volt::test('todos.index', ['investment_param' => (string) $investment->id])
            ->assertSet('link', 'investment:'.$investment->id)
            ->set('title', 'Pine Street valuation')
            ->set('due_on', '2026-12-14')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Pine Street valuation');

        $todo = Todo::sole();
        $this->assertSame($investment->id, $todo->investment_id);
        $this->assertSame('2026-12-14', $todo->due_on->toDateString());

        Volt::test('todos.index')->call('toggle', $todo->id);
        $this->assertNotNull($todo->fresh()->done_on);

        Volt::test('todos.index')->call('toggle', $todo->id);
        $this->assertNull($todo->fresh()->done_on);

        Volt::test('todos.index')->call('delete', $todo->id);
        $this->assertSame(0, Todo::count());
    }

    public function test_a_to_do_can_point_at_a_transaction_and_keeps_going_when_it_is_deleted(): void
    {
        $this->actingAs(User::factory()->create());
        $bank = Account::factory()->create();
        $entry = Ledger::recordTransaction($bank, Carbon::parse('2026-12-03'), 'Kroger', -8_420, [['envelope_id' => Envelope::factory()->create()->id, 'amount' => -8_420]]);

        Volt::test('todos.index', ['entry_param' => (string) $entry->id])
            ->assertSee('About the transaction')
            ->set('title', 'Find the receipt')
            ->call('save')
            ->assertHasNoErrors();

        $this->get('/todos')->assertOk()->assertSee('Find the receipt')->assertSee('Kroger, Dec 3');

        $entry->delete();
        $this->assertNull(Todo::sole()->entry_id);
    }

    public function test_it_says_what_to_do_when_the_title_is_missing_or_the_link_is_gone(): void
    {
        $this->actingAs(User::factory()->create());

        Volt::test('todos.index')
            ->call('save')
            ->assertHasErrors(['title'])
            ->assertSee('Say what to do')
            ->set('title', 'Something')
            ->set('link', 'investment:999')
            ->call('save')
            ->assertHasErrors(['link']);
    }

    public function test_edit_changes_the_item_and_the_list_puts_soonest_first(): void
    {
        $this->actingAs(User::factory()->create());
        $later = Todo::create(['title' => 'Later', 'due_on' => '2027-03-01']);
        Todo::create(['title' => 'Sooner', 'due_on' => '2026-12-12']);
        Todo::create(['title' => 'Whenever']);

        Volt::test('todos.index')
            ->assertSeeInOrder(['Sooner', 'Later', 'Whenever'])
            ->call('edit', $later->id)
            ->set('title', 'Later still')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('Later still', $later->fresh()->title);
        $this->assertSame(3, Todo::count());
    }
}
