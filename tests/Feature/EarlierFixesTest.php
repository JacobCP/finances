<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Entity;
use App\Models\Entry;
use App\Models\Envelope;
use App\Models\Investment;
use App\Models\Rule;
use App\Models\User;
use App\Support\Ledger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * Bugs the part 5 code review found in earlier parts. The decimal-comma
 * CSV is in ImportTest and the overlapping sync in PlaidSyncTest.
 */
class EarlierFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_saving_a_transaction_a_sync_deleted_meanwhile_says_so(): void
    {
        $account = Account::factory()->create();
        $entry = Ledger::recordTransaction($account, Carbon::parse('2026-12-01'), 'Kroger', -8420);
        $stale = clone $entry;
        Ledger::deleteTransaction($entry);

        try {
            Ledger::updateTransaction($stale, $account, Carbon::parse('2026-12-01'), 'Kroger', -9000);
            $this->fail('A deleted transaction was saved.');
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString('deleted meanwhile', $error->getMessage());
        }

        $this->assertDatabaseCount('postings', 0);
    }

    public function test_account_names_are_unique_ignoring_case_and_spaces(): void
    {
        $entity = Entity::factory()->create();
        Account::factory()->create(['name' => 'TD Chequing', 'entity_id' => $entity->id]);
        $other = Account::factory()->create(['name' => 'Chase Savings', 'entity_id' => $entity->id]);
        $user = User::factory()->create();

        Volt::actingAs($user)->test('accounts.index')
            ->set('name', ' td   chequing')->set('entity_id', $entity->id)->set('currency', 'USD')
            ->call('addAccount')
            ->assertHasErrors('name');

        Volt::actingAs($user)->test('accounts.show', ['account' => $other])
            ->set('name', 'TD CHEQUING')
            ->call('save')
            ->assertHasErrors('name');

        $this->assertSame(2, Account::count());
    }

    public function test_a_rule_match_is_trimmed_before_its_length_is_checked(): void
    {
        $envelope = Envelope::factory()->create();

        Volt::actingAs(User::factory()->create())->test('rules.index')
            ->set('match', '  K  ')
            ->set('envelope_id', (string) $envelope->id)
            ->call('save')
            ->assertHasErrors(['match' => 'min']);

        $this->assertSame(0, Rule::count());
    }

    public function test_an_envelope_with_rules_is_not_deleted_with_them(): void
    {
        $envelope = Envelope::factory()->create();
        Rule::factory()->create(['match' => 'kroger', 'envelope_id' => $envelope->id]);

        Volt::actingAs(User::factory()->create())->test('envelopes.show', ['envelope' => $envelope])
            ->call('delete')
            ->assertHasErrors('delete')
            ->assertSee('Rules first');

        $this->assertModelExists($envelope);
        $this->assertSame(1, Rule::count());
    }

    public function test_an_envelope_holding_an_investment_is_not_deleted(): void
    {
        $investment = Investment::factory()->create();

        Volt::actingAs(User::factory()->create())->test('envelopes.show', ['envelope' => $investment->envelope])
            ->call('delete')
            ->assertHasErrors('delete');

        $this->assertModelExists($investment->envelope);
    }

    public function test_a_sold_investment_can_be_deleted(): void
    {
        $investment = Investment::factory()->create(['name' => 'Old flat']);
        Ledger::setHoldingOpening($investment, 100_000_00, Carbon::parse('2025-01-01'));
        Ledger::markSold($investment, Carbon::parse('2026-06-01'));

        Ledger::deleteHolding($investment->fresh());

        $this->assertNull(Investment::find($investment->id));
        $this->assertSame(0, Entry::query()->where('investment_id', $investment->id)->count());
    }

    public function test_combining_across_currencies_says_what_to_do(): void
    {
        $cad = Account::factory()->create(['currency' => 'CAD']);
        $usd = Account::factory()->create(['currency' => 'USD']);
        $a = Ledger::recordTransaction($cad, Carbon::parse('2026-12-01'), 'A', -1_000);
        $b = Ledger::recordTransaction($usd, Carbon::parse('2026-12-01'), 'B', -1_000);

        $this->expectExceptionMessage('Combine transactions in one currency only.');
        Ledger::combine(collect([$a, $b]));
    }
}
