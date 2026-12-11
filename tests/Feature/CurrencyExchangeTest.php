<?php

namespace Tests\Feature;

use App\Enums\Currency;
use App\Enums\EntryKind;
use App\Models\Account;
use App\Models\Entry;
use App\Models\Envelope;
use App\Models\Posting;
use App\Models\User;
use App\Support\Balances;
use App\Support\Ledger;
use App\Support\Rate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * .specs/finances.md, Done when: an exchange creates four linked entries and
 * leaves real balances unchanged. The four are the postings of one exchange
 * entry: the envelope gives one currency and gets the other, and the
 * envelope on the other side does the reverse.
 */
class CurrencyExchangeTest extends TestCase
{
    use RefreshDatabase;

    private Account $cad;

    private Account $usd;

    private Envelope $month;

    private Envelope $savings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cad = Account::factory()->create(['name' => 'TD Chequing']);
        $this->usd = Account::factory()->usd()->create(['name' => 'Chase']);
        $this->month = Envelope::factory()->create(['name' => 'Month Money']);
        $this->savings = Envelope::factory()->create(['name' => 'Long Term Savings']);

        Ledger::recordTransaction($this->cad, Carbon::parse('2026-12-01'), 'Pay', 500000, [['envelope_id' => $this->savings->id, 'amount' => 500000]]);
        Ledger::recordTransaction($this->usd, Carbon::parse('2026-12-01'), 'Support', 200000, [['envelope_id' => $this->month->id, 'amount' => 200000]]);
    }

    public function test_an_exchange_creates_four_linked_entries_and_leaves_real_balances_unchanged(): void
    {
        $exchange = Ledger::exchange($this->month, Currency::USD, 100000, Rate::parse('1.37'), $this->savings, Carbon::parse('2026-12-05'));

        $this->assertSame(EntryKind::Exchange, $exchange->kind);
        $legs = $exchange->postings()->get();
        $this->assertCount(4, $legs, 'four linked legs, one exchange');
        $this->assertSame(0, $legs->whereNotNull('account_id')->count(), 'no account side');
        $this->assertSame(0, (int) $legs->where('currency', Currency::USD)->sum('amount'));
        $this->assertSame(0, (int) $legs->where('currency', Currency::CAD)->sum('amount'));

        $this->assertSame(100000, Balances::envelope($this->month->id, Currency::USD));
        $this->assertSame(137000, Balances::envelope($this->month->id, Currency::CAD));
        $this->assertSame(100000, Balances::envelope($this->savings->id, Currency::USD));
        $this->assertSame(500000 - 137000, Balances::envelope($this->savings->id, Currency::CAD));

        $this->assertSame(500000, Balances::account($this->cad));
        $this->assertSame(200000, Balances::account($this->usd));
        $this->assertTrue(Balances::check()['CAD']['balanced']);
        $this->assertTrue(Balances::check()['USD']['balanced']);

        $this->assertSame(0, Entry::query()->waiting()->count(), 'an exchange never waits in Review');
        $this->assertSame(0, Posting::query()->income()->where('entry_id', $exchange->id)->count(), 'never income');

        $read = Ledger::readExchange($exchange);
        $this->assertTrue($read['envelope']->is($this->month));
        $this->assertTrue($read['otherSide']->is($this->savings));
        $this->assertSame(Currency::USD, $read['from']);
        $this->assertSame(137000, $read['received']);
        $this->assertSame(1370000, $read['rate']);
        $this->assertSame('USD to CAD at 1.37', $exchange->payee);
    }

    public function test_cad_to_usd_divides_by_the_rate_and_rounds_to_the_cent(): void
    {
        $exchange = Ledger::exchange($this->savings, Currency::CAD, 100000, Rate::parse('1.3725'), $this->month, Carbon::parse('2026-12-05'));

        // 1,000.00 / 1.3725 = 728.597…
        $this->assertSame(72860, Ledger::readExchange($exchange)['received']);
        $this->assertSame(72860, Balances::envelope($this->savings->id, Currency::USD));
        $this->assertTrue(Balances::check()['USD']['balanced']);
        $this->assertTrue(Balances::check()['CAD']['balanced']);
    }

    public function test_rates_convert_without_floats(): void
    {
        $this->assertSame(1370000, Rate::parse('1.37'));
        $this->assertSame(1372500, Rate::parse('1,3725'));
        $this->assertNull(Rate::parse('0'));
        $this->assertNull(Rate::parse('-1.3'));
        $this->assertNull(Rate::parse('1.1234567'));
        $this->assertNull(Rate::parse('137'));
        $this->assertSame('1.37', Rate::format(1370000));
        $this->assertSame('1.3725', Rate::format(1372500));
        $this->assertSame('2.00', Rate::format(2000000));
        $this->assertSame(1, Rate::convert(1, Currency::USD, 1370000));
        $this->assertSame(-137, Rate::convert(-100, Currency::USD, 1370000));
        $this->assertSame(137000000000, Rate::convert(Rate::MAX_CENTS, Currency::USD, 1370000));
        $this->assertSame(1000000000000, Rate::convert(Rate::MAX_CENTS, Currency::USD, Rate::MAX));
    }

    public function test_editing_and_deleting_an_exchange_keeps_every_currency_balanced(): void
    {
        $exchange = Ledger::exchange($this->month, Currency::USD, 100000, Rate::parse('1.37'), $this->savings, Carbon::parse('2026-12-05'));

        Ledger::updateExchange($exchange, $this->month, Currency::USD, 50000, Rate::parse('1.40'), $this->savings, Carbon::parse('2026-12-06'), 'At the bank rate');
        $this->assertCount(4, $exchange->postings()->get());
        $this->assertSame(70000, Balances::envelope($this->month->id, Currency::CAD));
        $this->assertSame('At the bank rate', $exchange->fresh()->notes);
        $this->assertTrue(Balances::check()['CAD']['balanced']);

        Ledger::deleteBetweenEnvelopes($exchange);
        $this->assertSame(0, Balances::envelope($this->month->id, Currency::CAD));
        $this->assertSame(200000, Balances::envelope($this->month->id, Currency::USD));
        $this->assertSame(0, Posting::query()->where('entry_id', $exchange->id)->count());
    }

    public function test_an_exchange_with_itself_or_nothing_is_refused(): void
    {
        foreach ([
            fn () => Ledger::exchange($this->month, Currency::USD, 100, 1370000, $this->month, now()),
            fn () => Ledger::exchange($this->month, Currency::USD, 0, 1370000, $this->savings, now()),
            fn () => Ledger::exchange($this->month, Currency::USD, 100, 0, $this->savings, now()),
            // 0.01 CAD at 10 comes to nothing in USD.
            fn () => Ledger::exchange($this->month, Currency::CAD, 1, Rate::MAX, $this->savings, now()),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('an exchange that should be refused was made');
            } catch (InvalidArgumentException) {
                $this->assertSame(0, Entry::query()->where('kind', EntryKind::Exchange)->count());
            }
        }
    }

    public function test_the_page_fills_in_the_last_other_side_and_records_an_exchange(): void
    {
        $user = User::factory()->create();
        Ledger::exchange($this->month, Currency::USD, 100, Rate::parse('1.36'), $this->savings, Carbon::parse('2026-12-02'));

        $this->actingAs($user)->get(route('exchanges.create'))->assertOk()->assertSee('Exchange currency');

        Volt::actingAs($user)->test('exchanges.edit')
            ->assertSet('other_envelope_id', $this->savings->id)
            ->assertSet('rate', '1.36')
            ->set('envelope_id', $this->month->id)
            ->set('from', 'USD')
            ->set('amount', '500')
            ->set('rate', '1.38')
            ->assertSee('690.00')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Month Money exchanged 500.00 USD for 690.00 CAD.');

        $this->assertSame(2, Entry::query()->where('kind', EntryKind::Exchange)->count());
        $this->assertTrue(Balances::check()['CAD']['balanced']);
        $this->assertTrue(Balances::check()['USD']['balanced']);

        $latest = Entry::query()->where('kind', EntryKind::Exchange)->latest('id')->first();
        $this->actingAs($user)->get(route('exchanges.show', $latest))->assertOk()->assertSee('Exchange USD to CAD at 1.38');
        $this->actingAs($user)->get(route('transactions.show', $latest))->assertRedirect(route('exchanges.show', $latest));
    }

    public function test_the_page_says_how_to_fix_a_bad_rate_or_the_same_envelope(): void
    {
        Volt::actingAs(User::factory()->create())->test('exchanges.edit')
            ->set('envelope_id', $this->month->id)
            ->set('other_envelope_id', $this->month->id)
            ->set('amount', '500')
            ->set('rate', '137')
            ->call('save')
            ->assertHasErrors(['envelope_id' => 'different', 'rate'])
            ->assertSee('Pick another envelope to take the other side.')
            ->assertSee('such as 1.37');

        $this->assertSame(0, Entry::query()->where('kind', EntryKind::Exchange)->count());
    }

    public function test_a_move_page_is_not_an_exchange_page(): void
    {
        $move = Ledger::recordMove($this->savings, $this->month, Currency::CAD, 100, now());

        $this->actingAs(User::factory()->create())->get(route('exchanges.show', $move))->assertNotFound();
    }
}
