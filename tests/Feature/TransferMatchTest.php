<?php

namespace Tests\Feature;

use App\Enums\Currency;
use App\Enums\EntryKind;
use App\Models\Account;
use App\Models\Entry;
use App\Models\Envelope;
use App\Models\User;
use App\Support\Balances;
use App\Support\Ledger;
use App\Support\Transfers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * .specs/finances.md, Done when: two bank transactions match into one
 * transfer, with an optional envelope move. Plus: Review offers the pairs,
 * a fee waits to be placed, and taking one side away undoes the match.
 */
class TransferMatchTest extends TestCase
{
    use RefreshDatabase;

    private Account $chequing;

    private Account $visa;

    private Envelope $month;

    private Envelope $savings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chequing = Account::factory()->create(['name' => 'TD Chequing']);
        $this->visa = Account::factory()->create(['name' => 'Visa']);
        $this->month = Envelope::factory()->create(['name' => 'Month Money']);
        $this->savings = Envelope::factory()->create(['name' => 'Savings']);
    }

    private function pair(int $out = -50000, int $in = 50000): array
    {
        return [
            Ledger::recordTransaction($this->chequing, Carbon::parse('2026-12-03'), 'PAYMENT VISA', $out, externalId: 'a'),
            Ledger::recordTransaction($this->visa, Carbon::parse('2026-12-04'), 'PAYMENT THANK YOU', $in, externalId: 'b'),
        ];
    }

    public function test_two_bank_transactions_match_into_one_transfer(): void
    {
        [$out, $in] = $this->pair();
        $this->assertSame(2, Entry::query()->waiting()->count());

        $transfer = Ledger::matchTransfer($in, $out);

        $this->assertSame(EntryKind::Transfer, $transfer->kind);
        $this->assertSame('TD Chequing to Visa', $transfer->payee);
        $this->assertSame(0, Entry::query()->waiting()->count(), 'nothing left to place');
        $this->assertSame(0, $transfer->toPlace());
        $this->assertSame(-50000, Balances::account($this->chequing));
        $this->assertSame(50000, Balances::account($this->visa));
        $this->assertSame(0, Balances::envelope($this->month->id, Currency::CAD));
        $this->assertTrue(Balances::check()['CAD']['balanced']);
    }

    public function test_matching_can_move_money_between_envelopes_at_the_same_time(): void
    {
        [$out, $in] = $this->pair();

        $transfer = Ledger::matchTransfer($out, $in, $this->month->id, $this->savings->id);

        $this->assertSame(-50000, Balances::envelope($this->month->id, Currency::CAD));
        $this->assertSame(50000, Balances::envelope($this->savings->id, Currency::CAD));
        $this->assertSame(0, $transfer->toPlace());
        $this->assertTrue(Balances::check()['CAD']['balanced']);

        Ledger::updateTransferMove($transfer, null, null);
        $this->assertSame(0, Balances::envelope($this->month->id, Currency::CAD));
    }

    public function test_what_the_sides_had_placed_is_replaced_by_the_transfer(): void
    {
        [$out, $in] = $this->pair();
        Ledger::place($out, $this->month->id);

        Ledger::matchTransfer($out, $in);

        $this->assertSame(0, Balances::envelope($this->month->id, Currency::CAD));
        $this->assertTrue(Balances::check()['CAD']['balanced']);
    }

    public function test_a_fee_waits_on_the_transfer_until_placed(): void
    {
        [$out, $in] = $this->pair(-100000, 99500);

        $transfer = Ledger::matchTransfer($out, $in, $this->month->id, $this->savings->id);

        $this->assertSame(-500, $transfer->toPlace());
        $this->assertTrue(Entry::query()->waiting()->whereKey($transfer->id)->exists());
        $this->assertSame(99500, Balances::envelope($this->savings->id, Currency::CAD), 'the move is the smaller side');

        Ledger::place($transfer, $this->month->id);
        $this->assertSame(0, $transfer->toPlace());
        $this->assertTrue(Balances::check()['CAD']['balanced']);

        // Changing the move leaves the fee where it was placed.
        Ledger::updateTransferMove($transfer, null, null);
        $this->assertSame(-500, Balances::envelope($this->month->id, Currency::CAD));
        $this->assertSame(0, $transfer->fresh()->toPlace());
    }

    public function test_what_is_not_a_transfer_is_refused(): void
    {
        $usd = Account::factory()->usd()->create();
        $a = Ledger::recordTransaction($this->chequing, Carbon::parse('2026-12-03'), 'X', -100);
        $b = Ledger::recordTransaction($this->chequing, Carbon::parse('2026-12-03'), 'Y', 100);
        $c = Ledger::recordTransaction($this->visa, Carbon::parse('2026-12-03'), 'Z', -100);
        $d = Ledger::recordTransaction($usd, Carbon::parse('2026-12-03'), 'W', 100);

        foreach ([[$a, $b], [$a, $c], [$a, $d], [$a, $a]] as [$first, $second]) {
            try {
                Ledger::matchTransfer($first, $second);
                $this->fail('matched what is not a transfer');
            } catch (InvalidArgumentException) {
                $this->assertSame(0, Entry::query()->where('kind', EntryKind::Transfer)->count());
            }
        }
    }

    public function test_unmatching_or_losing_a_side_sends_the_sides_back_to_review(): void
    {
        [$out, $in] = $this->pair();
        $transfer = Ledger::matchTransfer($out, $in, $this->month->id, $this->savings->id);

        Ledger::unmatch($transfer);
        $this->assertModelMissing($transfer);
        $this->assertSame(2, Entry::query()->waiting()->count());
        $this->assertSame(0, Balances::envelope($this->savings->id, Currency::CAD));

        $transfer = Ledger::matchTransfer($out->fresh(), $in->fresh());
        Ledger::deleteTransaction($in->fresh());
        $this->assertModelMissing($transfer);
        $this->assertNull($out->fresh()->combined_id);
        $this->assertTrue(Entry::query()->waiting()->whereKey($out->id)->exists());
    }

    public function test_a_side_keeps_its_account_and_direction_while_matched(): void
    {
        [$out, $in] = $this->pair();
        Ledger::matchTransfer($out, $in);

        Volt::actingAs(User::factory()->create())->test('transactions.edit', ['entry' => $in->fresh()])
            ->set('account_id', $this->chequing->id)
            ->call('save')
            ->assertHasErrors('account_id');
        Volt::actingAs(User::factory()->create())->test('transactions.edit', ['entry' => $in->fresh()])
            ->set('direction', 'out')
            ->call('save')
            ->assertHasErrors('account_id');

        $this->assertSame(50000, Balances::account($this->visa));
        // The payee and date are still his to change.
        Volt::actingAs(User::factory()->create())->test('transactions.edit', ['entry' => $in->fresh()])
            ->set('payee', 'Visa payment')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame('Visa payment', $in->fresh()->payee);
    }

    public function test_review_offers_the_pair_and_matches_it_with_a_move(): void
    {
        [$out, $in] = $this->pair();
        Ledger::recordTransaction($this->visa, Carbon::parse('2026-11-01'), 'TOO FAR APART', 50000);

        $suggestions = Transfers::suggestions();
        $this->assertCount(1, $suggestions);
        $this->assertTrue($suggestions[0]['out']->is($out));
        $this->assertTrue($suggestions[0]['in']->is($in));

        Volt::actingAs(User::factory()->create())->test('review.index')
            ->assertSee('TD Chequing → Visa')
            ->set("moves.{$out->id}-{$in->id}.from", $this->month->id)
            ->set("moves.{$out->id}-{$in->id}.to", $this->savings->id)
            ->call('matchTransfer', $out->id, $in->id)
            ->assertHasNoErrors()
            ->assertSee('Matched, with the envelope move.');

        $this->assertSame(EntryKind::Transfer, $out->fresh()->combinedLine->kind);
        $this->assertSame(50000, Balances::envelope($this->savings->id, Currency::CAD));
        $this->assertSame([], Transfers::suggestions());
    }

    public function test_a_transaction_page_offers_its_other_side(): void
    {
        [$out, $in] = $this->pair(-100000, 99500);
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('transactions.show', $out))->assertOk()->assertSee('A transfer?');

        Volt::actingAs($user)->test('transactions.edit', ['entry' => $out])
            ->call('matchWith', $in->id)
            ->assertRedirect(route('transfers.show', $out->fresh()->combined_id));

        $this->actingAs($user)->get(route('transfers.show', $out->fresh()->combined_id))
            ->assertOk()->assertSee('differ by 5.00')->assertSee('Envelope move');
        $this->actingAs($user)->get(route('transactions'))->assertOk()->assertSee('TD Chequing to Visa');
    }
}
