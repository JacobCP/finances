<?php

namespace Tests\Feature;

use App\Enums\Currency;
use App\Models\Account;
use App\Models\Entry;
use App\Models\Envelope;
use App\Models\User;
use App\Support\Balances;
use App\Support\Ledger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * The command bar reads a line as an entry: `84.20 Kroger Month Money`
 * (.specs/design.md, Direction). Amount first, envelope at the end, an
 * account anywhere or the last one used, the payee what is left.
 */
class CommandBarTest extends TestCase
{
    use RefreshDatabase;

    private function bar()
    {
        return Volt::actingAs(User::factory()->create())->test('command-bar');
    }

    public function test_an_empty_line_says_what_to_type(): void
    {
        $this->bar()
            ->set('line', '')
            ->call('run')
            ->assertHasErrors(['line' => 'required'])
            ->assertSee('Type an entry, such as 84.20 Kroger Month Money.');
    }

    public function test_a_line_records_a_purchase_placed_in_its_envelope(): void
    {
        $account = Account::factory()->create(['name' => 'TD Chequing']);
        $month = Envelope::factory()->create(['name' => 'Month Money']);

        $this->bar()
            ->set('line', '84.20 Kroger Month Money')
            ->call('run')
            ->assertHasNoErrors()
            ->assertSet('line', '')
            ->assertSee('Recorded 84.20 CAD at Kroger out of TD Chequing, placed in Month Money.')
            ->assertDispatched('ledger-changed');

        $entry = Entry::sole();
        $this->assertSame('Kroger', $entry->payee);
        $this->assertSame(-8420, Balances::account($account));
        $this->assertSame(-8420, Balances::envelope($month->id, Currency::CAD));
        $this->assertSame(0, $entry->toPlace());
    }

    public function test_a_plus_sign_is_money_in_and_names_match_regardless_of_case(): void
    {
        Account::factory()->create(['name' => 'TD Chequing']);
        $month = Envelope::factory()->create(['name' => 'Month Money']);

        $this->bar()->set('line', '+1,200 Salary month money')->call('run')->assertHasNoErrors();

        $this->assertSame(120000, Balances::envelope($month->id, Currency::CAD));
    }

    public function test_an_account_named_in_the_line_is_used_and_left_out_of_the_payee(): void
    {
        Account::factory()->create(['name' => 'TD Chequing']);
        $amex = Account::factory()->usd()->create(['name' => 'Amex']);
        $month = Envelope::factory()->create(['name' => 'Month Money']);

        $this->bar()->set('line', '12.50 Shell Station Amex Month Money')->call('run')->assertHasNoErrors();

        $entry = Entry::sole();
        $this->assertSame('Shell Station', $entry->payee);
        $this->assertSame(-1250, Balances::account($amex));
        // The envelope side takes the account's currency.
        $this->assertSame(-1250, Balances::envelope($month->id, Currency::USD));
    }

    public function test_without_an_account_it_uses_the_one_the_last_transaction_used(): void
    {
        Account::factory()->create(['name' => 'TD Chequing']);
        $chase = Account::factory()->usd()->create(['name' => 'Chase']);
        Ledger::recordTransaction($chase, Carbon::parse('2026-12-01'), 'Earlier', -100);

        $this->bar()->set('line', '5 Coffee')->call('run')->assertHasNoErrors();

        $this->assertSame(-600, Balances::account($chase));
    }

    public function test_two_accounts_with_one_name_are_told_apart_by_currency(): void
    {
        Account::factory()->create(['name' => 'Cash']);
        $usd = Account::factory()->usd()->create(['name' => 'Cash']);

        $this->bar()
            ->set('line', '20 Pizza Cash')
            ->call('run')
            ->assertSee('Two accounts are called Cash. Add the currency, such as Cash CAD.')
            ->assertSet('line', '20 Pizza Cash');

        $this->bar()->set('line', '20 Pizza Cash USD')->call('run');
        $this->assertSame(-2000, Balances::account($usd));
    }

    public function test_no_envelope_named_leaves_it_to_place(): void
    {
        Account::factory()->create(['name' => 'TD Chequing']);
        Envelope::factory()->create(['name' => 'Month Money']);

        $this->bar()
            ->set('line', '84.20 Kroger Monthly')
            ->call('run')
            ->assertSee('It waits to be placed in an envelope.');

        $entry = Entry::sole();
        $this->assertSame('Kroger Monthly', $entry->payee);
        $this->assertSame(-8420, $entry->toPlace());
        $this->assertFalse(Balances::check()['CAD']['balanced']);
    }

    public function test_a_line_it_cannot_read_is_kept_with_what_to_change(): void
    {
        Account::factory()->create(['name' => 'TD Chequing']);

        $this->bar()
            ->set('line', 'Kroger 84.20')
            ->call('run')
            ->assertSee('Start with the amount, such as 84.20 Kroger Month Money.')
            ->assertSet('line', 'Kroger 84.20');

        $this->assertSame(0, Entry::count());
    }

    public function test_it_asks_for_an_account_before_there_is_one(): void
    {
        $this->bar()
            ->set('line', '84.20 Kroger')
            ->call('run')
            ->assertSee('Add an account first, under Accounts.');
    }
}
