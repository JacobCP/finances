<?php

namespace Tests\Feature;

use App\Enums\BankProvider;
use App\Enums\ConnectionStatus;
use App\Jobs\SyncBankConnection;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\Entry;
use App\Models\User;
use App\Support\Balances;
use App\Support\Bank\BankSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * SimpleFIN Bridge, the fallback when Plaid refuses (.specs/finances.md):
 * a setup token is claimed once for an access URL, kept encrypted, and a
 * sync lands lines the same way Plaid's do. A token pointing anywhere but
 * the SimpleFIN hosts is refused before anything is called.
 */
class SimpleFinSyncTest extends TestCase
{
    use RefreshDatabase;

    private const ACCESS = 'https://user:p%40ss@beta-bridge.simplefin.org/simplefin';

    private function accounts(): array
    {
        return ['errors' => [], 'accounts' => [[
            'org' => ['name' => 'Chase'],
            'id' => 'ACT-1',
            'name' => 'Checking',
            'currency' => 'USD',
            'balance' => '1500.25',
            'transactions' => [
                ['id' => 'TX-1', 'posted' => 1765200000, 'amount' => '-42.10', 'description' => 'SHELL OIL'],
                ['id' => 'TX-2', 'posted' => 0, 'amount' => '-5.00', 'description' => 'PENDING', 'pending' => true],
            ],
        ]]];
    }

    public function test_a_setup_token_is_claimed_once_and_kept_encrypted(): void
    {
        Http::fake([
            'beta-bridge.simplefin.org/simplefin/claim/*' => Http::response(self::ACCESS),
            'beta-bridge.simplefin.org/simplefin/accounts*' => Http::response($this->accounts()),
        ]);

        Volt::actingAs(User::factory()->create())->test('connections.index')
            ->set('setup_token', base64_encode('https://beta-bridge.simplefin.org/simplefin/claim/abc'))
            ->call('addSimpleFin')
            ->assertHasNoErrors()
            ->assertSee('Chase Checking');

        $connection = BankConnection::query()->sole();
        $this->assertSame(BankProvider::SimpleFin, $connection->provider);
        $this->assertSame(self::ACCESS, $connection->credentials);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/claim/abc'));
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/simplefin/accounts')
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('user:p@ss')));
    }

    public function test_a_token_for_another_host_is_refused_without_calling_it(): void
    {
        Http::fake();

        Volt::actingAs(User::factory()->create())->test('connections.index')
            ->set('setup_token', base64_encode('https://evil.example.com/claim/abc'))
            ->call('addSimpleFin')
            ->assertHasErrors('setup_token');

        Http::assertNothingSent();
        $this->assertSame(0, BankConnection::query()->count());
    }

    public function test_a_sync_lands_posted_lines_once_and_keeps_the_balance(): void
    {
        Http::fake(['beta-bridge.simplefin.org/*' => Http::response($this->accounts())]);
        $connection = BankConnection::create(['provider' => BankProvider::SimpleFin, 'institution' => 'SimpleFIN Bridge', 'credentials' => self::ACCESS]);
        $account = Account::factory()->usd()->create(['bank_connection_id' => $connection->id, 'feed_account_id' => 'ACT-1', 'feed_from' => '2025-01-01']);

        SyncBankConnection::dispatchSync($connection->id);
        SyncBankConnection::dispatchSync($connection->id);

        $this->assertSame(1, Entry::query()->count());
        $this->assertSame('SHELL OIL', Entry::query()->sole()->payee);
        $this->assertSame(-4210, Balances::account($account));
        $this->assertTrue(Entry::query()->waiting()->exists());
        $this->assertSame(150025, $account->balanceChecks()->sole()->amount);
        $this->assertSame(ConnectionStatus::Connected, $connection->fresh()->status);
    }

    public function test_an_account_tied_later_gets_its_history_from_its_take_from_day(): void
    {
        Http::fake(['beta-bridge.simplefin.org/*' => Http::response($this->accounts())]);
        $connection = BankConnection::create(['provider' => BankProvider::SimpleFin, 'institution' => 'SimpleFIN Bridge', 'credentials' => self::ACCESS, 'last_synced_at' => now(), 'feed_accounts' => [['id' => 'ACT-1', 'name' => 'Chase Checking', 'mask' => null, 'currency' => 'USD', 'type' => null, 'balance' => 0]]]);
        $account = Account::factory()->usd()->create();
        $from = now(config('finances.timezone'))->subDays(60)->toDateString();

        Queue::fake();
        Volt::actingAs(User::factory()->create())->test('connections.index')
            ->set("mapping.{$connection->id}:ACT-1.account", (string) $account->id)
            ->set("mapping.{$connection->id}:ACT-1.from", $from)
            ->call('bringIn', $connection->id, 'ACT-1')
            ->assertHasNoErrors();

        (new SyncBankConnection($connection->id))->handle(app(BankSync::class));

        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'start-date='.Carbon::parse($from)->getTimestamp()));
    }

    public function test_a_disabled_access_url_marks_the_connection_expired(): void
    {
        Http::fake(['beta-bridge.simplefin.org/*' => Http::response('Forbidden', 403)]);
        $connection = BankConnection::create(['provider' => BankProvider::SimpleFin, 'institution' => 'SimpleFIN Bridge', 'credentials' => self::ACCESS]);

        SyncBankConnection::dispatchSync($connection->id);

        $this->assertSame(ConnectionStatus::Expired, $connection->fresh()->status);
    }
}
