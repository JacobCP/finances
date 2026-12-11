<?php

namespace Tests\Feature;

use App\Enums\Currency;
use App\Models\Account;
use App\Models\Category;
use App\Models\Entry;
use App\Models\Envelope;
use App\Models\Rule;
use App\Models\User;
use App\Support\Balances;
use App\Support\Ledger;
use App\Support\Navigation;
use App\Support\Rules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * .specs/finances.md, Transactions and Accounts: what no rule places waits in
 * review with the account's usual envelope filled in, so one click confirms
 * it. Only rules assign on their own.
 */
class ReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_waiting_transaction_is_prefilled_and_one_click_confirms_it(): void
    {
        $month = Envelope::factory()->create(['name' => 'Month Money']);
        $account = Account::factory()->create(['usual_envelope_id' => $month->id]);
        $entry = Ledger::recordTransaction($account, Carbon::parse('2026-12-02'), 'Kroger', -8420);
        $groceries = Category::factory()->create();

        $this->assertSame([], Navigation::counts()); // signed out: no count
        $this->actingAs(User::factory()->create());
        $this->assertSame(1, Navigation::counts()['review']);

        Volt::test('review.index')
            ->assertSee('Kroger')
            ->assertSet("choices.{$entry->id}.envelope_id", $month->id)
            ->set("choices.{$entry->id}.category_id", $groceries->id)
            ->call('confirm', $entry->id)
            ->assertHasNoErrors()
            ->assertSee('Nothing waits for review.');

        $this->assertSame(0, $entry->fresh()->toPlace());
        $this->assertSame(-8420, Balances::envelope($month->id, Currency::CAD));
        $this->assertSame($groceries->id, $entry->envelopePostings()->sole()->category_id);
        $this->assertSame(0, Navigation::counts()['review']);
        $this->assertSame(0, Rule::count());
    }

    public function test_always_makes_a_rule_and_the_rule_places_the_next_one(): void
    {
        $month = Envelope::factory()->create(['name' => 'Month Money']);
        $account = Account::factory()->create(['name' => 'TD Chequing']);
        $first = Ledger::recordTransaction($account, Carbon::parse('2026-12-02'), 'Kroger', -8420);
        $second = Ledger::recordTransaction($account, Carbon::parse('2026-12-09'), 'Kroger', -5000);

        Volt::actingAs(User::factory()->create())
            ->test('review.index')
            ->set("choices.{$first->id}.envelope_id", $month->id)
            ->set("choices.{$first->id}.always", true)
            ->call('confirm', $first->id)
            ->assertSee('From now on, Kroger on TD Chequing goes to Month Money.')
            ->call('applyRules')
            ->assertSee('Rules placed 1.');

        $rule = Rule::sole();
        $this->assertSame([$account->id, 'Kroger', 'out'], [$rule->account_id, $rule->match, $rule->direction]);
        $this->assertSame(0, $second->fresh()->toPlace());
    }

    public function test_confirm_without_an_envelope_says_what_to_do(): void
    {
        $account = Account::factory()->create();
        $entry = Ledger::recordTransaction($account, Carbon::parse('2026-12-02'), 'Kroger', -8420);

        Volt::actingAs(User::factory()->create())
            ->test('review.index')
            ->call('confirm', $entry->id)
            ->assertHasErrors("choices.{$entry->id}.envelope_id");

        $this->assertSame(-8420, $entry->fresh()->toPlace());
    }

    public function test_a_partly_placed_split_waits_for_its_rest_and_confirm_places_only_that(): void
    {
        $month = Envelope::factory()->create();
        $presents = Envelope::factory()->create();
        $account = Account::factory()->create();
        $entry = Ledger::recordTransaction($account, Carbon::parse('2026-12-04'), 'Costco', -21215, [
            ['envelope_id' => $month->id, 'amount' => -16000],
        ]);

        Volt::actingAs(User::factory()->create())
            ->test('review.index')
            ->assertSee('52.15 left to place')
            ->set("choices.{$entry->id}.envelope_id", $presents->id)
            ->call('confirm', $entry->id);

        $this->assertSame(-16000, Balances::envelope($month->id, Currency::CAD));
        $this->assertSame(-5215, Balances::envelope($presents->id, Currency::CAD));
        $this->assertTrue(Balances::check()['CAD']['balanced']);
    }

    public function test_confirm_all_places_every_row_with_an_envelope(): void
    {
        $month = Envelope::factory()->create();
        $withUsual = Account::factory()->create(['usual_envelope_id' => $month->id]);
        $without = Account::factory()->create();
        Ledger::recordTransaction($withUsual, Carbon::parse('2026-12-02'), 'Kroger', -8420);
        Ledger::recordTransaction($withUsual, Carbon::parse('2026-12-03'), 'Metro', -1000);
        $left = Ledger::recordTransaction($without, Carbon::parse('2026-12-03'), 'Amazon', -4618);

        Volt::actingAs(User::factory()->create())
            ->test('review.index')
            ->call('confirmAll')
            ->assertSee('Placed 2.');

        $this->assertSame([$left->id], Entry::query()->waiting()->pluck('id')->all());
    }

    public function test_the_most_particular_rule_wins(): void
    {
        $a = Envelope::factory()->create();
        $b = Envelope::factory()->create();
        $c = Envelope::factory()->create();
        $account = Account::factory()->create();
        $other = Account::factory()->create();

        Rule::factory()->create(['match' => 'amazon', 'envelope_id' => $a->id]);
        Rule::factory()->create(['match' => 'amazon', 'envelope_id' => $b->id, 'account_id' => $account->id]);
        Rule::factory()->create(['match' => 'amazon', 'envelope_id' => $c->id, 'direction' => 'in']);

        $rules = new Rules;
        $this->assertSame($b->id, $rules->for($account, 'AMAZON.CA', -4618)->envelope_id);
        $this->assertSame($a->id, $rules->for($other, 'AMAZON.CA', -4618)->envelope_id);
        $this->assertSame($c->id, $rules->for($other, 'Amazon refund', 4618)->envelope_id);
        $this->assertNull($rules->for($other, 'Kroger', -100));
    }

    public function test_rules_can_be_added_changed_and_removed(): void
    {
        $month = Envelope::factory()->create(['name' => 'Month Money']);

        $page = Volt::actingAs(User::factory()->create())
            ->test('rules.index')
            ->set('match', 'K')
            ->call('save')
            ->assertHasErrors(['match' => 'min', 'envelope_id' => 'required'])
            ->set('match', 'KROGER')
            ->set('envelope_id', (string) $month->id)
            ->set('payee', 'Kroger')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Added the rule.');

        $rule = Rule::sole();
        $this->assertSame('Kroger', $rule->payee);

        $page->call('edit', $rule->id)->set('direction', 'out')->call('save')->assertHasNoErrors();
        $this->assertSame('out', $rule->fresh()->direction);

        $page->call('delete', $rule->id);
        $this->assertSame(0, Rule::count());
    }

    public function test_the_review_rules_and_import_pages_open(): void
    {
        $account = Account::factory()->create();
        Ledger::recordTransaction($account, Carbon::parse('2026-12-02'), 'Kroger', -8420);

        $this->actingAs(User::factory()->create());
        foreach (['/review', '/rules', '/imports/new'] as $path) {
            $this->get($path)->assertOk();
        }
    }
}
