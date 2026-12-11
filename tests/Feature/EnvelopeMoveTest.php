<?php

namespace Tests\Feature;

use App\Enums\Currency;
use App\Enums\EntryKind;
use App\Models\Account;
use App\Models\Entry;
use App\Models\Envelope;
use App\Models\Posting;
use App\Models\User;
use App\Support\Balances;
use App\Support\Ledger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Livewire\Livewire;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * .specs/finances.md, Envelope moves: a transfer between envelopes is one
 * entry with two sides. It changes no account, so the balance check holds.
 */
class EnvelopeMoveTest extends TestCase
{
    use RefreshDatabase;

    private Account $chequing;

    private Envelope $month;

    private Envelope $savings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chequing = Account::factory()->create(['name' => 'TD Chequing']);
        $this->month = Envelope::factory()->create(['name' => 'Month Money']);
        $this->savings = Envelope::factory()->create(['name' => 'Savings']);
        Ledger::recordTransaction($this->chequing, Carbon::parse('2026-12-01'), 'Pay', 300000, [['envelope_id' => $this->savings->id, 'amount' => 300000]]);
    }

    public function test_a_move_is_one_entry_with_two_sides_and_leaves_the_accounts_alone(): void
    {
        $move = Ledger::recordMove($this->savings, $this->month, Currency::CAD, 45000, Carbon::parse('2026-12-03'), 'December rent');

        $this->assertSame(EntryKind::Move, $move->kind);
        $this->assertCount(2, $move->postings()->get());
        $this->assertSame(0, $move->accountPostings()->count());
        $this->assertSame(255000, Balances::envelope($this->savings->id, Currency::CAD));
        $this->assertSame(45000, Balances::envelope($this->month->id, Currency::CAD));
        $this->assertSame(300000, Balances::account($this->chequing));
        $this->assertTrue(Balances::check()['CAD']['balanced']);
        $this->assertSame(0, Entry::query()->waiting()->count());
        $this->assertSame(0, Posting::query()->income()->where('entry_id', $move->id)->count());
    }

    public function test_a_move_may_leave_an_envelope_negative(): void
    {
        Ledger::recordMove($this->month, $this->savings, Currency::USD, 1000, now());

        $this->assertSame(-1000, Balances::envelope($this->month->id, Currency::USD));
        $this->assertTrue(Balances::check()['USD']['balanced']);
    }

    public function test_editing_and_deleting_a_move(): void
    {
        $move = Ledger::recordMove($this->savings, $this->month, Currency::CAD, 45000, now());

        Ledger::updateMove($move, $this->month, $this->savings, Currency::USD, 2000, now(), null, 'Back again');
        $read = Ledger::readMove($move->fresh());
        $this->assertTrue($read['from']->is($this->month));
        $this->assertSame(Currency::USD, $read['currency']);
        $this->assertSame(2000, $read['amount']);
        $this->assertSame(0, Balances::envelope($this->month->id, Currency::CAD));

        Ledger::deleteBetweenEnvelopes($move);
        $this->assertSame(0, Balances::envelope($this->month->id, Currency::USD));
        $this->assertSame(300000, Balances::envelope($this->savings->id, Currency::CAD));
    }

    public function test_a_move_to_itself_or_of_nothing_is_refused(): void
    {
        foreach ([[$this->month, $this->month, 100], [$this->month, $this->savings, 0], [$this->month, $this->savings, -5]] as [$from, $to, $amount]) {
            try {
                Ledger::recordMove($from, $to, Currency::CAD, $amount, now());
                $this->fail('a bad move was made');
            } catch (InvalidArgumentException) {
                $this->assertSame(0, Entry::query()->where('kind', EntryKind::Move)->count());
            }
        }

        $this->expectException(InvalidArgumentException::class);
        Ledger::deleteBetweenEnvelopes(Entry::query()->where('kind', EntryKind::Transaction)->first());
    }

    public function test_the_page_records_a_move_and_stays_ready_for_the_next(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('moves.create', ['from' => $this->savings->id, 'to' => $this->month->id, 'amount' => '-120']))
            ->assertOk()
            ->assertSee('Move between envelopes');

        Livewire::withQueryParams(['from' => $this->savings->id, 'to' => $this->month->id, 'amount' => '-120'])->actingAs($user)
            ->test('moves.edit')
            ->assertSet('from_envelope_id', $this->savings->id)
            ->assertSet('amount', '120.00')
            ->set('description', 'Groceries top-up')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Moved 120.00 CAD from Savings to Month Money.')
            ->assertSet('amount', '')
            ->assertSet('to_envelope_id', $this->month->id);

        $move = Entry::query()->where('kind', EntryKind::Move)->sole();
        $this->assertSame('Groceries top-up', $move->payee);
        $this->assertSame(12000, Balances::envelope($this->month->id, Currency::CAD));

        $this->actingAs($user)->get(route('moves.show', $move))->assertOk()->assertSee('Groceries top-up');
        $this->actingAs($user)->get(route('moves.create'))->assertSee('Savings → Month Money');
        $this->actingAs($user)->get(route('envelopes.show', $this->month))->assertSee(route('moves.show', $move));
        $this->actingAs($user)->get(route('transactions.show', $move))->assertRedirect(route('moves.show', $move));

        Volt::actingAs($user)->test('moves.edit', ['entry' => $move])
            ->set('amount', '80')
            ->call('save')
            ->assertSee('Saved.')
            ->call('delete')
            ->assertRedirect(route('moves.create'));
        $this->assertSame(0, Entry::query()->where('kind', EntryKind::Move)->count());
    }

    public function test_the_page_says_how_to_fix_a_bad_move(): void
    {
        Volt::actingAs(User::factory()->create())->test('moves.edit')
            ->set('from_envelope_id', $this->month->id)
            ->set('to_envelope_id', $this->month->id)
            ->set('amount', 'lots')
            ->call('save')
            ->assertHasErrors(['from_envelope_id' => 'different', 'amount'])
            ->assertSee('Pick two different envelopes.')
            ->assertSee('Type the amount to move');
    }

    public function test_a_mangled_link_still_opens_the_form_and_a_deleted_move_says_so(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get('/moves/new?from=abc&to[]=1&currency[]=x&amount=lots')->assertOk();
        Livewire::withQueryParams(['from' => 'abc', 'currency' => 'EUR'])->actingAs($user)->test('moves.edit')
            ->assertSet('from_envelope_id', null)
            ->assertSet('currency', 'CAD');

        $move = Ledger::recordMove($this->savings, $this->month, Currency::CAD, 100, now());
        Ledger::deleteBetweenEnvelopes(Entry::find($move->id));
        try {
            Ledger::updateMove($move, $this->savings, $this->month, Currency::CAD, 200, now());
            $this->fail('a deleted move was saved');
        } catch (InvalidArgumentException $error) {
            $this->assertSame('This move was deleted meanwhile. Start a new one.', $error->getMessage());
        }
        $this->assertSame(0, Posting::query()->where('entry_id', $move->id)->count());
    }

    public function test_the_key_hints_open_both_pages_and_a_guest_is_sent_to_sign_in(): void
    {
        $this->actingAs(User::factory()->create())->get(route('envelopes'))
            ->assertSee(route('moves.create'))
            ->assertSee(route('exchanges.create'));

        auth()->logout();
        $this->get(route('moves.create'))->assertRedirect(route('login'));
        $this->get(route('exchanges.create'))->assertRedirect(route('login'));
    }
}
