<?php

namespace Tests\Feature;

use App\Enums\BalanceSource;
use App\Enums\BankProvider;
use App\Enums\Currency;
use App\Enums\EntryKind;
use App\Models\Account;
use App\Models\BalanceCheck;
use App\Models\BankConnection;
use App\Models\Category;
use App\Models\Entry;
use App\Models\Envelope;
use App\Models\Posting;
use App\Models\User;
use App\Support\Balances;
use App\Support\Ledger;
use App\Support\Reconciliation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * .specs/finances.md, Done when: a correction entry clears a difference
 * against a bank or entered balance. A feed-connected account is checked
 * against the bank's balance; any other against one Jacob enters on a date.
 */
class ReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_correction_clears_a_difference_against_an_entered_balance(): void
    {
        $cash = Account::factory()->create(['name' => 'Wallet']);
        $month = Envelope::factory()->create(['name' => 'Month Money']);
        Ledger::setOpening($cash, Currency::CAD, 20000, Carbon::parse('2026-12-01'));
        Ledger::setOpening($month, Currency::CAD, 20000, Carbon::parse('2026-12-01'));
        Ledger::recordTransaction($cash, Carbon::parse('2026-12-03'), 'Coffee', -500, [['envelope_id' => $month->id, 'amount' => -500]]);
        // After the day counted: it must not count against the 5th.
        Ledger::recordTransaction($cash, Carbon::parse('2026-12-08'), 'Later', -1000, [['envelope_id' => $month->id, 'amount' => -1000]]);

        $page = Volt::actingAs(User::factory()->create())->test('accounts.show', ['account' => $cash])
            ->set('check_amount', '180.00')
            ->set('check_date', '2026-12-05')
            ->call('enterBalance')
            ->assertHasNoErrors()
            ->assertSee('Off by 15.00');

        $status = Reconciliation::status($cash);
        $this->assertSame(19500, $status['books']);
        $this->assertSame(-1500, $status['difference']);

        $page->set('correction_envelope_id', $month->id)
            ->set('correction_note', 'Lost a twenty, found a five')
            ->call('correct')
            ->assertHasNoErrors()
            ->assertSee('Matches');

        $correction = Entry::query()->where('kind', EntryKind::Correction)->sole();
        $this->assertSame('Lost a twenty, found a five', $correction->notes);
        $this->assertSame('2026-12-05', $correction->date->toDateString());
        $this->assertSame(0, Reconciliation::status($cash)['difference']);
        $this->assertSame(20000 - 500 - 1000 - 1500, Balances::account($cash));
        $this->assertTrue(Balances::check()['CAD']['balanced'], 'placed in the envelope, so the books still balance');
    }

    public function test_a_feed_account_is_checked_against_the_banks_balance(): void
    {
        $connection = BankConnection::create(['provider' => BankProvider::Plaid, 'institution' => 'TD', 'credentials' => 'x']);
        $account = Account::factory()->create(['bank_connection_id' => $connection->id, 'feed_account_id' => 'chq']);
        Ledger::recordTransaction($account, Carbon::parse('2026-12-02'), 'Deposit', 10000);
        // A statement balance is not what a fed account is checked against.
        BalanceCheck::create(['account_id' => $account->id, 'date' => '2026-12-09', 'amount' => 1, 'source' => BalanceSource::Statement]);
        BalanceCheck::create(['account_id' => $account->id, 'date' => '2026-12-08', 'amount' => 9750, 'source' => BalanceSource::Bank]);

        $this->assertSame(-250, Reconciliation::status($account)['difference']);
        $this->assertSame([$account->id => -250], Reconciliation::differences());

        $this->actingAs(User::factory()->create())->get(route('accounts.show', $account))
            ->assertOk()->assertSee('Against the bank')->assertSee('Off by 2.50');
        $this->actingAs(User::factory()->create())->get(route('accounts'))
            ->assertOk()->assertSee('Off from the bank by 2.50');

        Ledger::correct($account, Carbon::parse('2026-12-08'), -250, 'Monthly fee not in the feed');

        $this->assertSame([], Reconciliation::differences());
        // No envelope given: it waits in review, and the balance check shows it.
        $correction = Entry::query()->where('kind', EntryKind::Correction)->sole();
        $this->assertTrue(Entry::query()->waiting()->whereKey($correction->id)->exists());
        $this->assertSame(-250, Balances::check()['CAD']['toPlace'] - 10000);
    }

    public function test_a_correction_is_never_income(): void
    {
        $account = Account::factory()->create();
        $envelope = Envelope::factory()->create();
        $income = Category::factory()->create(['kind' => 'income']);
        $entry = Ledger::correct($account, Carbon::parse('2026-12-08'), 5000, 'Interest the feed missed', $envelope->id);
        $entry->envelopePostings()->update(['category_id' => $income->id]);

        $this->assertSame(0, Posting::query()->income()->count());
    }

    public function test_a_correction_needs_a_note(): void
    {
        $account = Account::factory()->create();
        Reconciliation::enter($account, Carbon::parse('2026-12-05'), 100);

        Volt::actingAs(User::factory()->create())->test('accounts.show', ['account' => $account])
            ->set('correction_note', '   ')
            ->call('correct')
            ->assertHasErrors('correction_note');

        $this->assertSame(0, Entry::query()->count());
    }
}
