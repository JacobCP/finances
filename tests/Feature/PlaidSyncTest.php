<?php

namespace Tests\Feature;

use App\Enums\BalanceSource;
use App\Enums\BankProvider;
use App\Enums\ConnectionStatus;
use App\Enums\Currency;
use App\Jobs\RemovePlaidItem;
use App\Jobs\SyncBankConnection;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\Entity;
use App\Models\Entry;
use App\Models\Envelope;
use App\Models\Rule;
use App\Models\User;
use App\Support\Balances;
use App\Support\Bank\BankSync;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * .specs/finances.md, Done when: synced transactions land through rules or
 * in the review list, with Plaid faked. Plus what makes a feed safe to
 * leave running: each line once, nothing before the feed's start, pending
 * lines left for their posted copy, the bank's balance kept for the check,
 * the token never stored or shown in the clear, and a sync that fails says
 * so instead of looking connected.
 */
class PlaidSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.plaid.client_id' => 'client', 'services.plaid.secret' => 'secret', 'services.plaid.env' => 'sandbox']);
    }

    /** A Plaid transaction: Plaid's sign, positive for money out. */
    private function txn(string $id, string $accountId, float $amount, string $name, string $date = '2026-12-05', bool $pending = false): array
    {
        return ['transaction_id' => $id, 'account_id' => $accountId, 'amount' => $amount, 'iso_currency_code' => 'CAD', 'date' => $date, 'name' => $name, 'merchant_name' => null, 'pending' => $pending];
    }

    /** @param  list<array<string, mixed>>  $pages */
    private function fakePlaid(array $pages, int $balance = 1_000_00): void
    {
        $sequence = Http::sequence();
        foreach ($pages as $page) {
            $sequence->push($page + ['added' => [], 'modified' => [], 'removed' => [], 'has_more' => false, 'next_cursor' => 'c-next']);
        }

        Http::fake([
            'sandbox.plaid.com/transactions/sync' => $sequence,
            'sandbox.plaid.com/accounts/get' => Http::response(['accounts' => [
                ['account_id' => 'chq', 'name' => 'Chequing', 'mask' => '1234', 'type' => 'depository', 'balances' => ['current' => $balance / 100, 'iso_currency_code' => 'CAD']],
                ['account_id' => 'visa', 'name' => 'Visa', 'mask' => '9876', 'type' => 'credit', 'balances' => ['current' => 250.10, 'iso_currency_code' => 'CAD']],
            ]]),
        ]);
    }

    private function connection(): BankConnection
    {
        return BankConnection::create([
            'provider' => BankProvider::Plaid,
            'institution' => 'TD',
            'credentials' => 'access-sandbox-secret-token',
            'item_id' => 'item-1',
        ]);
    }

    private function fed(BankConnection $connection, string $feedId = 'chq', array $attributes = []): Account
    {
        return Account::factory()->create($attributes + [
            'bank_connection_id' => $connection->id,
            'feed_account_id' => $feedId,
            'feed_from' => '2026-12-01',
        ]);
    }

    public function test_synced_transactions_land_through_rules_or_in_review(): void
    {
        $connection = $this->connection();
        $account = $this->fed($connection);
        $groceries = Envelope::factory()->create();
        Rule::factory()->create(['match' => 'kroger', 'envelope_id' => $groceries->id]);

        $this->fakePlaid([[
            'added' => [
                $this->txn('t1', 'chq', 84.20, 'KROGER #412'),
                $this->txn('t2', 'chq', -2500, 'PAYROLL'),
            ],
        ]]);

        SyncBankConnection::dispatchSync($connection->id);

        $kroger = Entry::query()->where('external_id', $account->id.':id:t1')->sole();
        $payroll = Entry::query()->where('external_id', $account->id.':id:t2')->sole();

        // Plaid's sign is turned: 84.20 out is -8420 here.
        $this->assertSame(-8420, $kroger->realAmount());
        $this->assertSame(0, $kroger->toPlace(), 'the rule placed it');
        $this->assertSame(-8420, Balances::envelope($groceries->id, Currency::CAD));

        $this->assertSame(250000, $payroll->realAmount());
        $this->assertTrue(Entry::query()->waiting()->whereKey($payroll->id)->exists(), 'no rule: it waits in review');
        $this->assertSame(241580, Balances::account($account));

        $connection->refresh();
        $this->assertSame(ConnectionStatus::Connected, $connection->status);
        $this->assertSame('c-next', $connection->cursor);
        $this->assertNotNull($connection->last_synced_at);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://sandbox.plaid.com/transactions/sync'
            && $request['access_token'] === 'access-sandbox-secret-token' && ! isset($request['cursor']));
    }

    public function test_tying_an_account_during_a_sync_keeps_its_reset_and_syncs_again(): void
    {
        Queue::fake();
        $connection = $this->connection();
        // Already reset once, by the first account tied: the second reset
        // writes the same empty cursor, and still has to be noticed.
        $connection->update(['cursor' => null, 'last_synced_at' => null, 'resets' => 1]);
        $this->fed($connection);

        Http::fake([
            // While the bank answers, Jacob ties a new account: the cursor
            // is reset so its history comes in (connections page, bringIn).
            'sandbox.plaid.com/transactions/sync' => function () use ($connection) {
                BankConnection::query()->whereKey($connection->id)->update(['cursor' => null, 'last_synced_at' => null, 'resets' => 2]);

                return Http::response(['added' => [], 'modified' => [], 'removed' => [], 'has_more' => false, 'next_cursor' => 'c-next']);
            },
            'sandbox.plaid.com/accounts/get' => Http::response(['accounts' => []]),
        ]);

        app(BankSync::class)->run($connection);

        $connection->refresh();
        $this->assertNull($connection->cursor, 'the reset outlives the sync that was running');
        $this->assertNull($connection->last_synced_at);
        $this->assertSame(ConnectionStatus::Connected, $connection->status);
        Queue::assertPushed(SyncBankConnection::class, fn ($job) => $job->connectionId === $connection->id);
    }

    public function test_a_line_arrives_once_even_when_plaid_sends_it_again(): void
    {
        $connection = $this->connection();
        $account = $this->fed($connection);
        $line = $this->txn('t1', 'chq', 12.00, 'TIM HORTONS');

        $this->fakePlaid([['added' => [$line]], ['added' => [$line]]]);

        SyncBankConnection::dispatchSync($connection->id);
        SyncBankConnection::dispatchSync($connection->id);

        $this->assertSame(1, Entry::query()->where('external_id', $account->id.':id:t1')->count());
        $this->assertSame(-1200, Balances::account($account));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/transactions/sync') && ($request['cursor'] ?? null) === 'c-next');
    }

    public function test_a_line_deleted_by_hand_is_not_brought_back(): void
    {
        $connection = $this->connection();
        $account = $this->fed($connection);
        $line = $this->txn('t1', 'chq', 84.20, 'KROGER');
        $this->fakePlaid([['added' => [$line]], ['added' => [$line]]]);

        SyncBankConnection::dispatchSync($connection->id);
        $entry = Entry::query()->sole();
        Volt::actingAs(User::factory()->create())->test('transactions.edit', ['entry' => $entry])->call('delete');
        $connection->update(['cursor' => null]);
        SyncBankConnection::dispatchSync($connection->id);

        $this->assertSame(0, Entry::query()->count());
        $this->assertSame(0, Balances::account($account));
    }

    public function test_pages_are_all_read_and_pending_and_early_lines_are_left_out(): void
    {
        $connection = $this->connection();
        $account = $this->fed($connection);
        $other = Account::factory()->create();

        $this->fakePlaid([
            ['added' => [$this->txn('p1', 'chq', 5, 'ONE')], 'has_more' => true, 'next_cursor' => 'c-1'],
            ['added' => [
                $this->txn('p2', 'chq', 6, 'TWO'),
                $this->txn('pending', 'chq', 7, 'NOT POSTED YET', pending: true),
                $this->txn('early', 'chq', 8, 'BEFORE THE OPENING', '2026-11-28'),
                $this->txn('elsewhere', 'savings', 9, 'NOT TIED TO AN ACCOUNT'),
            ]],
        ]);

        SyncBankConnection::dispatchSync($connection->id);

        $this->assertSame(['ONE', 'TWO'], Entry::query()->orderBy('id')->pluck('payee')->all());
        $this->assertSame(-1100, Balances::account($account));
        $this->assertSame(0, Balances::account($other));
        $this->assertSame('c-next', $connection->fresh()->cursor);
    }

    public function test_changed_and_removed_lines_follow_the_bank(): void
    {
        $connection = $this->connection();
        $account = $this->fed($connection);
        $envelope = Envelope::factory()->create();
        Rule::factory()->create(['match' => 'amazon', 'envelope_id' => $envelope->id]);

        $this->fakePlaid([
            ['added' => [$this->txn('a', 'chq', 30, 'AMAZON'), $this->txn('b', 'chq', 40, 'DOUBLE CHARGE')]],
            ['modified' => [$this->txn('a', 'chq', 35, 'AMAZON.CA MARKETPLACE', '2026-12-06')], 'removed' => [['transaction_id' => 'b', 'account_id' => 'chq']]],
        ]);

        SyncBankConnection::dispatchSync($connection->id);
        SyncBankConnection::dispatchSync($connection->id);

        $amazon = Entry::query()->where('external_id', $account->id.':id:a')->sole();
        $this->assertSame(-3500, $amazon->realAmount());
        $this->assertSame('2026-12-06', $amazon->date->toDateString());
        $this->assertSame('AMAZON', $amazon->payee, 'a payee a rule or Jacob set is not undone');
        // The envelope keeps what Jacob placed; the 5.00 more waits.
        $this->assertSame(-500, $amazon->toPlace());
        $this->assertFalse(Entry::query()->where('external_id', $account->id.':id:b')->exists());
        $this->assertSame(-3500, Balances::account($account));
    }

    public function test_the_banks_balance_is_kept_as_todays_check_with_a_card_owing_negative(): void
    {
        $connection = $this->connection();
        $chequing = $this->fed($connection);
        $visa = $this->fed($connection, 'visa');

        $this->fakePlaid([[]], 1_234_56);
        SyncBankConnection::dispatchSync($connection->id);

        $this->assertSame(123456, $chequing->balanceChecks()->sole()->amount);
        $this->assertSame(BalanceSource::Bank, $chequing->balanceChecks()->sole()->source);
        $this->assertSame(-25010, $visa->balanceChecks()->sole()->amount);
    }

    public function test_an_account_in_another_currency_at_the_bank_takes_nothing(): void
    {
        $connection = $this->connection();
        $account = $this->fed($connection, attributes: ['currency' => Currency::USD]);

        $this->fakePlaid([['added' => [$this->txn('t1', 'chq', 10, 'CAD LINE')]]]);
        SyncBankConnection::dispatchSync($connection->id);

        $this->assertSame(0, Balances::account($account));
        $this->assertStringContainsString('in CAD at the bank but USD here', $connection->fresh()->last_error);
        $this->assertNull($connection->fresh()->cursor, 'the cursor waits, so the lines come once it is fixed');
    }

    public function test_a_bank_wanting_a_new_sign_in_marks_the_connection_expired(): void
    {
        $connection = $this->connection();
        $this->fed($connection);

        Http::fake(['sandbox.plaid.com/*' => Http::response(['error_type' => 'ITEM_ERROR', 'error_code' => 'ITEM_LOGIN_REQUIRED', 'error_message' => 'login required'], 400)]);
        SyncBankConnection::dispatchSync($connection->id);

        $connection->refresh();
        $this->assertSame(ConnectionStatus::Expired, $connection->status);
        $this->assertStringContainsString('sign in again', $connection->last_error);
        $this->assertSame(0, Entry::query()->count());

        // The schedule leaves an expired connection alone until Jacob signs in.
        Queue::fake();
        $this->artisan('bank:sync')->assertSuccessful();
        Queue::assertNothingPushed();
    }

    public function test_any_other_failure_marks_it_failing_and_writes_nothing(): void
    {
        $connection = $this->connection();
        $this->fed($connection);

        Http::fake(['sandbox.plaid.com/*' => Http::response(['error_code' => 'INSTITUTION_DOWN'], 400)]);
        SyncBankConnection::dispatchSync($connection->id);

        $this->assertSame(ConnectionStatus::Failing, $connection->fresh()->status);
        $this->assertNull($connection->fresh()->cursor);
    }

    public function test_without_keys_a_sync_logs_and_returns_without_calling_plaid(): void
    {
        config(['services.plaid.client_id' => null]);
        Http::fake();
        $connection = $this->connection();

        SyncBankConnection::dispatchSync($connection->id);

        Http::assertNothingSent();
        $this->assertSame(ConnectionStatus::Connected, $connection->fresh()->status);
        $this->assertStringContainsString('PLAID_CLIENT_ID', $connection->fresh()->last_error);
    }

    public function test_the_access_token_is_stored_encrypted_and_never_shown(): void
    {
        $connection = $this->connection();

        $stored = DB::table('bank_connections')->where('id', $connection->id)->value('credentials');
        $this->assertStringNotContainsString('access-sandbox-secret-token', $stored);
        $this->assertSame('access-sandbox-secret-token', $connection->fresh()->credentials);
        $this->assertArrayNotHasKey('credentials', $connection->toArray());

        $this->actingAs(User::factory()->create())->get('/connections')
            ->assertOk()->assertSee('TD')->assertDontSee('access-sandbox-secret-token');
    }

    public function test_linking_keeps_the_token_and_bringing_an_account_in_starts_a_sync(): void
    {
        Queue::fake();
        $entity = Entity::factory()->create();
        Http::fake([
            'sandbox.plaid.com/item/public_token/exchange' => Http::response(['access_token' => 'access-new', 'item_id' => 'item-9']),
            'sandbox.plaid.com/accounts/get' => Http::response(['accounts' => [
                ['account_id' => 'chq', 'name' => 'Chequing', 'mask' => '1234', 'type' => 'depository', 'balances' => ['current' => 10, 'iso_currency_code' => 'CAD']],
            ]]),
        ]);

        $page = Volt::actingAs(User::factory()->create())->test('connections.index')
            ->call('linked', 'public-sandbox-abc', 'Tangerine')
            ->assertHasNoErrors()
            ->assertSee('Chequing ··1234');

        $connection = BankConnection::query()->where('item_id', 'item-9')->sole();
        $this->assertSame('access-new', $connection->credentials);
        Queue::assertNothingPushed();

        $page->set("mapping.{$connection->id}:chq.entity_id", $entity->id)
            ->set("mapping.{$connection->id}:chq.from", '2026-12-10')
            ->call('bringIn', $connection->id, 'chq')
            ->assertHasNoErrors();

        $account = Account::query()->where('feed_account_id', 'chq')->sole();
        $this->assertSame('Chequing 1234', $account->name);
        $this->assertSame(Currency::CAD, $account->currency);
        $this->assertSame('2026-12-10', $account->feed_from->toDateString());
        $this->assertTrue($account->bankConnection->is($connection));
        Queue::assertPushed(SyncBankConnection::class, fn ($job) => $job->connectionId === $connection->id);
    }

    public function test_an_existing_account_in_the_wrong_currency_is_refused(): void
    {
        $connection = $this->connection();
        $connection->update(['feed_accounts' => [['id' => 'chq', 'name' => 'Chequing', 'mask' => null, 'currency' => 'CAD', 'type' => 'depository', 'balance' => 0]]]);
        $usd = Account::factory()->usd()->create();

        Volt::actingAs(User::factory()->create())->test('connections.index')
            ->set("mapping.{$connection->id}:chq.account", (string) $usd->id)
            ->call('bringIn', $connection->id, 'chq')
            ->assertHasErrors("mapping.{$connection->id}:chq.account");

        $this->assertNull($usd->fresh()->bank_connection_id);
    }

    public function test_removing_a_connection_keeps_the_accounts_and_tells_plaid_on_an_encrypted_job(): void
    {
        Queue::fake();
        $connection = $this->connection();
        $account = $this->fed($connection);

        Volt::actingAs(User::factory()->create())->test('connections.index')->call('remove', $connection->id);

        $this->assertModelMissing($connection);
        $this->assertNull($account->fresh()->bank_connection_id);
        Queue::assertPushed(RemovePlaidItem::class, fn ($job) => $job->accessToken === 'access-sandbox-secret-token' && $job instanceof ShouldBeEncrypted);
    }
}
