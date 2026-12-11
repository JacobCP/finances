<?php

namespace Tests\Feature;

use App\Enums\Currency;
use App\Models\Account;
use App\Models\Category;
use App\Models\Envelope;
use App\Models\Loan;
use App\Support\Balances;
use App\Support\Ledger;
use App\Support\Loans;
use App\Support\Maaser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * .specs/finances.md, Done when: a loan given or taken moves Cash and
 * Loans, payments reduce the balance, and it closes at zero.
 */
class LoanTest extends TestCase
{
    use RefreshDatabase;

    private Account $bank;

    private Envelope $envelope;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bank = Account::factory()->create();
        $this->envelope = Envelope::factory()->create(['name' => 'Long Term Savings']);
        Ledger::setOpening($this->bank, Currency::CAD, 5_000_000, Carbon::parse('2026-01-01'));
        Ledger::setOpening($this->envelope, Currency::CAD, 5_000_000, Carbon::parse('2026-01-01'));
    }

    private function loans(): int
    {
        return Balances::envelopeHoldings()[$this->envelope->id]['loans']['CAD'] ?? 0;
    }

    public function test_a_loan_given_moves_cash_into_loans_and_payments_bring_it_back_until_it_closes(): void
    {
        $loan = Loan::factory()->create(['name' => 'Moshe', 'envelope_id' => $this->envelope->id]);

        Ledger::recordLoanMoney($loan, $this->bank, Carbon::parse('2026-02-01'), -1_500_000);
        $this->assertSame(3_500_000, Balances::envelope($this->envelope->id, Currency::CAD));
        $this->assertSame(1_500_000, $this->loans());
        $this->assertSame(1_500_000, Loans::balance($loan));
        $this->assertFalse(Loans::isClosed($loan));
        $this->assertTrue(Balances::check()['CAD']['balanced']);

        Ledger::recordLoanMoney($loan, $this->bank, Carbon::parse('2026-03-01'), 1_000_000);
        $this->assertSame(500_000, Loans::balance($loan));

        Ledger::recordLoanMoney($loan, $this->bank, Carbon::parse('2026-04-01'), 500_000);
        $this->assertSame(0, Loans::balance($loan));
        $this->assertTrue(Loans::isClosed($loan));
        $this->assertSame(5_000_000, Balances::envelope($this->envelope->id, Currency::CAD));
        $this->assertSame(0, $this->loans());
    }

    public function test_a_loan_taken_is_the_reverse(): void
    {
        $loan = Loan::factory()->taken()->create(['name' => 'Bank of Montreal', 'envelope_id' => $this->envelope->id]);

        Ledger::recordLoanMoney($loan, $this->bank, Carbon::parse('2026-02-01'), 2_000_000);
        $this->assertSame(7_000_000, Balances::envelope($this->envelope->id, Currency::CAD));
        $this->assertSame(-2_000_000, Loans::balance($loan));

        Ledger::recordLoanMoney($loan, $this->bank, Carbon::parse('2026-03-01'), -2_000_000);
        $this->assertTrue(Loans::isClosed($loan));
        $this->assertTrue(Balances::check()['CAD']['balanced']);
    }

    public function test_interest_on_a_payment_stays_in_cash_and_out_of_the_balance(): void
    {
        $interest = Category::factory()->income()->create(['name' => 'Interest']);
        $loan = Loan::factory()->create(['envelope_id' => $this->envelope->id]);
        Ledger::recordLoanMoney($loan, $this->bank, Carbon::parse('2026-02-01'), -1_000_000);

        $payment = Ledger::recordLoanMoney($loan, $this->bank, Carbon::parse('2026-03-01'), 110_000, 10_000, $interest->id);

        $this->assertSame(900_000, Loans::balance($loan));
        $this->assertSame(4_110_000, Balances::envelope($this->envelope->id, Currency::CAD));
        // The interest is income, so it has ma'aser like any other.
        $this->assertSame(10_000, Maaser::figure($payment)['income']);
    }

    public function test_an_outstanding_loan_starts_from_an_opening_balance(): void
    {
        $loan = Loan::factory()->taken()->create(['envelope_id' => $this->envelope->id]);
        Ledger::setHoldingOpening($loan, 18_640_000, Carbon::parse('2025-06-01'));

        $this->assertSame(-18_640_000, Loans::balance($loan));
        $this->assertSame(5_000_000, Balances::envelope($this->envelope->id, Currency::CAD));
        $this->assertTrue(Balances::check()['CAD']['balanced']);
    }

    public function test_an_existing_bank_transaction_can_be_linked_and_unlinked(): void
    {
        $other = Envelope::factory()->create();
        $entry = Ledger::recordTransaction($this->bank, Carbon::parse('2026-02-01'), 'E-transfer Moshe', -300_000, [
            ['envelope_id' => $other->id, 'amount' => -300_000],
        ]);
        $loan = Loan::factory()->create(['envelope_id' => $this->envelope->id]);

        Ledger::linkLoan($entry, $loan);
        $this->assertSame(300_000, Loans::balance($loan));
        // The money left the loan's envelope, not the one it was placed in.
        $this->assertSame(4_700_000, Balances::envelope($this->envelope->id, Currency::CAD));
        $this->assertSame(0, Balances::envelope($other->id, Currency::CAD));

        Ledger::unlink($entry);
        $this->assertSame(0, Loans::balance($loan));
        $this->assertFalse(Loans::isClosed($loan));
    }

    public function test_interest_only_comes_with_a_payment(): void
    {
        $loan = Loan::factory()->create(['envelope_id' => $this->envelope->id]);

        $this->expectException(InvalidArgumentException::class);
        Ledger::recordLoanMoney($loan, $this->bank, Carbon::parse('2026-02-01'), -100_000, 5_000);
    }

    public function test_a_loan_with_transactions_is_not_deleted(): void
    {
        $loan = Loan::factory()->create(['envelope_id' => $this->envelope->id]);
        Ledger::recordLoanMoney($loan, $this->bank, Carbon::parse('2026-02-01'), -100_000);

        $this->expectException(InvalidArgumentException::class);
        Ledger::deleteHolding($loan);
    }

    public function test_moving_a_loan_takes_its_balance_to_the_new_envelope(): void
    {
        $loan = Loan::factory()->create(['envelope_id' => $this->envelope->id]);
        Ledger::recordLoanMoney($loan, $this->bank, Carbon::parse('2026-02-01'), -100_000);
        $other = Envelope::factory()->create();

        Ledger::moveLoan($loan, $other);

        $this->assertSame(100_000, Balances::envelopeHoldings()[$other->id]['loans']['CAD']);
        $this->assertSame(0, $this->loans());
    }
}
