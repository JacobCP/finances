<?php

namespace App\Policies;

use App\Enums\MessageStatus;
use App\Models\Message;
use App\Models\User;

/**
 * Who may do what to a message, in one place.
 *
 * The panel has three separate doors onto delete — the row action, the edit
 * page's header, and any bulk action — and a guard written into one of them
 * covers exactly that one. A first attempt at this put the rule in the table
 * action's visible() closure and left the edit page wide open, which is worse
 * than no guard: the change reads as fixed. Filament asks the policy for every
 * one of those doors automatically, including in resources nobody has
 * generated yet.
 *
 * Reaching the panel at all is already decided by User::canAccessPanel, so the
 * rest of this is deliberately permissive. The one real rule is delete().
 */
class MessagePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Message $message): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Message $message): bool
    {
        return true;
    }

    /**
     * A message on SCHEDULED has a SendMessage job in flight. Delete the row
     * and the job finds no model, deleteWhenMissingModels discards it without
     * a word, and a send nobody cancelled simply never happens. Deleting is a
     * state transition, so it gets guarded like one.
     */
    public function delete(User $user, Message $message): bool
    {
        return $message->status !== MessageStatus::Scheduled;
    }

    public function deleteAny(User $user): bool
    {
        return true;
    }
}
