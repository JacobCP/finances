<?php

namespace Database\Factories;

use App\Enums\Standing;
use App\Models\Envelope;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Envelope> */
class EnvelopeFactory extends Factory
{
    public function definition(): array
    {
        return ['name' => fake()->unique()->words(2, true), 'standing' => Standing::Confirmed];
    }
}
