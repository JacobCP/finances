<?php

namespace Tests\Feature;

use App\Enums\Currency;
use App\Models\Account;
use App\Models\Envelope;
use App\Models\User;
use App\Support\Balances;
use App\Support\Ledger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * .specs/finances.md, Envelopes: per currency, all envelopes' Cash equals all
 * accounts' balances. A mismatch is "not balanced" with the amount left to
 * place. An envelope may go negative.
 */
class EnvelopeBalanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_currency_balances_on_its_own(): void
    {
        $cad = Account::factory()->create();
        $usd = Account::factory()->usd()->create();
        $envelope = Envelope::factory()->create();
        $day = Carbon::parse('2026-12-01');

        Ledger::setOpening($cad, Currency::CAD, 100000, $day);
        Ledger::setOpening($envelope, Currency::CAD, 100000, $day);
        Ledger::setOpening($usd, Currency::USD, 5000, $day);

        $check = Balances::check();

        $this->assertTrue($check['CAD']['balanced']);
        $this->assertSame(0, $check['CAD']['toPlace']);
        $this->assertFalse($check['USD']['balanced']);
        $this->assertSame(5000, $check['USD']['toPlace']);
        $this->assertSame(5000, $check['USD']['accounts']);
        $this->assertSame(0, $check['USD']['envelopes']);
    }

    public function test_placing_a_transaction_keeps_it_balanced_and_an_unplaced_one_does_not(): void
    {
        $account = Account::factory()->create();
        $envelope = Envelope::factory()->create();
        $day = Carbon::parse('2026-12-02');

        Ledger::recordTransaction($account, $day, 'Kroger', -8420, [['envelope_id' => $envelope->id, 'amount' => -8420]]);
        $this->assertTrue(Balances::check()['CAD']['balanced']);

        Ledger::recordTransaction($account, $day, 'Deposit', 115618);
        $check = Balances::check()['CAD'];
        $this->assertFalse($check['balanced']);
        $this->assertSame(115618, $check['toPlace']);
    }

    public function test_an_envelope_may_go_negative_and_shows_in_red(): void
    {
        $account = Account::factory()->create();
        $presents = Envelope::factory()->create(['name' => 'Presents']);

        Ledger::recordTransaction($account, Carbon::parse('2026-12-03'), 'Toy store', -12035, [
            ['envelope_id' => $presents->id, 'amount' => -12035],
        ]);

        $this->assertSame(-12035, Balances::envelope($presents->id, Currency::CAD));
        $this->assertTrue(Balances::check()['CAD']['balanced']);

        $this->actingAs(User::factory()->create())
            ->get('/envelopes')
            ->assertOk()
            ->assertSee('Presents')
            ->assertSee('text-alert', false)
            ->assertSee('−120.35');
    }

    public function test_the_envelopes_page_shows_the_balance_check(): void
    {
        $account = Account::factory()->usd()->create();
        Ledger::setOpening($account, Currency::USD, 115618, Carbon::parse('2026-12-01'));

        $this->actingAs(User::factory()->create())
            ->get('/envelopes')
            ->assertOk()
            ->assertSee('Canadian dollars')
            ->assertSee('Balanced')
            ->assertSee('US dollars')
            ->assertSee('1,156.18 to place');
    }
}
