<?php

namespace Tests\Feature;

use App\Enums\Currency;
use App\Enums\InvestmentRole;
use App\Models\Account;
use App\Models\Entity;
use App\Models\Envelope;
use App\Models\ExchangeRate;
use App\Models\Investment;
use App\Models\InvestmentGroup;
use App\Models\User;
use App\Support\Ledger;
use App\Support\Rates;
use App\Support\Reports\CashFlow;
use App\Support\Reports\Series;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * .specs/finances.md: the investment cash-flow report by month, quarter or
 * year, by investment or group; charts over time for envelopes, accounts,
 * investments and net worth; CAD and USD combined only as a view, at the
 * day's real rate.
 */
class ReportsTest extends TestCase
{
    use RefreshDatabase;

    private Account $bank;

    private Envelope $envelope;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-11 12:00:00');
        $this->bank = Account::factory()->create(['currency' => Currency::CAD]);
        $this->envelope = Envelope::factory()->create(['name' => 'Nonna Money']);
        Ledger::setOpening($this->bank, Currency::CAD, 50_000_000, Carbon::parse('2026-01-01'));
        Ledger::setOpening($this->envelope, Currency::CAD, 50_000_000, Carbon::parse('2026-01-01'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_cash_flow_sums_each_role_by_month_quarter_and_year_for_an_investment_or_group(): void
    {
        $pine = Investment::factory()->create(['name' => 'Pine Street', 'envelope_id' => $this->envelope->id, 'currency' => Currency::CAD]);
        $stock = Investment::factory()->create(['name' => 'Stock', 'envelope_id' => $this->envelope->id, 'currency' => Currency::CAD]);
        $properties = InvestmentGroup::create(['name' => 'Properties']);
        $pine->groups()->attach($properties);

        Ledger::recordInvestmentMoney($pine, $this->bank, Carbon::parse('2026-01-15'), InvestmentRole::CapitalIn, 10_000_000);
        Ledger::recordInvestmentMoney($pine, $this->bank, Carbon::parse('2026-02-01'), InvestmentRole::Income, 250_000, 'Rent');
        Ledger::recordInvestmentMoney($pine, $this->bank, Carbon::parse('2026-02-20'), InvestmentRole::Expense, 40_000, 'Repairs');
        Ledger::recordInvestmentMoney($pine, $this->bank, Carbon::parse('2026-05-01'), InvestmentRole::CapitalReturned, 1_000_000);
        Ledger::value($pine, Carbon::parse('2026-06-01'), 9_500_000);
        Ledger::recordInvestmentMoney($stock, $this->bank, Carbon::parse('2026-02-10'), InvestmentRole::Income, 5_000, 'Dividend');

        $monthly = CashFlow::report('month')['CAD'];
        $this->assertSame(['May 2026', 'Feb 2026', 'Jan 2026'], array_column($monthly['rows'], 'period'));
        $this->assertSame(['period' => 'Feb 2026', 'capitalIn' => 0, 'returned' => 0, 'income' => 255_000, 'expenses' => 40_000, 'net' => 215_000], $monthly['rows'][1]);
        $this->assertSame(['capitalIn' => 10_000_000, 'returned' => 1_000_000, 'income' => 255_000, 'expenses' => 40_000, 'net' => -8_785_000], $monthly['total']);

        $quarterly = CashFlow::report('quarter')['CAD'];
        $this->assertSame(['Q2 2026', 'Q1 2026'], array_column($quarterly['rows'], 'period'));

        $this->assertSame(['2026'], array_column(CashFlow::report('year')['CAD']['rows'], 'period'));

        $this->assertSame(5_000, CashFlow::report('year', investmentId: $stock->id)['CAD']['total']['income']);
        $this->assertSame(250_000, CashFlow::report('year', groupId: $properties->id)['CAD']['total']['income']);
    }

    public function test_net_worth_is_accounts_plus_assets_and_loans_at_each_month_end(): void
    {
        $pine = Investment::factory()->create(['name' => 'Pine Street', 'envelope_id' => $this->envelope->id, 'currency' => Currency::CAD]);
        Ledger::setHoldingOpening($pine, 40_000_000, Carbon::parse('2026-06-10'));
        Ledger::recordTransaction($this->bank, Carbon::parse('2026-11-03'), 'Kroger', -100_000, [['envelope_id' => $this->envelope->id, 'amount' => -100_000]]);

        $series = Series::monthly('networth');

        $this->assertCount(12, $series['dates']);
        $this->assertSame('2026-01-31', $series['dates'][0]->toDateString());
        $this->assertSame('2026-12-11', end($series['dates'])->toDateString());
        $this->assertSame(['CAD'], array_keys($series['values']));
        $this->assertSame(50_000_000, $series['values']['CAD'][4]);           // May
        $this->assertSame(90_000_000, $series['values']['CAD'][5]);           // June: the property counts
        $this->assertSame(89_900_000, $series['values']['CAD'][11]);          // after Kroger

        // Without Assets, the property is left out.
        $this->assertSame(49_900_000, Series::monthly('networth', ['cash', 'loans'])['values']['CAD'][11]);

        $this->assertSame(40_000_000, Series::monthly('investment:'.$pine->id)['values']['CAD'][11]);
        $this->assertSame(49_900_000, Series::monthly('envelope:'.$this->envelope->id, ['cash'])['values']['CAD'][11]);
        $this->assertSame(49_900_000, Series::monthly('account:'.$this->bank->id)['values']['CAD'][11]);
    }

    public function test_accounts_can_be_charted_for_one_entity(): void
    {
        $business = Entity::factory()->create(['name' => 'Business']);
        $biz = Account::factory()->create(['entity_id' => $business->id, 'currency' => Currency::CAD]);
        Ledger::setOpening($biz, Currency::CAD, 700_000, Carbon::parse('2026-03-01'));

        $this->assertSame(50_700_000, Series::monthly('accounts')['values']['CAD'][11]);
        $this->assertSame(700_000, Series::monthly('accounts', entityId: $business->id)['values']['CAD'][11]);

        // One owner's net worth is their accounts: assets are no one's.
        $pine = Investment::factory()->create(['envelope_id' => $this->envelope->id, 'currency' => Currency::CAD]);
        Ledger::setHoldingOpening($pine, 40_000_000, Carbon::parse('2026-06-10'));
        $this->assertSame(700_000, Series::monthly('networth', entityId: $business->id)['values']['CAD'][11]);
        $this->assertSame(90_700_000, Series::monthly('networth')['values']['CAD'][11]);
    }

    public function test_combined_turns_usd_into_cad_at_each_days_rate_and_leaves_gaps_without_one(): void
    {
        $usd = Account::factory()->create(['currency' => Currency::USD]);
        Ledger::setOpening($usd, Currency::USD, 100_000, Carbon::parse('2026-01-01'));
        ExchangeRate::create(['date' => '2026-10-30', 'rate' => 1_380_000]);
        ExchangeRate::create(['date' => '2026-12-10', 'rate' => 1_400_000]);

        $series = Series::monthly('accounts');
        $combined = Series::combined($series);

        $this->assertNull($combined[8]);                                  // September: no rate yet
        $this->assertSame(50_000_000 + 138_000, $combined[9]);            // October 31 takes the 30th's
        $this->assertSame(50_000_000 + 138_000, $combined[10]);           // November 30 still the 30th's
        $this->assertSame(50_000_000 + 140_000, $combined[11]);           // today takes yesterday's
    }

    public function test_rates_arrive_from_the_bank_of_canada_and_a_failure_writes_nothing(): void
    {
        Http::fake([
            'www.bankofcanada.ca/*' => Http::sequence()
                ->push(['observations' => [
                    ['d' => '2026-12-09', 'FXUSDCAD' => ['v' => '1.3712']],
                    ['d' => '2026-12-10', 'FXUSDCAD' => ['v' => '1.3725']],
                    ['d' => 'bad', 'FXUSDCAD' => ['v' => '1.3']],
                ]])
                ->push(['observations' => [['d' => '2026-12-10', 'FXUSDCAD' => ['v' => '1.3800']]]])
                ->push('down', 503),
        ]);

        $this->assertSame(2, Rates::fetch(Carbon::parse('2026-12-01')));
        $this->assertSame(1_372_500, Rates::on(Carbon::parse('2026-12-13')));
        $this->assertNull(Rates::on(Carbon::parse('2026-12-08')));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'start_date=2026-12-01'));

        // Fetching a day already kept updates it rather than failing.
        $this->assertSame(1, Rates::fetch(Carbon::parse('2026-12-10')));
        $this->assertSame(1_380_000, Rates::on(Carbon::parse('2026-12-10')));

        $this->assertSame(0, Rates::fetch());
        $this->assertSame(2, ExchangeRate::count());
        $this->assertSame('2026-12-11', Rates::nextNeeded()->toDateString());
    }

    public function test_the_page_shows_a_chart_and_the_cash_flow_and_follows_its_choices(): void
    {
        $pine = Investment::factory()->create(['name' => 'Pine Street', 'envelope_id' => $this->envelope->id, 'currency' => Currency::CAD]);
        Ledger::recordInvestmentMoney($pine, $this->bank, Carbon::parse('2026-02-01'), InvestmentRole::Income, 250_000, 'Rent');

        $this->actingAs(User::factory()->create())->get('/reports')
            ->assertOk()
            ->assertSee('<title>Reports · Finances</title>', false)
            ->assertSee('Net worth, Canadian dollars')
            ->assertSee('data-chart="CAD"', false)
            ->assertSee('data-cash-flow="CAD"', false)
            ->assertSee('Feb 2026');

        Volt::test('reports.index')
            ->set('currencies', 'combined')
            ->assertSee('CAD and USD in CAD at each day’s rate')
            ->set('subject', 'investment:'.$pine->id)
            ->assertSee('Pine Street')
            ->set('period', 'year')
            ->assertSee('2026')
            ->set('subject', 'networth')
            ->set('buckets', [])
            ->assertSee('Tick Cash, Assets or Loans to chart them.')
            ->set('subject', 'nonsense')
            ->assertSee('Nothing has moved here yet.');

        // A mangled address opens the page rather than failing.
        $this->get('/reports?buckets=cash&range[]=x')->assertOk();
    }
}
