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
 * envelopes and categories, each part with its own description and tags;
 * several bank transactions combine into one line with a date range, the
 * originals staying underneath so Cash still matches the bank.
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

    /** @return array{0: Account, 1: list<Entry>} */
    private function threeKrogerTrips(): array
    {
        $account = Account::factory()->create();
        Ledger::setOpening($account, Currency::CAD, 100000, Carbon::parse('2026-11-30'));
        $trips = [
            Ledger::recordTransaction($account, Carbon::parse('2026-12-02'), 'Kroger', -8420),
            Ledger::recordTransaction($account, Carbon::parse('2026-12-06'), 'Kroger', -5000),
            Ledger::recordTransaction($account, Carbon::parse('2026-12-12'), 'Kroger', -2580),
        ];

        return [$account, $trips];
    }

    public function test_a_combined_line_keeps_its_originals_and_the_bank_balance(): void
    {
        [$account, $trips] = $this->threeKrogerTrips();
        $month = Envelope::factory()->create();
        $envelope = Envelope::factory()->create();
        Ledger::setOpening($envelope, Currency::CAD, 100000, Carbon::parse('2026-11-30'));

        $line = Ledger::combine($trips);

        $this->assertSame('Kroger', $line->payee);
        $this->assertSame('2026-12-12', $line->date->toDateString());
        $this->assertSame(3, $line->originals()->count());
        // The bank side is untouched: every original keeps its own amount.
        $this->assertSame(100000 - 16000, Balances::account($account));
        $this->assertSame(-16000, $line->realAmount());
        // One line waits in review, not three.
        $this->assertSame([$line->id], Entry::query()->waiting()->pluck('id')->all());

        Ledger::place($line, $month->id);

        $this->assertSame(0, $line->fresh()->toPlace());
        $this->assertSame(-16000, Balances::envelope($month->id, Currency::CAD));
        $this->assertSame(100000 - 16000, Balances::account($account));
        $this->assertTrue(Balances::check()['CAD']['balanced']);
        $this->assertSame(0, Entry::query()->waiting()->count());
        foreach ($trips as $trip) {
            $this->assertSame(0, $trip->fresh()->toPlace());
        }
    }

    public function test_combining_from_review_then_splitting_the_line(): void
    {
        [$account, $trips] = $this->threeKrogerTrips();
        $month = Envelope::factory()->create();
        $presents = Envelope::factory()->create();

        Volt::actingAs(User::factory()->create())
            ->test('review.index')
            ->set('selected', array_map(fn ($t) => (string) $t->id, $trips))
            ->call('combine')
            ->assertHasNoErrors()
            ->assertSee('Combined 3 into one line.');

        $line = Entry::where('kind', 'combined')->sole();

        Volt::actingAs(User::factory()->create())
            ->test('transactions.combined', ['entry' => $line])
            ->set('payee', 'Kroger, early December')
            ->set('splits.0.envelope_id', $month->id)
            ->set('splits.0.amount', '150')
            ->call('addSplit')
            ->set('splits.1.envelope_id', $presents->id)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Saved.');

        $this->assertSame(-15000, Balances::envelope($month->id, Currency::CAD));
        $this->assertSame(-1000, Balances::envelope($presents->id, Currency::CAD));
        $this->assertSame('Kroger, early December', $line->fresh()->payee);
        $this->assertSame(84000, Balances::account($account));
    }

    public function test_combining_moves_what_the_originals_had_placed_onto_the_line(): void
    {
        $account = Account::factory()->create();
        $month = Envelope::factory()->create();
        $a = Ledger::recordTransaction($account, Carbon::parse('2026-12-02'), 'Metro', -1000, [['envelope_id' => $month->id, 'amount' => -400]]);
        $b = Ledger::recordTransaction($account, Carbon::parse('2026-12-03'), 'Metro', -2000);

        $line = Ledger::combine([$a, $b]);

        $this->assertSame(-400, Balances::envelope($month->id, Currency::CAD));
        $this->assertSame(-2600, $line->toPlace());
        $this->assertSame(0, $a->fresh()->envelopePostings()->count());
    }

    public function test_taking_a_line_apart_puts_each_original_where_the_line_went(): void
    {
        [$account, $trips] = $this->threeKrogerTrips();
        $month = Envelope::factory()->create();
        $line = Ledger::combine($trips);
        Ledger::place($line, $month->id);

        Ledger::uncombine($line);

        $this->assertNull(Entry::find($line->id));
        $this->assertSame(-16000, Balances::envelope($month->id, Currency::CAD));
        foreach ($trips as $trip) {
            $trip = $trip->fresh();
            $this->assertNull($trip->combined_id);
            $this->assertSame(0, $trip->toPlace());
        }
    }

    public function test_an_original_taken_out_or_deleted_leaves_the_line_honest(): void
    {
        [$account, $trips] = $this->threeKrogerTrips();
        $line = Ledger::combine($trips);

        Ledger::takeOut($trips[0]->fresh());
        $this->assertSame(2, $line->originals()->count());
        $this->assertEqualsCanonicalizing([$line->id, $trips[0]->id], Entry::query()->waiting()->pluck('id')->all());

        // The last original going takes the line with it, so no envelope
        // money is left that no account holds.
        Ledger::deleteTransaction($trips[1]->fresh());
        $trips[2]->fresh()->delete();
        $this->assertNull(Entry::find($line->id));
    }

    public function test_taking_an_original_out_of_a_placed_line_keeps_envelopes_honest(): void
    {
        [$account, $trips] = $this->threeKrogerTrips();
        $month = Envelope::factory()->create();
        Ledger::setOpening($month, Currency::CAD, 100000, Carbon::parse('2026-11-30'));
        $line = Ledger::combine($trips);
        Ledger::place($line, $month->id);

        Ledger::takeOut($trips[0]->fresh());

        // The line's placement counted the trip taken out, so the line waits
        // again for what is left, and nothing is placed twice.
        $this->assertSame(-7580, $line->fresh()->toPlace());
        $this->assertSame(-8420, $trips[0]->fresh()->toPlace());
        $this->assertSame(100000, Balances::envelope($month->id, Currency::CAD));
        $this->assertSame(-16000, Balances::check()['CAD']['toPlace']);
    }

    public function test_saving_a_line_keeps_the_tags_its_splits_carried(): void
    {
        $account = Account::factory()->create();
        $month = Envelope::factory()->create();
        $pesach = Tag::factory()->create();
        $a = Ledger::recordTransaction($account, Carbon::parse('2026-12-02'), 'Metro', -1000, [['envelope_id' => $month->id, 'amount' => -1000, 'tags' => [$pesach->id]]]);
        $b = Ledger::recordTransaction($account, Carbon::parse('2026-12-03'), 'Metro', -2000);
        $line = Ledger::combine([$a, $b]);

        Volt::actingAs(User::factory()->create())
            ->test('transactions.combined', ['entry' => $line])
            ->set('notes', 'Yom tov shopping')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame([$pesach->id], $line->fresh()->envelopePostings()->sole()->tags->pluck('id')->all());
    }

    public function test_a_combined_line_keeps_one_currency(): void
    {
        $cad = Account::factory()->create();
        $usd = Account::factory()->usd()->create();
        $a = Ledger::recordTransaction($cad, Carbon::parse('2026-12-02'), 'Amazon', -1000);
        $b = Ledger::recordTransaction($usd, Carbon::parse('2026-12-02'), 'Amazon', -1000);

        Volt::actingAs(User::factory()->create())
            ->test('review.index')
            ->set('selected', [(string) $a->id, (string) $b->id])
            ->call('combine')
            ->assertHasErrors('combine');

        $this->assertSame(0, Entry::where('kind', 'combined')->count());
    }

    public function test_combined_lines_show_once_in_transactions_and_their_originals_open(): void
    {
        [$account, $trips] = $this->threeKrogerTrips();
        $line = Ledger::combine($trips);

        $this->actingAs(User::factory()->create());
        $this->get('/transactions')->assertOk()->assertSee('Combined · 3')->assertSee(route('combined.show', $line), false);
        $this->get("/combined/{$line->id}")->assertOk()->assertSee('From the bank');
        $this->get("/transactions/{$trips[0]->id}")->assertOk()->assertSee('which places it');
        $this->get("/accounts/{$account->id}")->assertOk()->assertSee('In a combined line');
    }
}
