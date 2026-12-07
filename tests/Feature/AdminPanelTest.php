<?php

namespace Tests\Feature;

use App\Enums\MessageStatus;
use App\Filament\Resources\Messages\Pages\EditMessage;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AdminPanelTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $this->get('/admin')->assertRedirect('/login');
    }

    public function test_a_signed_in_user_without_the_admin_flag_is_refused(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]))
            ->get('/admin')
            ->assertForbidden();
    }

    public function test_an_admin_can_open_the_panel(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->get('/admin')
            ->assertOk();
    }

    /**
     * The panel has three doors onto delete — the row action, the edit page's
     * header, and any bulk action — and the first attempt at this guarded one
     * of them, which reads as fixed and is not. MessagePolicy answers for all
     * three, so this asserts through the door that was missed.
     */
    public function test_a_message_on_its_way_cannot_be_deleted_from_the_panel(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        $inFlight = Message::factory()->create(['status' => MessageStatus::Scheduled]);
        $waiting = Message::factory()->create(['status' => MessageStatus::Queued]);

        Livewire::test(EditMessage::class, ['record' => $inFlight->getKey()])
            ->assertActionHidden('delete');

        Livewire::test(EditMessage::class, ['record' => $waiting->getKey()])
            ->assertActionVisible('delete')
            ->callAction('delete');

        $this->assertTrue(Message::whereKey($inFlight->id)->exists());
        $this->assertFalse(Message::whereKey($waiting->id)->exists());
    }
}
