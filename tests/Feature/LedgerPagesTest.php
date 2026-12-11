<?php

namespace Tests\Feature;

use App\Enums\Currency;
use App\Models\Account;
use App\Models\Attachment;
use App\Models\Category;
use App\Models\Entity;
use App\Models\Entry;
use App\Models\Envelope;
use App\Models\Tag;
use App\Models\User;
use App\Support\Balances;
use App\Support\Ledger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * The pages of part 1: accounts, envelopes, transactions, categories, files
 * and the accounts rail.
 */
class LedgerPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_page_of_part_one_opens(): void
    {
        $account = Account::factory()->create();
        $envelope = Envelope::factory()->create();
        $entry = Ledger::recordTransaction($account, Carbon::parse('2026-12-01'), 'Kroger', -8420, [
            ['envelope_id' => $envelope->id, 'amount' => -8420],
        ]);
        $opening = Ledger::setOpening($account, Currency::CAD, 1000, Carbon::parse('2026-11-01'));

        $this->actingAs(User::factory()->create());

        foreach (['/accounts', "/accounts/{$account->id}", '/envelopes', "/envelopes/{$envelope->id}", '/transactions', '/transactions/new', "/transactions/{$entry->id}", "/transactions/{$opening->id}", '/categories'] as $path) {
            $this->get($path)->assertOk();
        }

        $this->get("/transactions/{$opening->id}")->assertSee('An opening balance is never income.');
    }

    public function test_an_entity_then_an_account_with_an_opening_balance_can_be_added(): void
    {
        $user = User::factory()->create();

        Volt::actingAs($user)
            ->test('accounts.index')
            ->set('entity_name', 'Personal')
            ->set('entity_kind', 'personal')
            ->call('addEntity')
            ->assertHasNoErrors()
            ->set('name', 'TD Chequing')
            ->set('currency', 'CAD')
            ->set('opening', '9,184.22')
            ->set('opening_date', '2026-12-01')
            ->call('addAccount')
            ->assertHasNoErrors()
            ->assertDispatched('ledger-changed');

        $account = Account::sole();
        $this->assertTrue($account->entity->is(Entity::sole()));
        $this->assertSame(918422, Balances::account($account));
        $this->assertSame(918422, Balances::check()['CAD']['toPlace']);

        $this->actingAs($user)->get('/dashboard')
            ->assertSee('TD Chequing')
            ->assertSee('9,184.22')
            ->assertDontSee('No accounts yet.');
    }

    public function test_a_bad_amount_says_how_to_type_it(): void
    {
        Entity::factory()->create();

        Volt::actingAs(User::factory()->create())
            ->test('accounts.index')
            ->set('name', 'TD Chequing')
            ->set('opening', '12.345')
            ->call('addAccount')
            ->assertHasErrors('opening')
            ->assertSee('Type the opening balance as an amount, such as 1,250.00 or -80.');
    }

    public function test_an_envelope_is_added_with_opening_cash_in_each_currency(): void
    {
        Volt::actingAs(User::factory()->create())
            ->test('envelopes.index')
            ->set('name', 'Month Money')
            ->set('opening_cad', '4,812.40')
            ->set('opening_usd', '1206.75')
            ->call('add')
            ->assertHasNoErrors();

        $envelope = Envelope::sole();
        $this->assertSame(481240, Balances::envelope($envelope->id, Currency::CAD));
        $this->assertSame(120675, Balances::envelope($envelope->id, Currency::USD));
    }

    public function test_an_account_or_envelope_with_history_cannot_be_deleted(): void
    {
        $account = Account::factory()->create();
        $envelope = Envelope::factory()->create();
        Ledger::recordTransaction($account, Carbon::parse('2026-12-01'), 'Kroger', -100, [['envelope_id' => $envelope->id, 'amount' => -100]]);

        $user = User::factory()->create();
        Volt::actingAs($user)->test('accounts.show', ['account' => $account])->call('delete')->assertHasErrors('delete');
        Volt::actingAs($user)->test('envelopes.show', ['envelope' => $envelope])->call('delete')->assertHasErrors('delete');

        $this->assertTrue($account->fresh()?->exists ?? false);
        $this->assertTrue($envelope->fresh()?->exists ?? false);

        $empty = Account::factory()->create();
        Ledger::setOpening($empty, Currency::CAD, 500, Carbon::parse('2026-12-01'));
        Volt::actingAs($user)->test('accounts.show', ['account' => $empty])->call('delete')->assertRedirect(route('accounts'));
        $this->assertNull($empty->fresh());
    }

    public function test_a_subcategory_takes_its_parents_kind_and_a_used_category_stays(): void
    {
        $user = User::factory()->create();
        $food = Category::factory()->create(['name' => 'Food']);

        Volt::actingAs($user)
            ->test('categories.index')
            ->set('name', 'Groceries')
            ->set('parent_id', $food->id)
            ->set('kind', 'income')
            ->call('addCategory')
            ->assertHasNoErrors();

        $groceries = Category::where('name', 'Groceries')->sole();
        $this->assertSame('expense', $groceries->kind->value);
        $this->assertSame('Food: Groceries', $groceries->fullName());

        $account = Account::factory()->create();
        $envelope = Envelope::factory()->create();
        Ledger::recordTransaction($account, Carbon::parse('2026-12-01'), 'Kroger', -100, [
            ['envelope_id' => $envelope->id, 'amount' => -100, 'category_id' => $groceries->id],
        ]);

        Volt::actingAs($user)->test('categories.index')->call('deleteCategory', $food->id)->assertHasErrors('category-'.$food->id);
        $this->assertSame(2, Category::count());
    }

    public function test_a_file_links_to_a_transaction_and_only_a_signed_in_user_can_open_it(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $account = Account::factory()->create();
        $entry = Ledger::recordTransaction($account, Carbon::parse('2026-12-01'), 'Kroger', -100);

        Volt::actingAs($user)
            ->test('transactions.edit', ['entry' => $entry])
            ->set('upload', UploadedFile::fake()->create('receipt.pdf', 120, 'application/pdf'))
            ->assertHasNoErrors();

        $attachment = Attachment::sole();
        $this->assertSame('receipt.pdf', $attachment->name);
        Storage::disk('local')->assertExists($attachment->path);

        auth()->logout();
        $this->get(route('attachments.show', $attachment))->assertRedirect('/login');

        $this->actingAs($user)->get(route('attachments.show', $attachment))
            ->assertOk()
            ->assertDownload('receipt.pdf');

        // Deleting the transaction takes its files with it.
        Volt::actingAs($user)->test('transactions.edit', ['entry' => $entry])->call('delete');
        $this->assertSame(0, Entry::count());
        Storage::disk('local')->assertMissing($attachment->path);
    }

    public function test_a_file_of_the_wrong_kind_is_refused_with_what_to_link(): void
    {
        Storage::fake('local');
        $entry = Ledger::recordTransaction(Account::factory()->create(), Carbon::parse('2026-12-01'), 'Kroger', -100);

        Volt::actingAs(User::factory()->create())
            ->test('transactions.edit', ['entry' => $entry])
            ->set('upload', UploadedFile::fake()->create('run.exe', 10, 'application/x-msdownload'))
            ->assertHasErrors('upload')
            ->assertSee('Link a PDF, a picture, or an office or bank file.');

        $this->assertSame(0, Attachment::count());
    }

    public function test_transactions_filter_by_entity_and_search(): void
    {
        $mine = Account::factory()->create(['name' => 'TD Chequing']);
        $business = Account::factory()->create(['name' => 'TD Business']);
        Ledger::recordTransaction($mine, Carbon::parse('2026-12-01'), 'Kroger', -100);
        Ledger::recordTransaction($business, Carbon::parse('2026-12-01'), 'Staples', -100);

        Volt::actingAs(User::factory()->create())
            ->test('transactions.index')
            ->assertSee('Kroger')->assertSee('Staples')
            ->set('entity', (string) $business->entity_id)
            ->assertDontSee('Kroger')->assertSee('Staples')
            ->set('entity', '')
            ->set('search', 'krog')
            ->assertSee('Kroger')->assertDontSee('Staples');
    }

    public function test_saving_an_envelope_keeps_each_openings_date_and_entry(): void
    {
        $envelope = Envelope::factory()->create();
        $cad = Ledger::setOpening($envelope, Currency::CAD, 100000, Carbon::parse('2026-01-01'));
        Ledger::setOpening($envelope, Currency::USD, 50000, Carbon::parse('2026-06-01'));

        Volt::actingAs(User::factory()->create())
            ->test('envelopes.show', ['envelope' => $envelope])
            ->set('name', 'Renamed')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(0, Balances::envelope($envelope->id, Currency::USD, Carbon::parse('2026-03-01')));
        $this->assertSame(50000, Balances::envelope($envelope->id, Currency::USD, Carbon::parse('2026-06-01')));
        // Changed in place: same entry, same id.
        $this->assertTrue(Ledger::opening($envelope, Currency::CAD)->is($cad));
    }

    public function test_a_zero_amount_and_a_tag_in_use_are_refused(): void
    {
        $account = Account::factory()->create();
        Volt::actingAs(User::factory()->create())
            ->test('transactions.edit')
            ->set('account_id', $account->id)
            ->set('amount', '0')
            ->call('save')
            ->assertHasErrors('amount');
        $this->assertSame(0, Entry::count());

        $envelope = Envelope::factory()->create();
        $tag = Tag::factory()->create(['name' => 'Pesach']);
        Ledger::recordTransaction($account, Carbon::parse('2026-12-01'), 'Kroger', -100, [['envelope_id' => $envelope->id, 'amount' => -100, 'tags' => [$tag->id]]]);

        Volt::actingAs(User::factory()->create())
            ->test('categories.index')
            ->call('deleteTag', $tag->id)
            ->assertSee('Pesach is on 1 split. Take it off them first.');
        $this->assertNotNull($tag->fresh());
    }
}
