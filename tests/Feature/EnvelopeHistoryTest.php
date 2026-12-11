<?php

namespace Tests\Feature;

use App\Enums\Currency;
use App\Enums\LoanDirection;
use App\Models\Account;
use App\Models\Category;
use App\Models\Envelope;
use App\Models\Investment;
use App\Models\Loan;
use App\Models\Tag;
use App\Models\User;
use App\Support\EnvelopeHistory;
use App\Support\Ledger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * .specs/finances.md: envelope history, every change to Cash, Assets and
 * Loans with a running balance, filterable by currency, category, tag and
 * date.
 */
class EnvelopeHistoryTest extends TestCase
{
    use RefreshDatabase;

    private Envelope $envelope;

    private Account $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bank = Account::factory()->create(['currency' => Currency::CAD]);
        $this->envelope = Envelope::factory()->create(['name' => 'Month Money']);
        Ledger::setOpening($this->bank, Currency::CAD, 100_000, Carbon::parse('2026-12-01'));
        Ledger::setOpening($this->envelope, Currency::CAD, 100_000, Carbon::parse('2026-12-01'));
        Ledger::setOpening($this->envelope, Currency::USD, 20_000, Carbon::parse('2026-12-01'));
    }

    public function test_every_change_carries_the_running_balance_of_its_bucket_and_currency(): void
    {
        Ledger::recordTransaction($this->bank, Carbon::parse('2026-12-03'), 'Kroger', -8_420, [['envelope_id' => $this->envelope->id, 'amount' => -8_420]]);
        Ledger::recordTransaction($this->bank, Carbon::parse('2026-12-05'), 'Costco', -21_215, [['envelope_id' => $this->envelope->id, 'amount' => -21_215]]);

        $rows = EnvelopeHistory::rows($this->envelope->id)['rows'];

        // Latest first: Costco, Kroger, then the two openings.
        $this->assertSame(['Costco', 'Kroger'], [$rows[0]['posting']->entry->payee, $rows[1]['posting']->entry->payee]);
        $this->assertSame(100_000 - 8_420 - 21_215, $rows[0]['balance']);
        $this->assertSame(100_000 - 8_420, $rows[1]['balance']);
        $this->assertSame(4, $rows->count());
    }

    public function test_a_filter_hides_rows_but_keeps_the_balance_beside_each(): void
    {
        $food = Category::factory()->create(['name' => 'Food', 'kind' => 'expense']);
        $groceries = Category::factory()->create(['name' => 'Groceries', 'kind' => 'expense', 'parent_id' => $food->id]);
        $pesach = Tag::factory()->create(['name' => 'Pesach']);

        Ledger::recordTransaction($this->bank, Carbon::parse('2026-12-03'), 'Kroger', -8_420, [['envelope_id' => $this->envelope->id, 'amount' => -8_420, 'category_id' => $groceries->id, 'tags' => [$pesach->id]]]);
        Ledger::recordTransaction($this->bank, Carbon::parse('2026-12-05'), 'Hardware', -5_000, [['envelope_id' => $this->envelope->id, 'amount' => -5_000]]);
        Ledger::recordTransaction($this->bank, Carbon::parse('2026-12-07'), 'Kroger', -1_000, [['envelope_id' => $this->envelope->id, 'amount' => -1_000, 'category_id' => $groceries->id]]);

        // A parent category takes in its subcategories.
        $byCategory = EnvelopeHistory::rows($this->envelope->id, ['category' => $food->id])['rows'];
        $this->assertSame([100_000 - 8_420 - 5_000 - 1_000, 100_000 - 8_420], $byCategory->pluck('balance')->all());

        $byTag = EnvelopeHistory::rows($this->envelope->id, ['tag' => $pesach->id])['rows'];
        $this->assertSame([91_580], $byTag->pluck('balance')->all());

        $byDate = EnvelopeHistory::rows($this->envelope->id, ['from' => '2026-12-04', 'to' => '2026-12-06'])['rows'];
        $this->assertSame(['Hardware'], $byDate->map(fn ($r) => $r['posting']->entry->payee)->all());
        $this->assertSame(86_580, $byDate[0]['balance']);

        $usd = EnvelopeHistory::rows($this->envelope->id, ['currency' => 'USD'])['rows'];
        $this->assertSame([20_000], $usd->pluck('balance')->all());
    }

    public function test_assets_and_loans_run_apart_from_cash(): void
    {
        $house = Investment::factory()->create(['name' => 'Pine Street', 'envelope_id' => $this->envelope->id, 'currency' => Currency::CAD]);
        Ledger::setHoldingOpening($house, 400_000_00, Carbon::parse('2026-12-02'));
        Ledger::value($house, Carbon::parse('2026-12-04'), 412_000_00);
        $loan = Loan::factory()->create(['name' => 'Moshe', 'direction' => LoanDirection::Given, 'currency' => Currency::CAD, 'envelope_id' => $this->envelope->id]);
        Ledger::setHoldingOpening($loan, 15_000_00, Carbon::parse('2026-12-03'));

        $assets = EnvelopeHistory::rows($this->envelope->id, ['bucket' => 'assets'])['rows'];
        $this->assertSame([412_000_00, 400_000_00], $assets->pluck('balance')->all());

        $loans = EnvelopeHistory::rows($this->envelope->id, ['bucket' => 'loans'])['rows'];
        $this->assertSame([15_000_00], $loans->pluck('balance')->all());

        // Cash is untouched by either.
        $cash = EnvelopeHistory::rows($this->envelope->id, ['bucket' => 'cash', 'currency' => 'CAD'])['rows'];
        $this->assertSame([100_000], $cash->pluck('balance')->all());

        $this->actingAs(User::factory()->create());
        Volt::test('envelopes.show', ['envelope' => $this->envelope])
            ->assertSee('History')
            ->assertSee('Pine Street: Valued at')
            ->assertSee('lent')
            ->set('bucket', 'loans')
            ->assertSee('Moshe')
            ->assertDontSee('Pine Street: Valued at')
            ->set('from', '2027-01-01')
            ->assertSee('Nothing matches these filters.')
            ->call('clearFilters')
            ->assertSee('Pine Street: Valued at');
    }
}
