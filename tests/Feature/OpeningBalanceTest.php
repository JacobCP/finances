<?php

namespace Tests\Feature;

use App\Enums\Currency;
use App\Enums\EntryKind;
use App\Models\Account;
use App\Models\Category;
use App\Models\Entry;
use App\Models\Envelope;
use App\Models\Posting;
use App\Support\Balances;
use App\Support\Ledger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * .specs/finances.md, Transactions: an opening balance sets a starting amount
 * on an account or envelope. Backdated, it changes later balances. It is
 * never income, so it triggers no ma'aser and counts toward no return: both
 * of those read income through Posting::income(), which leaves it out.
 */
class OpeningBalanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_backdated_opening_balance_updates_later_balances(): void
    {
        $account = Account::factory()->create();
        Ledger::recordTransaction($account, Carbon::parse('2026-12-05'), 'Kroger', -8420);

        $this->assertSame(-8420, Balances::account($account, Carbon::parse('2026-12-06')));

        Ledger::setOpening($account, Currency::CAD, 100000, Carbon::parse('2026-11-01'));

        $this->assertSame(0, Balances::account($account, Carbon::parse('2026-10-31')));
        $this->assertSame(100000, Balances::account($account, Carbon::parse('2026-11-01')));
        $this->assertSame(91580, Balances::account($account, Carbon::parse('2026-12-06')));
        $this->assertSame(91580, Balances::account($account));
    }

    public function test_setting_it_again_replaces_it_and_zero_removes_it(): void
    {
        $envelope = Envelope::factory()->create();

        Ledger::setOpening($envelope, Currency::USD, 5000, Carbon::parse('2026-11-01'));
        Ledger::setOpening($envelope, Currency::USD, 7000, Carbon::parse('2026-10-01'));
        Ledger::setOpening($envelope, Currency::CAD, 300, Carbon::parse('2026-10-01'));

        $this->assertSame(7000, Balances::envelope($envelope->id, Currency::USD));
        $this->assertSame(300, Balances::envelope($envelope->id, Currency::CAD));
        $this->assertSame(2, Entry::where('kind', EntryKind::Opening)->count());

        Ledger::setOpening($envelope, Currency::USD, 0, Carbon::parse('2026-10-01'));
        $this->assertSame(0, Balances::envelope($envelope->id, Currency::USD));
        $this->assertSame(1, Entry::where('kind', EntryKind::Opening)->count());
    }

    public function test_it_is_never_income(): void
    {
        $account = Account::factory()->create();
        $envelope = Envelope::factory()->create();
        $salary = Category::factory()->income()->create(['name' => 'Salary']);

        Ledger::setOpening($account, Currency::CAD, 100000, Carbon::parse('2026-11-01'));
        Ledger::setOpening($envelope, Currency::CAD, 100000, Carbon::parse('2026-11-01'));
        // Even with an income category forced onto it.
        Posting::query()->whereNotNull('envelope_id')->update(['category_id' => $salary->id]);

        $this->assertSame(0, Posting::query()->income()->count());

        Ledger::recordTransaction($account, Carbon::parse('2026-12-01'), 'Employer', 250000, [
            ['envelope_id' => $envelope->id, 'amount' => 250000, 'category_id' => $salary->id],
        ]);

        $this->assertSame(250000, (int) Posting::query()->income()->sum('amount'));
    }

    public function test_an_account_opening_balance_is_in_the_accounts_currency(): void
    {
        $account = Account::factory()->create();

        $this->expectException(\InvalidArgumentException::class);
        Ledger::setOpening($account, Currency::USD, 100, Carbon::parse('2026-11-01'));
    }
}
