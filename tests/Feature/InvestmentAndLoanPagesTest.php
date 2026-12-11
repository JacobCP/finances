<?php

namespace Tests\Feature;

use App\Enums\Currency;
use App\Enums\InvestmentRole;
use App\Models\Account;
use App\Models\Category;
use App\Models\Commitment;
use App\Models\Envelope;
use App\Models\Investment;
use App\Models\InvestmentGroup;
use App\Models\Loan;
use App\Models\User;
use App\Support\Balances;
use App\Support\Investments;
use App\Support\Ledger;
use App\Support\Loans;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Livewire\Volt\Volt;
use Tests\TestCase;

/** The investments and loans pages, and Assets and Loans on envelopes. */
class InvestmentAndLoanPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_page_opens_and_shows_assets_and_loans(): void
    {
        $bank = Account::factory()->create();
        $envelope = Envelope::factory()->create(['name' => 'Nonna Money']);
        $investment = Investment::factory()->create(['name' => 'Pine Street', 'envelope_id' => $envelope->id]);
        Ledger::recordInvestmentMoney($investment, $bank, Carbon::parse('2026-01-01'), InvestmentRole::CapitalIn, 41_200_000);
        Ledger::value($investment, Carbon::parse('2026-06-01'), 42_000_000);
        Commitment::create(['investment_id' => $investment->id, 'amount' => 100_000, 'description' => 'Deposit']);
        $loan = Loan::factory()->taken()->create(['name' => 'Mortgage', 'envelope_id' => $envelope->id, 'investment_id' => $investment->id]);
        Ledger::setHoldingOpening($loan, 18_640_000, Carbon::parse('2026-01-01'));
        $valuation = $investment->entries()->where('kind', 'revaluation')->sole();

        $this->actingAs(User::factory()->create());

        $this->get('/investments')->assertOk()->assertSee('Pine Street')->assertSee('420,000.00');
        $this->get("/investments/{$investment->id}")->assertOk()->assertSee('Appreciation')->assertSee('Deposit')->assertSee('Mortgage')->assertSee('equity');
        $this->get('/loans')->assertOk()->assertSee('Mortgage')->assertSee('owed')->assertSee('186,400.00');
        $this->get("/loans/{$loan->id}")->assertOk()->assertSee('186,400.00');
        $this->get('/envelopes')->assertOk()->assertSee('420,000.00')->assertSee('186,400.00');
        $this->get("/envelopes/{$envelope->id}")->assertOk()->assertSee('Assets')->assertSee('Promised');
        // Entries without an account side open on their own page.
        $this->get("/transactions/{$valuation->id}")->assertRedirect("/investments/{$investment->id}");
    }

    public function test_an_investment_is_added_with_a_group_and_an_opening_value(): void
    {
        $envelope = Envelope::factory()->create();
        $group = InvestmentGroup::create(['name' => 'Properties']);

        Volt::actingAs(User::factory()->create())
            ->test('investments.index')
            ->set('name', 'Pine Street')
            ->set('envelope_id', $envelope->id)
            ->set('currency', 'USD')
            ->set('group_ids', [$group->id])
            ->set('opening', '412,000')
            ->set('opening_date', '2025-01-01')
            ->call('add')
            ->assertHasNoErrors();

        $investment = Investment::sole();
        $this->assertSame(Currency::USD, $investment->currency);
        $this->assertTrue($investment->groups->first()->is($group));
        $this->assertSame(41_200_000, Investments::value($investment));
    }

    public function test_investment_names_are_unique(): void
    {
        $envelope = Envelope::factory()->create();
        Investment::factory()->create(['name' => 'Pine Street']);

        Volt::actingAs(User::factory()->create())
            ->test('investments.index')
            ->set('name', ' pine  street')
            ->set('envelope_id', $envelope->id)
            ->call('add')
            ->assertHasErrors(['name']);
    }

    public function test_money_valuations_links_and_commitments_from_the_investment_page(): void
    {
        $bank = Account::factory()->create();
        $envelope = Envelope::factory()->create();
        Ledger::setOpening($bank, Currency::CAD, 10_000_000, Carbon::parse('2026-01-01'));
        Ledger::setOpening($envelope, Currency::CAD, 10_000_000, Carbon::parse('2026-01-01'));
        $investment = Investment::factory()->create(['envelope_id' => $envelope->id]);
        $gain = Category::factory()->income()->create();
        $other = Ledger::recordTransaction($bank, Carbon::parse('2026-02-01'), 'Dividend', 5_000);

        $page = Volt::actingAs(User::factory()->create())
            ->test('investments.show', ['investment' => $investment])
            ->set('role', 'capital_in')
            ->set('account_id', $bank->id)
            ->set('money_amount', '25,000')
            ->set('money_date', '2026-02-01')
            ->call('recordMoney')
            ->assertHasNoErrors()
            ->set('valuation_value', '26,000')
            ->set('valuation_date', '2026-06-01')
            ->set('valuation_category_id', $gain->id)
            ->call('saveValuation')
            ->assertHasNoErrors()
            ->set('link_entry_id', $other->id)
            ->set('link_role', 'income')
            ->call('link')
            ->assertHasNoErrors()
            ->set('commitment_amount', '5,000')
            ->set('commitment_description', 'Second deposit')
            ->call('addCommitment')
            ->assertHasNoErrors()
            ->assertDispatched('ledger-changed');

        $this->assertSame(2_600_000, Investments::value($investment));
        $this->assertSame($investment->id, $other->fresh()->investment_id);
        $this->assertSame(500_000, Investments::promised()[$envelope->id]['CAD']);
        $this->assertSame(100_000, Investments::maaser($investment)['income']);

        // A role that does not match the money says so.
        $page->set('role', 'income')->set('money_amount', '-5')->call('recordMoney')->assertHasErrors(['money_amount']);
    }

    public function test_selling_values_what_is_left_at_nothing(): void
    {
        $bank = Account::factory()->create();
        $investment = Investment::factory()->create();
        Ledger::recordInvestmentMoney($investment, $bank, Carbon::parse('2025-01-01'), InvestmentRole::CapitalIn, 1_000_000);
        Ledger::recordInvestmentMoney($investment, $bank, Carbon::parse('2026-01-01'), InvestmentRole::CapitalReturned, 1_250_000);

        Volt::actingAs(User::factory()->create())
            ->test('investments.show', ['investment' => $investment])
            ->set('sold_on', '2026-01-01')
            ->call('saveDetails')
            ->assertHasNoErrors();

        $this->assertSame(0, Investments::value($investment));
        $this->assertSame(250_000, Investments::returns($investment->fresh())['profit']);
    }

    public function test_an_investment_with_transactions_is_not_deleted(): void
    {
        $investment = Investment::factory()->create();
        Ledger::recordInvestmentMoney($investment, Account::factory()->create(), Carbon::parse('2025-01-01'), InvestmentRole::CapitalIn, 100);

        Volt::actingAs(User::factory()->create())
            ->test('investments.show', ['investment' => $investment])
            ->call('deleteInvestment')
            ->assertHasErrors(['delete']);

        $this->assertModelExists($investment);
    }

    public function test_a_loan_is_added_paid_and_closes(): void
    {
        $bank = Account::factory()->create();
        $envelope = Envelope::factory()->create();
        $user = User::factory()->create();

        Volt::actingAs($user)
            ->test('loans.index')
            ->set('name', 'Moshe')
            ->set('direction', 'given')
            ->set('envelope_id', $envelope->id)
            ->set('start', 'account')
            ->set('account_id', $bank->id)
            ->set('amount', '1,500')
            ->call('add')
            ->assertHasNoErrors();

        $loan = Loan::sole();
        $this->assertSame(150_000, Loans::balance($loan));
        $this->assertSame(-150_000, Balances::envelope($envelope->id, Currency::CAD));

        Volt::actingAs($user)
            ->test('loans.show', ['loan' => $loan])
            ->set('kind', 'payment')
            ->set('account_id', $bank->id)
            ->set('amount', '1,500')
            ->call('record')
            ->assertHasNoErrors()
            ->assertSee('Closed');

        $this->assertTrue(Loans::isClosed($loan));
        $this->actingAs($user)->get('/loans')->assertSee('Closed');
    }

    public function test_a_mortgage_link_opens_the_loan_form_filled_in(): void
    {
        $investment = Investment::factory()->create(['name' => 'Pine Street']);

        Livewire::withQueryParams(['investment' => $investment->id])->actingAs(User::factory()->create())
            ->test('loans.index')
            ->assertSet('direction', 'taken')
            ->assertSet('start', 'opening')
            ->assertSet('envelope_id', $investment->envelope_id)
            ->set('amount', '186,400')
            ->call('add')
            ->assertHasNoErrors();

        $this->assertSame(-18_640_000, Loans::balance(Loan::sole()));
        $this->assertTrue(Loan::sole()->investment->is($investment));
    }

    public function test_saving_a_linked_transaction_unchanged_keeps_its_cash_and_value(): void
    {
        $bank = Account::factory()->create();
        $investment = Investment::factory()->create();
        $entry = Ledger::recordInvestmentMoney($investment, $bank, Carbon::parse('2026-01-01'), InvestmentRole::CapitalIn, 100_000);

        Volt::actingAs(User::factory()->create())
            ->test('transactions.edit', ['entry' => $entry])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(-100_000, Balances::envelope($investment->envelope_id, Currency::CAD));
        $this->assertSame(100_000, Investments::value($investment));
        $this->assertSame(0, $entry->fresh()->toPlace());
    }

    public function test_two_accounts_that_shared_a_name_before_can_still_be_saved(): void
    {
        $a = Account::factory()->create(['name' => 'TD Chequing']);
        Account::factory()->usd()->create(['name' => 'TD Chequing', 'entity_id' => $a->entity_id]);

        Volt::actingAs(User::factory()->create())
            ->test('accounts.show', ['account' => $a])
            ->set('standing', 'provisional')
            ->call('save')
            ->assertHasNoErrors('name');
    }
}
