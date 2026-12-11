<?php

namespace Tests\Feature;

use App\Enums\Currency;
use App\Enums\InvestmentRole;
use App\Models\Account;
use App\Models\Category;
use App\Models\Commitment;
use App\Models\Envelope;
use App\Models\Investment;
use App\Models\Loan;
use App\Support\Balances;
use App\Support\Investments;
use App\Support\Ledger;
use App\Support\Maaser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * .specs/finances.md, Done when: roles and valuations give profit, total %,
 * XIRR, cash flow and appreciation; commitments reduce available.
 */
class InvestmentReturnTest extends TestCase
{
    use RefreshDatabase;

    private Account $bank;

    private Envelope $envelope;

    private Investment $property;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bank = Account::factory()->create();
        $this->envelope = Envelope::factory()->create(['name' => 'Nonna Money']);
        Ledger::setOpening($this->bank, Currency::CAD, 20_000_000, Carbon::parse('2024-01-01'));
        Ledger::setOpening($this->envelope, Currency::CAD, 20_000_000, Carbon::parse('2024-01-01'));
        $this->property = Investment::factory()->create(['name' => 'Pine Street', 'envelope_id' => $this->envelope->id]);
    }

    private function assets(): int
    {
        return Balances::envelopeHoldings()[$this->envelope->id]['assets']['CAD'] ?? 0;
    }

    public function test_capital_in_moves_cash_into_assets_and_keeps_the_balance_check(): void
    {
        Ledger::recordInvestmentMoney($this->property, $this->bank, Carbon::parse('2025-01-01'), InvestmentRole::CapitalIn, 10_000_000, 'Down payment');

        $this->assertSame(10_000_000, Balances::envelope($this->envelope->id, Currency::CAD));
        $this->assertSame(10_000_000, $this->assets());
        $this->assertSame(10_000_000, Investments::value($this->property));
        $this->assertTrue(Balances::check()['CAD']['balanced']);
    }

    public function test_roles_and_valuations_give_profit_percent_xirr_cash_flow_and_appreciation(): void
    {
        $income = Category::factory()->create(['name' => 'Rent', 'kind' => 'income']);
        $expense = Category::factory()->create(['name' => 'Repairs', 'kind' => 'expense']);

        Ledger::recordInvestmentMoney($this->property, $this->bank, Carbon::parse('2025-01-01'), InvestmentRole::CapitalIn, 10_000_000);
        Ledger::recordInvestmentMoney($this->property, $this->bank, Carbon::parse('2025-06-01'), InvestmentRole::Income, 600_000, 'Rent', $income->id);
        Ledger::recordInvestmentMoney($this->property, $this->bank, Carbon::parse('2025-07-01'), InvestmentRole::Expense, 100_000, 'Roof', $expense->id);
        Ledger::value($this->property, Carbon::parse('2026-01-01'), 11_000_000);

        $r = Investments::returns($this->property, Carbon::parse('2026-01-01'));

        $this->assertSame(11_000_000, $r['value']);
        $this->assertSame(10_000_000, $r['putIn']);
        $this->assertSame(500_000, $r['cashFlow']);
        $this->assertSame(1_000_000, $r['appreciation']);
        $this->assertSame(1_500_000, $r['profit']);
        $this->assertEqualsWithDelta(15.0, $r['totalPct'], 0.0001);
        $this->assertEqualsWithDelta(5.0, $r['cashFlowPct'], 0.0001);
        $this->assertEqualsWithDelta(10.0, $r['appreciationPct'], 0.0001);

        // A year exactly: 10% appreciation is 10% a year, and the parts add up.
        $this->assertNotNull($r['xirr']);
        $this->assertEqualsWithDelta(0.10, $r['appreciationXirr'] + 0.0, 0.01);
        $this->assertEqualsWithDelta($r['xirr'], $r['cashFlowXirr'] + $r['appreciationXirr'], 1e-9);
        $this->assertGreaterThan(0.15, $r['xirr']);
        $this->assertCount(4, $r['lines']);

        // The valuation is the change since the value before it.
        $this->assertSame(11_000_000, $this->assets());
    }

    public function test_xirr_of_a_simple_year(): void
    {
        $this->assertEqualsWithDelta(0.10, Investments::xirr([
            [Carbon::parse('2025-01-01'), -100_000],
            [Carbon::parse('2026-01-01'), 110_000],
        ]), 1e-6);

        $this->assertNull(Investments::xirr([[Carbon::parse('2025-01-01'), -100_000]]));
    }

    public function test_a_valuation_is_worked_out_again_when_earlier_capital_arrives(): void
    {
        Ledger::recordInvestmentMoney($this->property, $this->bank, Carbon::parse('2025-01-01'), InvestmentRole::CapitalIn, 1_000_000);
        $valuation = Ledger::value($this->property, Carbon::parse('2025-12-01'), 1_200_000);
        $this->assertSame(200_000, $valuation->postings()->sole()->amount);

        // A second payment before the valuation was part of the value then.
        $later = Ledger::recordInvestmentMoney($this->property, $this->bank, Carbon::parse('2025-06-01'), InvestmentRole::CapitalIn, 100_000);
        $this->assertSame(100_000, $valuation->postings()->sole()->amount);
        $this->assertSame(1_200_000, Investments::value($this->property));

        // Deleting it puts the valuation's change back.
        Ledger::deleteTransaction($later);
        $this->assertSame(200_000, $valuation->postings()->sole()->amount);
        $this->assertSame(1_200_000, Investments::value($this->property));
    }

    public function test_an_opening_value_counts_toward_no_return(): void
    {
        Ledger::setHoldingOpening($this->property, 5_000_000, Carbon::parse('2025-01-01'));
        $r = Investments::returns($this->property, Carbon::parse('2026-01-01'));

        $this->assertSame(5_000_000, $r['value']);
        $this->assertSame(0, $r['profit']);
        $this->assertSame(5_000_000, $this->assets());
        $this->assertSame(0, Maaser::incomes()->count());
    }

    public function test_a_sale_ends_the_return_at_the_sale(): void
    {
        Ledger::recordInvestmentMoney($this->property, $this->bank, Carbon::parse('2025-01-01'), InvestmentRole::CapitalIn, 1_000_000);
        Ledger::recordInvestmentMoney($this->property, $this->bank, Carbon::parse('2026-01-01'), InvestmentRole::CapitalReturned, 1_300_000);
        Ledger::value($this->property, Carbon::parse('2026-01-01'), 0);
        $this->property->update(['sold_on' => '2026-01-01']);

        $r = Investments::returns($this->property->fresh(), Carbon::parse('2026-06-01'));

        $this->assertTrue($r['sold']);
        $this->assertSame(0, $r['value']);
        $this->assertSame(300_000, $r['appreciation']);
        $this->assertSame(300_000, $r['profit']);
        $this->assertEqualsWithDelta(0.30, $r['xirr'], 0.001);
        $this->assertSame(0, $this->assets());
    }

    public function test_a_valuation_in_an_income_category_counts_toward_maaser(): void
    {
        $gain = Category::factory()->create(['name' => 'Appreciation', 'kind' => 'income']);
        $maaser = Envelope::factory()->create(['is_maaser' => true]);
        Ledger::recordInvestmentMoney($this->property, $this->bank, Carbon::parse('2025-01-01'), InvestmentRole::CapitalIn, 1_000_000);
        $valuation = Ledger::value($this->property, Carbon::parse('2025-12-01'), 1_100_000, $gain->id);

        $this->assertSame(10_000, Maaser::figure($valuation)['due']);
        Ledger::setAsideMaaser($valuation, $this->envelope, $maaser, 10_000, Carbon::parse('2025-12-01'));

        $m = Investments::maaser($this->property);
        $this->assertSame(100_000, $m['income']);
        $this->assertSame(10_000, $m['due']);
        $this->assertSame(10_000, $m['taken']);
        $this->assertSame(0, $m['left']);

        // Changing the value changes what is due; what was taken stays tied.
        Ledger::value($this->property, Carbon::parse('2025-12-01'), 1_200_000, $gain->id, null, $valuation);
        $this->assertSame(20_000, Investments::maaser($this->property)['due']);
        $this->assertSame(10_000, Investments::maaser($this->property)['taken']);
    }

    public function test_commitments_reduce_available(): void
    {
        $commitment = Commitment::create(['investment_id' => $this->property->id, 'amount' => 2_500_000, 'due_on' => '2027-03-01', 'description' => 'Second deposit']);

        $this->assertSame(2_500_000, Investments::promised()[$this->envelope->id]['CAD']);

        // Paying it ties the payment to it, and it is no longer promised.
        Ledger::recordInvestmentMoney($this->property, $this->bank, Carbon::parse('2027-03-01'), InvestmentRole::CapitalIn, 2_500_000, null, null, null, $commitment);
        $this->assertSame([], Investments::promised());
        $this->assertNotNull($commitment->fresh()->entry_id);
    }

    public function test_a_linked_mortgage_shows_equity(): void
    {
        Ledger::setHoldingOpening($this->property, 41_200_000, Carbon::parse('2025-01-01'));
        $mortgage = Loan::factory()->taken()->create(['envelope_id' => $this->envelope->id, 'investment_id' => $this->property->id]);
        Ledger::setHoldingOpening($mortgage, 18_640_000, Carbon::parse('2025-01-01'));

        $this->assertSame(['owed' => 18_640_000, 'equity' => 22_560_000], Investments::equity($this->property, Investments::value($this->property)));
    }

    public function test_the_role_has_to_match_the_direction_and_currency(): void
    {
        $entry = Ledger::recordTransaction($this->bank, Carbon::parse('2025-01-01'), 'Deposit', -50_000);

        $this->expectException(InvalidArgumentException::class);
        Ledger::linkInvestment($entry, $this->property, InvestmentRole::Income);
    }

    public function test_a_linked_transaction_is_not_combined_or_matched(): void
    {
        $a = Ledger::recordInvestmentMoney($this->property, $this->bank, Carbon::parse('2025-01-01'), InvestmentRole::CapitalIn, 100);
        $b = Ledger::recordTransaction($this->bank, Carbon::parse('2025-01-02'), 'Other', -100);

        $this->expectException(InvalidArgumentException::class);
        Ledger::combine([$a, $b]);
    }

    public function test_unlinking_takes_the_value_back_and_leaves_the_cash(): void
    {
        $entry = Ledger::recordInvestmentMoney($this->property, $this->bank, Carbon::parse('2025-01-01'), InvestmentRole::CapitalIn, 1_000_000);
        Ledger::unlink($entry);

        $this->assertSame(0, Investments::value($this->property));
        $this->assertSame(19_000_000, Balances::envelope($this->envelope->id, Currency::CAD));
        $this->assertTrue(Balances::check()['CAD']['balanced']);
    }

    public function test_the_bank_changing_an_amount_moves_the_value_with_it(): void
    {
        $entry = Ledger::recordInvestmentMoney($this->property, $this->bank, Carbon::parse('2025-01-01'), InvestmentRole::CapitalIn, 1_000_000);
        Ledger::followBank($entry, Carbon::parse('2025-01-01'), -1_100_000);

        $this->assertSame(1_100_000, Investments::value($this->property));
    }

    public function test_proceeds_after_the_day_of_sale_still_count(): void
    {
        Ledger::recordInvestmentMoney($this->property, $this->bank, Carbon::parse('2025-01-01'), InvestmentRole::CapitalIn, 1_000_000);
        Ledger::markSold($this->property, Carbon::parse('2026-11-01'));
        Ledger::recordInvestmentMoney($this->property, $this->bank, Carbon::parse('2026-11-05'), InvestmentRole::CapitalReturned, 1_200_000);

        $this->assertSame(0, Investments::value($this->property));
        $r = Investments::returns($this->property->fresh(), Carbon::parse('2026-12-01'));
        $this->assertSame(200_000, $r['profit']);
        $this->assertSame('2026-11-05', $r['asOf']->toDateString());

        // Not sold after all: the sale's valuation goes.
        Ledger::markSold($this->property, null);
        $this->assertSame(-200_000, Investments::value($this->property));
    }

    public function test_relinking_frees_the_commitment_it_paid(): void
    {
        $commitment = Commitment::create(['investment_id' => $this->property->id, 'amount' => 100_000]);
        $entry = Ledger::recordInvestmentMoney($this->property, $this->bank, Carbon::parse('2025-01-01'), InvestmentRole::CapitalIn, 100_000, null, null, null, $commitment);
        $other = Investment::factory()->create(['envelope_id' => $this->envelope->id]);

        Ledger::linkInvestment($entry, $other, InvestmentRole::CapitalIn);

        $this->assertTrue($commitment->fresh()->isPromised());
    }

    public function test_capital_does_not_keep_an_income_category_and_its_direction_stays(): void
    {
        $other = Category::factory()->income()->create();
        $deposit = Ledger::recordTransaction($this->bank, Carbon::parse('2025-01-01'), 'Deposit', 100_000, [
            ['envelope_id' => $this->envelope->id, 'amount' => 100_000, 'category_id' => $other->id],
        ]);

        Ledger::linkInvestment($deposit, $this->property, InvestmentRole::CapitalReturned);
        $this->assertSame(0, Maaser::incomes()->count());

        $this->expectException(InvalidArgumentException::class);
        Ledger::updateTransaction($deposit, $this->bank, Carbon::parse('2025-01-01'), 'Deposit', -100_000);
    }
}
