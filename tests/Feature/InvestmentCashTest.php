<?php

namespace Tests\Feature;

use App\Enums\AccountKind;
use App\Enums\BalanceSource;
use App\Enums\BankProvider;
use App\Enums\ConnectionStatus;
use App\Enums\Currency;
use App\Enums\InvestmentAccess;
use App\Enums\InvestmentRole;
use App\Jobs\SyncBankConnection;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\Entity;
use App\Models\Entry;
use App\Models\Investment;
use App\Models\User;
use App\Support\Balances;
use App\Support\Investments;
use App\Support\Ledger;
use App\Support\Reconciliation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * .specs/finances.md, cash in investment accounts: the feed brings what
 * moved the cash and the cash balance, never what the holdings are worth;
 * Jacob allows it once per bank without a new Plaid login; and trouble with
 * it never stops the bank's other accounts.
 */
class InvestmentCashTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-25 15:00:00');
        config(['services.plaid.client_id' => 'client', 'services.plaid.secret' => 'secret', 'services.plaid.env' => 'sandbox']);
    }

    /** @param  array<string, mixed>  $extra */
    private function trade(string $id, string $type, string $subtype, ?float $amount, ?string $security = null, string $date = '2026-12-10', array $extra = []): array
    {
        return $extra + ['investment_transaction_id' => $id, 'account_id' => 'broker', 'type' => $type, 'subtype' => $subtype, 'amount' => $amount, 'security_id' => $security, 'date' => $date, 'name' => strtoupper("$subtype $id"), 'iso_currency_code' => 'USD'];
    }

    /**
     * @param  list<array<string, mixed>>  $trades
     * @param  array<string, mixed>  $item
     */
    private function fakePlaid(array $trades = [], array $item = ['products' => ['transactions'], 'consented_products' => ['transactions', 'investments']], mixed $investments = null, float $total = 1_410_986.10, ?float $cash = 2_070.13): void
    {
        Http::fake([
            'sandbox.plaid.com/transactions/sync' => Http::response(['added' => [
                ['transaction_id' => 't1', 'account_id' => 'chq', 'amount' => 20, 'date' => '2026-12-10', 'name' => 'KROGER', 'pending' => false],
            ], 'modified' => [], 'removed' => [], 'has_more' => false, 'next_cursor' => 'c-next']),
            'sandbox.plaid.com/accounts/get' => Http::response(['item' => $item, 'accounts' => [
                ['account_id' => 'chq', 'name' => 'Checking', 'mask' => '2977', 'type' => 'depository', 'balances' => ['current' => 100, 'available' => 90, 'iso_currency_code' => 'USD']],
                ['account_id' => 'broker', 'name' => 'WellsTrade', 'mask' => '2364', 'type' => 'investment', 'balances' => ['current' => $total, 'available' => $cash, 'iso_currency_code' => 'USD']],
            ]]),
            'sandbox.plaid.com/investments/transactions/get' => $investments ?? Http::response([
                'investment_transactions' => $trades,
                'total_investment_transactions' => count($trades),
                'securities' => [
                    ['security_id' => 'stock', 'name' => 'Acme Corp', 'type' => 'equity', 'is_cash_equivalent' => false],
                    ['security_id' => 'sweep', 'name' => 'Money Market Sweep', 'type' => 'cash', 'is_cash_equivalent' => true],
                ],
            ]),
        ]);
    }

    private function connection(): BankConnection
    {
        return BankConnection::create(['provider' => BankProvider::Plaid, 'institution' => 'Wells Fargo', 'credentials' => 'access-1', 'item_id' => 'item-1']);
    }

    private function fed(BankConnection $connection, string $feedId): Account
    {
        return Account::factory()->usd()->create(['bank_connection_id' => $connection->id, 'feed_account_id' => $feedId, 'feed_from' => '2026-12-01']);
    }

    public function test_what_moves_the_cash_comes_in_and_nothing_else(): void
    {
        $connection = $this->connection();
        $account = $this->fed($connection, 'broker');
        $this->fakePlaid([
            $this->trade('dep', 'cash', 'deposit', -5000),
            $this->trade('buy', 'buy', 'buy', 3000.50, 'stock'),
            $this->trade('sell', 'sell', 'sell', -1200, 'stock'),
            $this->trade('div', 'cash', 'dividend', -45.25, 'stock'),
            $this->trade('fee', 'fee', 'management fee', 10),
            $this->trade('out', 'cash', 'withdrawal', 500),
            // Into and out of the fund the cash sits in: still cash.
            $this->trade('swept', 'buy', 'buy', 5000, 'sweep'),
            // Shares arriving from another broker, at their value.
            $this->trade('shares', 'transfer', 'transfer', -90000, 'stock'),
            $this->trade('wire', 'transfer', 'transfer', -700),
            $this->trade('later', 'cash', 'pending credit', -60),
            $this->trade('blank', 'cash', 'interest', null),
            $this->trade('early', 'cash', 'deposit', -999, null, '2026-11-20'),
        ]);

        SyncBankConnection::dispatchSync($connection->id);

        $this->assertEqualsCanonicalizing(
            ['dep' => 500000, 'buy' => -300050, 'sell' => 120000, 'div' => 4525, 'fee' => -1000, 'out' => -50000, 'wire' => 70000],
            Entry::query()->get()->mapWithKeys(fn (Entry $e) => [str_replace($account->id.':id:', '', $e->external_id) => $e->realAmount()])->all(),
        );
        $this->assertSame(343475, Balances::account($account));
        $this->assertNull($connection->fresh()->last_error);
    }

    public function test_the_check_is_against_the_cash_and_the_market_does_not_move_it(): void
    {
        $connection = $this->connection();
        $account = $this->fed($connection, 'broker');
        Ledger::setOpening($account, Currency::USD, 207013, Carbon::parse('2026-11-30'));

        $this->fakePlaid(total: 1_410_986.10);
        SyncBankConnection::dispatchSync($connection->id);
        $this->assertSame(207013, $account->balanceChecks()->sole()->amount);
        $this->assertSame(0, Reconciliation::status($account)['difference']);

        $this->travel(1)->days();
        Http::swap(new Factory);
        $this->fakePlaid(total: 1_600_000);
        SyncBankConnection::dispatchSync($connection->id);
        $this->assertSame(0, Reconciliation::status($account)['difference']);
        $this->assertSame(0, Entry::query()->where('kind', 'transaction')->count());
    }

    public function test_a_bank_that_does_not_give_the_cash_gets_no_check(): void
    {
        $connection = $this->connection();
        $account = $this->fed($connection, 'broker');
        $this->fakePlaid(item: ['products' => ['transactions'], 'available_products' => ['balance']], cash: null);

        SyncBankConnection::dispatchSync($connection->id);

        $this->assertSame(0, $account->balanceChecks()->count());
        $this->assertSame(InvestmentAccess::Unsupported, $connection->fresh()->investments);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/investments/'));
    }

    public function test_every_page_is_read_and_a_second_sync_adds_nothing_twice(): void
    {
        $connection = $this->connection();
        $account = $this->fed($connection, 'broker');
        $page = fn (string $id) => ['investment_transactions' => [$this->trade($id, 'cash', 'deposit', -10)], 'total_investment_transactions' => 2, 'securities' => []];
        $this->fakePlaid(investments: Http::sequence()->push($page('a'))->push($page('b'))->push($page('a'))->push($page('b')));

        SyncBankConnection::dispatchSync($connection->id);
        SyncBankConnection::dispatchSync($connection->id);

        $this->assertSame(2000, Balances::account($account));
        $asked = Http::recorded(fn (Request $r) => str_contains($r->url(), '/investments/'))->map(fn ($pair) => [$pair[0]['start_date'], $pair[0]['options']['offset']])->values()->all();
        $this->assertSame([['2026-12-01', 0], ['2026-12-01', 1], ['2026-12-11', 0], ['2026-12-11', 1]], $asked);
    }

    public function test_history_not_ready_is_said_and_read_from_the_start_next_time_while_the_other_accounts_sync(): void
    {
        $connection = $this->connection();
        $chequing = $this->fed($connection, 'chq');
        $broker = $this->fed($connection, 'broker');
        $this->fakePlaid(investments: Http::sequence()
            ->push(['error_code' => 'PRODUCT_NOT_READY'], 400)
            ->push(['investment_transactions' => [$this->trade('a', 'cash', 'deposit', -10, null, '2026-12-02')], 'total_investment_transactions' => 1, 'securities' => []]));

        SyncBankConnection::dispatchSync($connection->id);

        $connection->refresh();
        $this->assertSame(-2000, Balances::account($chequing));
        $this->assertSame(ConnectionStatus::Connected, $connection->status);
        $this->assertSame('c-next', $connection->cursor);
        $this->assertStringContainsString('still gathering', $connection->last_error);
        $this->assertNull($connection->investments_synced_at);

        SyncBankConnection::dispatchSync($connection->id);
        $this->assertSame(1000, Balances::account($broker), 'a line older than two weeks still arrives');
        $this->assertNull($connection->fresh()->last_error);
    }

    public function test_jacob_is_asked_to_allow_it_once_with_the_connection_he_has(): void
    {
        $connection = $this->connection();
        $this->fed($connection, 'chq');
        $this->fakePlaid(item: ['products' => ['transactions'], 'consented_products' => ['transactions'], 'available_products' => ['investments']]);
        SyncBankConnection::dispatchSync($connection->id);

        $user = User::factory()->create();
        Volt::actingAs($user)->test('connections.index')->assertDontSee('Allow cash transactions');

        $this->fed($connection, 'broker');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/investments/'));
        Http::fake(['sandbox.plaid.com/link/token/create' => Http::response(['link_token' => 'link-1'])]);

        Volt::actingAs($user)->test('connections.index')
            ->assertSee('Allow cash transactions')
            ->call('linkToken', $connection->id, true)
            ->assertHasNoErrors();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/link/token/create')
            && $r['access_token'] === 'access-1' && $r['additional_consented_products'] === ['investments'] && ! isset($r['products']));
    }

    public function test_a_refusal_by_the_bank_brings_the_button_back(): void
    {
        $connection = $this->connection();
        $this->fed($connection, 'broker');
        $this->fakePlaid(investments: Http::response(['error_code' => 'ADDITIONAL_CONSENT_REQUIRED'], 400));

        SyncBankConnection::dispatchSync($connection->id);

        $this->assertSame(InvestmentAccess::Needed, $connection->fresh()->investments);
        $this->assertTrue($connection->fresh()->wantsInvestmentAccess());
    }

    public function test_bringing_one_in_makes_a_brokerage_account_and_an_unsupported_bank_starts_on_leave_it_out(): void
    {
        Queue::fake();
        Entity::factory()->create();
        $feed = [['id' => 'broker', 'name' => 'WellsTrade', 'mask' => '2364', 'currency' => 'USD', 'type' => 'investment', 'balance' => 207013]];
        $wells = $this->connection();
        $wells->update(['feed_accounts' => $feed, 'investments' => InvestmentAccess::Needed, 'investments_synced_at' => now()]);
        $td = BankConnection::create(['provider' => BankProvider::Plaid, 'institution' => 'TD', 'credentials' => 'x', 'item_id' => 'item-2', 'feed_accounts' => $feed, 'investments' => InvestmentAccess::Unsupported]);

        Volt::actingAs(User::factory()->create())->test('connections.index')
            ->assertSet("mapping.{$td->id}:broker.account", 'ignore')
            ->assertSet("mapping.{$wells->id}:broker.account", 'new')
            ->assertSee('This bank does not share investment transactions')
            ->call('bringIn', $wells->id, 'broker')
            ->assertHasNoErrors();

        $this->assertSame(AccountKind::Brokerage, Account::query()->sole()->kind);
        $this->assertNull($wells->fresh()->investments_synced_at, 'its history is read from the start');
    }

    public function test_a_purchase_from_the_feed_is_linked_to_the_investment_it_bought(): void
    {
        $connection = $this->connection();
        $account = $this->fed($connection, 'broker');
        $investment = Investment::factory()->create(['currency' => Currency::USD]);
        $this->fakePlaid([$this->trade('buy', 'buy', 'buy', 3000, 'stock'), $this->trade('div', 'cash', 'dividend', -45, 'stock')]);
        SyncBankConnection::dispatchSync($connection->id);

        $entry = fn (string $id) => Entry::query()->where('external_id', "{$account->id}:id:$id")->sole();
        $page = Volt::actingAs(User::factory()->create())->test('investments.show', ['investment' => $investment]);
        $page->set('link_entry_id', $entry('buy')->id)->set('link_role', InvestmentRole::CapitalIn->value)->call('link')->assertHasNoErrors();
        $page->set('link_entry_id', $entry('div')->id)->set('link_role', InvestmentRole::Income->value)->call('link')->assertHasNoErrors();

        $this->assertSame(-295500, Balances::account($account), 'linking moves no cash a second time');
        $this->assertSame(300000, Investments::value($investment));

        // The next sync reads the same days again and leaves the links alone.
        SyncBankConnection::dispatchSync($connection->id);
        $this->assertSame(-295500, Balances::account($account));
        $this->assertSame($investment->id, $entry('buy')->investment_id);
    }

    public function test_what_the_bank_leaves_unclear_is_named_and_not_guessed_at(): void
    {
        $connection = $this->connection();
        $account = $this->fed($connection, 'broker');
        $this->fakePlaid(investments: Http::response([
            'accounts' => [['account_id' => 'broker', 'balances' => ['iso_currency_code' => 'USD']]],
            'investment_transactions' => $trades = [
                $this->trade('lost', 'transfer', 'transfer', -90000, 'gone'),
                $this->trade('cad', 'buy', 'buy', 1000, 'stock', extra: ['iso_currency_code' => 'CAD']),
                $this->trade('typeless', 'cash', 'x', 7, 'stock', extra: ['type' => null]),
                $this->trade('plain', 'cash', 'x', -5000, extra: ['type' => null]),
                $this->trade('coin', 'buy', 'buy', 100, 'doge'),
                $this->trade('old', 'transfer', 'transfer', -1, 'gone', '2026-11-20'),
            ],
            'total_investment_transactions' => count($trades),
            'securities' => [
                ['security_id' => 'stock', 'name' => 'Acme', 'type' => 'equity', 'is_cash_equivalent' => false],
                ['security_id' => 'doge', 'name' => 'Dogecoin', 'type' => 'cryptocurrency', 'is_cash_equivalent' => true],
            ],
        ]));

        SyncBankConnection::dispatchSync($connection->id);

        $this->assertSame(490000, Balances::account($account));
        $said = $connection->fresh()->last_error;
        $this->assertStringContainsString('TRANSFER LOST 90,000.00 USD on 2026-12-10', $said);
        $this->assertStringContainsString('BUY CAD 1,000.00 CAD', $said);
        $this->assertStringContainsString('X TYPELESS', $said);
        $this->assertStringNotContainsString('OLD', $said);
    }

    public function test_a_check_against_the_whole_value_goes_and_none_is_kept_until_the_lines_are_read(): void
    {
        $connection = $this->connection();
        $account = $this->fed($connection, 'broker');
        Reconciliation::record($account, now(), BalanceSource::Bank, 141098610);
        $this->fakePlaid(item: ['products' => ['transactions'], 'consented_products' => ['transactions'], 'available_products' => ['investments']]);

        SyncBankConnection::dispatchSync($connection->id);
        $this->assertNull(Reconciliation::status($account));

        Http::swap(new Factory);
        $this->fakePlaid();
        SyncBankConnection::dispatchSync($connection->id);
        $this->assertSame(207013, Reconciliation::latest($account)->amount);
    }

    public function test_a_new_sign_in_wanted_for_investments_shows_the_button_and_keeps_the_other_lines(): void
    {
        $connection = $this->connection();
        $chequing = $this->fed($connection, 'chq');
        $this->fed($connection, 'broker');
        $this->fakePlaid(investments: Http::response(['error_code' => 'ITEM_LOGIN_REQUIRED'], 400));

        SyncBankConnection::dispatchSync($connection->id);

        $this->assertSame(ConnectionStatus::Expired, $connection->fresh()->status);
        $this->assertSame(-2000, Balances::account($chequing));
        Volt::actingAs(User::factory()->create())->test('connections.index')->assertSee('Sign in again');
    }

    public function test_a_bank_that_lists_no_consent_is_simply_asked(): void
    {
        $connection = $this->connection();
        $account = $this->fed($connection, 'broker');
        $this->fakePlaid([$this->trade('dep', 'cash', 'deposit', -10)], ['products' => ['transactions'], 'available_products' => ['investments']]);

        SyncBankConnection::dispatchSync($connection->id);

        $this->assertSame(1000, Balances::account($account));
    }
}
