<?php

namespace Database\Factories;

use App\Enums\MessageStatus;
use App\Models\Message;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Message>
 */
class MessageFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'recipient' => '+1555'.fake()->numerify('#######'),
            'body' => fake()->sentence(),
            'status' => MessageStatus::Queued,
        ];
    }

    public function sent(): static
    {
        return $this->state(fn () => [
            'status' => MessageStatus::Sent,
            'sent_at' => now(),
        ]);
    }

    public function failed(string $reason = 'Carrier rejected the message.'): static
    {
        return $this->state(fn () => [
            'status' => MessageStatus::Failed,
            'failure_reason' => $reason,
        ]);
    }
}
