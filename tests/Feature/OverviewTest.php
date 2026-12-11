<?php

namespace Tests\Feature;

use App\Enums\CategoryKind;
use App\Enums\Currency;
use App\Models\Account;
use App\Models\Category;
use App\Models\Commitment;
use App\Models\Envelope;
use App\Models\Investment;
use App\Models\Todo;
use App\Models\User;
use App\Support\Ledger;
use App\Support\Navigation;
use App\Support\Overview;
use App\Support\Reconciliation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The main screen (.specs/design.md, the Overview): the balance cards per
 * currency, a Needs you row only while something is owed, and every
 * envelope's balances.
 */
class OverviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-11 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_balanced_books_and_nothing_owed_say_so(): void
    {
        $bank = Account::factory()->create(['currency' => Currency::CAD]);
        $month = Envelope::factory()->create(['name' => 'Month Money']);
        Ledger::setOpening($bank, Currency::CAD, 100_000, Carbon::parse('2026-12-01'));
        Ledger::setOpening($month, Currency::CAD, 100_000, Carbon::parse('2026-12-01'));

        $this->assertSame([], Overview::needsYou());

        $this->actingAs(User::factory()->create())->get('/dashboard')
            ->assertOk()
            ->assertSee('Canadian dollars')
            ->assertSee('US dollars')
            ->assertSee('Balanced')
            ->assertSee('Nothing needs you.')
            ->assertSee('Month Money')
            ->assertSee('In envelopes');
    }

    public function test_each_thing_owed_gets_a_row_with_its_amount_and_key(): void
    {
        $bank = Account::factory()->create(['name' => 'Chase Checking', 'currency' => Currency::USD]);
        $cad = Account::factory()->create(['name' => 'TD Chequing', 'currency' => Currency::CAD]);
        $month = Envelope::factory()->create(['name' => 'Month Money']);
        $presents = Envelope::factory()->create(['name' => 'Presents']);
        $maaser = Envelope::factory()->create(['name' => "Ma'aser", 'is_maaser' => true]);
        Ledger::setOpening($bank, Currency::USD, 500_000, Carbon::parse('2026-12-01'));
        Ledger::setOpening($month, Currency::USD, 500_000, Carbon::parse('2026-12-01'));
        Ledger::setOpening($cad, Currency::CAD, 0, Carbon::parse('2026-12-01'));

        // Two purchases waiting for an envelope: USD short by 156.18.
        Ledger::recordTransaction($bank, Carbon::parse('2026-12-08'), 'Amazon', -4_618);
        Ledger::recordTransaction($bank, Carbon::parse('2026-12-09'), 'Target', -11_000);

        // An income with nothing set aside: 10% of 1,000.00 to take.
        $salary = Category::factory()->create(['name' => 'Salary', 'kind' => CategoryKind::Income]);
        Ledger::recordTransaction($cad, Carbon::parse('2026-11-20'), 'Retalon', 100_000, [
            ['envelope_id' => $month->id, 'amount' => 100_000, 'category_id' => $salary->id],
        ]);

        // Overspent: Presents spends what it doesn't have.
        Ledger::recordTransaction($cad, Carbon::parse('2026-12-05'), 'Gift shop', -12_035, [
            ['envelope_id' => $presents->id, 'amount' => -12_035],
        ]);

        // A promised payment due in two weeks, and one far off.
        $condo = Investment::factory()->create(['name' => 'Harbour Condo', 'envelope_id' => $month->id, 'currency' => Currency::CAD]);
        Commitment::create(['investment_id' => $condo->id, 'amount' => 2_500_000, 'due_on' => '2026-12-24', 'description' => 'Second deposit']);
        Commitment::create(['investment_id' => $condo->id, 'amount' => 9_900_000, 'due_on' => '2027-06-01', 'description' => 'Final payment']);

        // To-dos: one due this week, one overdue, one later, one done.
        Todo::create(['title' => 'Pine Street valuation', 'due_on' => '2026-12-12']);
        Todo::create(['title' => 'Confirm Chase Savings', 'due_on' => '2026-12-09']);
        Todo::create(['title' => 'Renew insurance', 'due_on' => '2027-02-01']);
        Todo::create(['title' => 'Old one', 'due_on' => '2026-12-10', 'done_on' => '2026-12-10']);

        // The bank says TD Chequing holds 50.00 more than the books.
        Reconciliation::enter($cad, Carbon::parse('2026-12-10'), 100_000 - 12_035 + 5_000);

        $rows = collect(Overview::needsYou())->keyBy('id');

        $this->assertSame('Place 2 new transactions', $rows['review']['title']);
        $this->assertSame([[-15_618, 'USD', 'flag']], $rows['review']['amounts']);
        $this->assertSame('r', $rows['review']['key']);

        $this->assertSame([[5_000, 'CAD', 'flag']], $rows['account-'.$cad->id]['amounts']);

        $this->assertSame('From 1 November income', $rows['maaser']['reason']);
        $this->assertSame([[10_000, 'CAD', null]], $rows['maaser']['amounts']);

        $overspent = $rows['overspent-'.$presents->id.'-CAD'];
        $this->assertSame('Presents is overspent', $overspent['title']);
        $this->assertSame([[-12_035, 'CAD', 'alert']], $overspent['amounts']);
        $this->assertStringContainsString('to='.$presents->id, $overspent['url']);
        $this->assertStringContainsString('amount=120.35', $overspent['url']);

        $this->assertCount(1, $rows->filter(fn ($r) => str_starts_with($r['id'], 'commitment-')));

        $this->assertSame('2 to-dos due this week, 1 overdue', $rows['todos']['title']);
        $this->assertSame('Confirm Chase Savings; Pine Street valuation', $rows['todos']['reason']);
        $this->assertSame('Dec 9', $rows['todos']['when']);

        $this->actingAs(User::factory()->create());
        $this->assertSame(2, Navigation::counts()['todos']);

        $this->get('/dashboard')
            ->assertOk()
            ->assertSee('156.18 to place')
            ->assertSeeInOrder(['Needs you', 'Place 2 new transactions', 'Take ma’aser', 'Presents is overspent', 'Harbour Condo: Second deposit is due', '2 to-dos due this week'])
            ->assertSee('data-row-shortcut="t"', false)
            ->assertSee('data-row-shortcut="d"', false)
            ->assertSee('data-row-shortcut="m"', false)
            ->assertDontSee('Nothing needs you.');
    }
}
