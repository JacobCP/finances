<?php

namespace Tests\Feature;

use App\Enums\Currency;
use App\Models\Account;
use App\Models\Category;
use App\Models\Entry;
use App\Models\Envelope;
use App\Models\Tag;
use App\Models\User;
use App\Support\Balances;
use App\Support\Ledger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * .specs/finances.md, Transactions: a split spreads one transaction across
 * envelopes and categories, each part with its own description and tags.
 * Combined lines arrive with imports (part 2) and are tested there.
 */
class SplitAndCombineTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_split_spreads_one_transaction_across_envelopes(): void
    {
        $account = Account::factory()->create();
        $month = Envelope::factory()->create();
        $presents = Envelope::factory()->create();
        $groceries = Category::factory()->create();
        $pesach = Tag::factory()->create();

        $entry = Ledger::recordTransaction($account, Carbon::parse('2026-12-04'), 'Costco', -21215, [
            ['envelope_id' => $month->id, 'amount' => -16000, 'category_id' => $groceries->id, 'description' => 'Food', 'tags' => [$pesach->id]],
            ['envelope_id' => $presents->id, 'amount' => -5215, 'description' => 'Gift'],
        ]);

        $this->assertSame(-21215, Balances::account($account));
        $this->assertSame(-16000, Balances::envelope($month->id, Currency::CAD));
        $this->assertSame(-5215, Balances::envelope($presents->id, Currency::CAD));
        $this->assertSame(0, $entry->toPlace());
        $this->assertTrue(Balances::check()['CAD']['balanced']);

        $food = $entry->envelopePostings()->where('envelope_id', $month->id)->sole();
        $this->assertSame('Food', $food->description);
        $this->assertTrue($food->category->is($groceries));
        $this->assertSame([$pesach->id], $food->tags->pluck('id')->all());
    }

    public function test_the_form_records_splits_and_a_blank_part_takes_the_rest(): void
    {
        $account = Account::factory()->create(['name' => 'TD Chequing']);
        $month = Envelope::factory()->create();
        $presents = Envelope::factory()->create();
        $tag = Tag::factory()->create();

        Volt::actingAs(User::factory()->create())
            ->test('transactions.edit')
            ->set('account_id', $account->id)
            ->set('date', '2026-12-04')
            ->set('payee', 'Costco')
            ->set('direction', 'out')
            ->set('amount', '212.15')
            ->set('splits.0.envelope_id', $month->id)
            ->set('splits.0.amount', '160')
            ->call('toggleTag', 0, $tag->id)
            ->call('addSplit')
            ->set('splits.1.envelope_id', $presents->id)
            ->set('notes', 'Before Pesach')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('transactions.show', Entry::sole()));

        $entry = Entry::sole();
        $this->assertSame('Before Pesach', $entry->notes);
        $this->assertSame(-21215, Balances::account($account));
        $this->assertSame(-16000, Balances::envelope($month->id, Currency::CAD));
        $this->assertSame(-5215, Balances::envelope($presents->id, Currency::CAD));
        $this->assertSame([$tag->id], $entry->envelopePostings()->where('envelope_id', $month->id)->sole()->tags->pluck('id')->all());
    }

    public function test_editing_replaces_both_sides_and_a_short_split_leaves_the_rest_to_place(): void
    {
        $account = Account::factory()->create();
        $month = Envelope::factory()->create();
        $entry = Ledger::recordTransaction($account, Carbon::parse('2026-12-04'), 'Kroger', -8420, [
            ['envelope_id' => $month->id, 'amount' => -8420],
        ]);

        Volt::actingAs(User::factory()->create())
            ->test('transactions.edit', ['entry' => $entry])
            ->assertSet('amount', '84.20')
            ->assertSet('splits.0.amount', '84.20')
            ->set('amount', '100')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Saved.');

        $this->assertSame(-10000, Balances::account($account));
        $this->assertSame(-8420, Balances::envelope($month->id, Currency::CAD));
        $this->assertSame(-1580, $entry->fresh()->toPlace());
    }

    public function test_an_amount_without_an_envelope_is_refused_with_what_to_do(): void
    {
        $account = Account::factory()->create();

        Volt::actingAs(User::factory()->create())
            ->test('transactions.edit')
            ->set('account_id', $account->id)
            ->set('amount', '10')
            ->set('splits.0.envelope_id', null)
            ->set('splits.0.amount', '10')
            ->call('save')
            ->assertHasErrors('splits.0.envelope_id');

        $this->assertSame(0, Entry::count());
    }

    public function test_a_new_transaction_starts_in_the_accounts_usual_envelope(): void
    {
        $month = Envelope::factory()->create();
        $account = Account::factory()->create(['usual_envelope_id' => $month->id]);

        Volt::actingAs(User::factory()->create())
            ->test('transactions.edit')
            ->set('account_id', $account->id)
            ->assertSet('splits.0.envelope_id', $month->id);
    }
}
