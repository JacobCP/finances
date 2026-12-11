<?php

namespace Tests\Feature;

use App\Enums\Currency;
use App\Models\Account;
use App\Models\Category;
use App\Models\Entry;
use App\Models\Envelope;
use App\Models\User;
use App\Support\Balances;
use App\Support\Ledger;
use App\Support\Maaser;
use App\Support\Navigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * .specs/finances.md, Ma'aser: income sets aside rate × (amount less any
 * deduction) into the chosen envelope; a lowered amount shows as still to
 * take; covering moves the chosen part.
 */
class MaaserTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $chequing;

    private Envelope $month;

    private Envelope $maaser;

    private Envelope $savings;

    private Category $salary;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->chequing = Account::factory()->create(['name' => 'TD Chequing']);
        $this->month = Envelope::factory()->create(['name' => 'Month Money']);
        $this->maaser = Envelope::factory()->create(['name' => "Ma'aser", 'is_maaser' => true]);
        $this->savings = Envelope::factory()->create(['name' => 'Long Term Savings']);
        $this->salary = Category::factory()->income()->create(['name' => 'Salary']);
    }

    private function income(int $amount, ?Category $category = null, ?Envelope $envelope = null): Entry
    {
        return Ledger::recordTransaction($this->chequing, Carbon::parse('2026-12-04'), 'Retalon', $amount, [
            ['envelope_id' => ($envelope ?? $this->month)->id, 'amount' => $amount, 'category_id' => ($category ?? $this->salary)->id],
        ]);
    }

    public function test_recording_income_sets_aside_the_full_rate_into_the_chosen_envelope(): void
    {
        Volt::actingAs($this->user)->test('transactions.edit')
            ->set('account_id', $this->chequing->id)
            ->set('date', '2026-12-04')
            ->set('payee', 'Retalon')
            ->set('direction', 'in')
            ->set('amount', '3,200.00')
            ->set('splits.0.envelope_id', $this->month->id)
            ->set('splits.0.category_id', $this->salary->id)
            ->set('maaser_into', $this->maaser->id)
            ->call('save')
            ->assertHasNoErrors();

        $income = Entry::query()->where('payee', 'Retalon')->firstOrFail();
        $this->assertSame(32000, Maaser::figure($income)['due']);
        $this->assertSame(32000, Maaser::taken($income));
        $this->assertSame(32000, Balances::envelope($this->maaser->id, Currency::CAD));
        $this->assertSame(320000 - 32000, Balances::envelope($this->month->id, Currency::CAD));
        $this->assertTrue(Balances::check()['CAD']['balanced']);
        $this->assertSame(0, Maaser::owingCount());
    }

    public function test_a_deduction_comes_off_before_the_rate_and_the_result_is_rounded_to_the_cent(): void
    {
        $income = $this->income(100005);
        $income->update(['maaser_deduction' => 200000 - 199995, 'maaser_deduction_reason' => 'Includes HST']);

        // 10% of (1,000.05 − 0.05) = 100.00
        $this->assertSame(10000, Maaser::figure($income->fresh())['due']);

        $income->update(['maaser_deduction' => 0]);
        // 10% of 1,000.05 = 100.005, rounded half up to 100.01
        $this->assertSame(10001, Maaser::figure($income->fresh())['due']);
    }

    public function test_the_rate_comes_from_the_entry_then_the_category_then_its_parent_then_ten_percent(): void
    {
        $nonna = Category::factory()->income()->create(['name' => 'Nonna', 'maaser_rate' => 2000]);
        $profit = Category::factory()->income()->create(['name' => 'Debenture', 'parent_id' => $nonna->id]);

        $this->assertSame(1000, Maaser::rateOf($this->salary));
        $this->assertSame(2000, Maaser::rateOf($nonna));
        $this->assertSame(2000, Maaser::rateOf($profit->load('parent')));

        $income = $this->income(50000, $profit);
        $this->assertSame(10000, Maaser::figure($income)['due']);

        $income->update(['maaser_rate' => 1500]);
        $this->assertSame(7500, Maaser::figure($income->fresh())['due']);

        $income->update(['maaser_amount' => 4242]);
        $figure = Maaser::figure($income->fresh());
        $this->assertSame(4242, $figure['due']);
        $this->assertTrue($figure['custom']);
        $this->assertSame(7500, $figure['figured']);

        $this->salary->update(['maaser_rate' => 0]);
        $this->assertSame(0, Maaser::figure($this->income(10000))['due']);
    }

    public function test_parts_at_different_rates_each_take_their_own(): void
    {
        $gains = Category::factory()->income()->create(['maaser_rate' => 2000]);
        $income = Ledger::recordTransaction($this->chequing, now(), 'Mixed', 30000, [
            ['envelope_id' => $this->month->id, 'amount' => 10000, 'category_id' => $this->salary->id],
            ['envelope_id' => $this->savings->id, 'amount' => 20000, 'category_id' => $gains->id],
        ]);

        $figure = Maaser::figure($income);
        $this->assertNull($figure['rate']);
        $this->assertSame(1000 + 4000, $figure['due']);
        $this->assertSame($this->savings->id, Maaser::sourceOf($income));
    }

    public function test_a_lowered_amount_shows_as_still_to_take(): void
    {
        Volt::actingAs($this->user)->test('transactions.edit')
            ->set('account_id', $this->chequing->id)
            ->set('payee', 'Retalon')
            ->set('direction', 'in')
            ->set('amount', '1000')
            ->set('splits.0.envelope_id', $this->month->id)
            ->set('splits.0.category_id', $this->salary->id)
            ->set('maaser_into', $this->maaser->id)
            ->set('maaser_set_aside', '60')
            ->call('save')
            ->assertHasNoErrors();

        $row = Maaser::incomes()->first();
        $this->assertSame(10000, $row['due']);
        $this->assertSame(6000, $row['taken']);
        $this->assertSame(4000, $row['left']);
        $this->assertSame(4000, Maaser::totals()['CAD']['left']);
        $this->assertSame(1, Navigation::counts()['maaser'] ?? null);

        // Saving the transaction again sets nothing more aside by itself.
        Volt::actingAs($this->user)->test('transactions.edit', ['entry' => $row['entry']])
            ->set('notes', 'Checked')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(6000, Maaser::taken($row['entry']));

        // The Ma'aser page sets the rest aside.
        Volt::actingAs($this->user)->test('maaser.index')
            ->assertSee('Retalon')
            ->set('into', $this->maaser->id)
            ->call('setAside', $row['entry']->id)
            ->assertHasNoErrors();
        $this->assertSame(10000, Maaser::taken($row['entry']));
        $this->assertSame(0, Maaser::owingCount());
    }

    public function test_covering_moves_the_chosen_part_from_another_envelope(): void
    {
        $charity = Account::factory()->create(['name' => 'Charity Account']);
        Ledger::recordTransaction($charity, now(), 'Pay', 100000, [['envelope_id' => $this->maaser->id, 'amount' => 100000]]);

        $component = Volt::actingAs($this->user)->test('transactions.edit')
            ->set('account_id', $charity->id)
            ->set('payee', 'Yeshiva')
            ->set('direction', 'out')
            ->set('amount', '400')
            ->set('splits.0.envelope_id', $this->maaser->id)
            ->set('cover', '25%')
            ->set('cover_from', $this->savings->id)
            ->call('save')
            ->assertHasNoErrors();

        $payment = Entry::query()->where('payee', 'Yeshiva')->firstOrFail();
        $cover = $payment->covers()->firstOrFail();
        $this->assertSame(['from' => $this->savings->id, 'to' => $this->maaser->id, 'amount' => 10000], [
            'from' => Ledger::readMove($cover)['from']->id,
            'to' => Ledger::readMove($cover)['to']->id,
            'amount' => Ledger::readMove($cover)['amount'],
        ]);
        $this->assertSame(100000 - 40000 + 10000, Balances::envelope($this->maaser->id, Currency::CAD));
        $this->assertSame(-10000, Balances::envelope($this->savings->id, Currency::CAD));
        $this->assertTrue(Balances::check()['CAD']['balanced']);

        $this->assertSame(4000, Maaser::coverAmount('40', 40000));
        $this->assertNull(Maaser::coverAmount('500', 40000));
        $this->assertNull(Maaser::coverAmount('soon', 40000));

        // Deleting the payment takes its cover with it.
        Ledger::deleteTransaction($payment);
        $this->assertSame(100000, Balances::envelope($this->maaser->id, Currency::CAD));
        $this->assertSame(0, Balances::envelope($this->savings->id, Currency::CAD));
    }

    public function test_only_income_counts(): void
    {
        Ledger::setOpening($this->month, Currency::CAD, 500000, Carbon::parse('2026-12-01'));
        Ledger::recordMove($this->month, $this->savings, Currency::CAD, 1000, now());
        Ledger::correct($this->chequing, now(), 2500, 'Found it', $this->month->id);
        Ledger::recordTransaction($this->chequing, now(), 'Refund', 1500, [['envelope_id' => $this->month->id, 'amount' => 1500]]);

        $this->assertCount(0, Maaser::incomes());
    }

    public function test_deleting_an_income_takes_its_set_aside_with_it(): void
    {
        $income = $this->income(100000);
        Ledger::setAsideMaaser($income, $this->month, $this->maaser, 10000, $income->date);
        $this->assertSame(10000, Balances::envelope($this->maaser->id, Currency::CAD));

        Ledger::deleteTransaction($income);

        $this->assertSame(0, Balances::envelope($this->maaser->id, Currency::CAD));
        $this->assertSame(0, Entry::query()->count());
    }

    public function test_set_aside_goes_only_into_a_maaser_envelope(): void
    {
        $income = $this->income(100000);

        $this->expectException(InvalidArgumentException::class);
        Ledger::setAsideMaaser($income, $this->month, $this->savings, 10000, $income->date);
    }

    public function test_a_combined_line_keeps_what_its_originals_had_set_aside(): void
    {
        $a = $this->income(100000);
        $b = $this->income(50000);
        Ledger::setAsideMaaser($a, $this->month, $this->maaser, 10000, $a->date);

        $line = Ledger::combine([$a, $b]);

        $this->assertSame(15000, Maaser::figure($line)['due']);
        $this->assertSame(10000, Maaser::taken($line));
        $this->assertCount(1, Maaser::incomes());
    }

    public function test_an_income_with_ma_aser_set_aside_is_not_matched_as_a_transfer(): void
    {
        $other = Account::factory()->create(['name' => 'TD Savings']);
        $income = $this->income(100000);
        $out = Ledger::recordTransaction($other, Carbon::parse('2026-12-04'), 'To chequing', -100000);
        Ledger::setAsideMaaser($income, $this->month, $this->maaser, 10000, $income->date);

        $this->expectException(InvalidArgumentException::class);
        Ledger::matchTransfer($income, $out);
    }

    public function test_an_income_page_changes_the_terms_and_sets_aside_any_amount(): void
    {
        $income = $this->income(100000);

        Volt::actingAs($this->user)->test('maaser.show', ['entry' => $income])
            ->set('deduction', '200')
            ->call('saveTerms')
            ->assertHasErrors(['deduction_reason'])
            ->set('deduction_reason', 'For wifi, not income')
            ->call('saveTerms')
            ->assertHasNoErrors()
            ->set('amount', '50')
            ->call('setAside')
            ->assertHasNoErrors();

        $this->assertSame(8000, Maaser::figure($income->fresh())['due']);
        $this->assertSame(5000, Maaser::taken($income));
        $this->assertSame('For wifi, not income', $income->fresh()->maaser_deduction_reason);
    }

    public function test_rates_and_maaser_envelopes_are_set_on_the_page(): void
    {
        Volt::actingAs($this->user)->test('maaser.index')
            ->set("rates.{$this->salary->id}", '200')
            ->call('saveRates')
            ->assertHasErrors(["rates.{$this->salary->id}"])
            ->set("rates.{$this->salary->id}", '20')
            ->call('saveRates')
            ->assertHasNoErrors()
            ->call('toggleEnvelope', $this->savings->id);

        $this->assertSame(2000, $this->salary->fresh()->maaser_rate);
        $this->assertTrue($this->savings->fresh()->is_maaser);
    }

    public function test_the_pages_need_sign_in_and_show_for_an_income(): void
    {
        $income = $this->income(100000);

        $this->get('/maaser')->assertRedirect('/login');
        $this->actingAs($this->user)->get('/maaser')->assertOk()->assertSee('Still to take');
        $this->actingAs($this->user)->get('/maaser/'.$income->id)->assertOk()->assertSee('How it is figured');

        $move = Ledger::recordMove($this->month, $this->savings, Currency::CAD, 100, now());
        $this->actingAs($this->user)->get('/maaser/'.$move->id)->assertNotFound();
    }
}
