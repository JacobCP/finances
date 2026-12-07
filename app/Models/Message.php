<?php

namespace App\Models;

use App\Enums\MessageStatus;
use Database\Factories\MessageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Message extends Model
{
    /** @use HasFactory<MessageFactory> */
    use HasFactory;

    /**
     * What a request is allowed to set, and nothing else.
     *
     * status, failure_reason and sent_at belong to App\Jobs\SendMessage. They
     * are left out on purpose: mass assignment is the widest door into a model,
     * and a state machine with a wide door is not a state machine. The job
     * writes them by assigning the properties directly, which is the narrow
     * door and reads as deliberate at the call site.
     *
     * This is the same rule AGENTS.md states for the Filament panel, enforced
     * where it cannot be forgotten rather than described where it can.
     */
    protected $fillable = [
        'recipient',
        'body',
    ];

    protected function casts(): array
    {
        return [
            'status' => MessageStatus::class,
            'sent_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
