<?php

namespace Database\Seeders;

use App\Models\Message;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * One account you can log in with straight away, and enough rows to see
     * what a populated screen looks like. Development only — never run this
     * against production.
     */
    public function run(): void
    {
        $user = User::factory()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'is_admin' => true,
        ]);

        Message::factory()->for($user)->create([
            'recipient' => '+15550101',
            'body' => 'Your shift starts at 09:00 on Thursday.',
        ]);

        Message::factory()->for($user)->sent()->create([
            'recipient' => '+15550102',
            'body' => 'Thanks — your invoice for August is attached.',
        ]);

        Message::factory()->for($user)->failed('Unreachable number.')->create([
            'recipient' => '+15550103',
            'body' => 'Reminder: the depot closes at 17:00 today.',
        ]);
    }
}
