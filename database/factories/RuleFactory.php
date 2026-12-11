<?php

namespace Database\Factories;

use App\Models\Envelope;
use App\Models\Rule;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Rule> */
class RuleFactory extends Factory
{
    public function definition(): array
    {
        return [
            'match' => fake()->unique()->company(),
            'direction' => 'any',
            'envelope_id' => Envelope::factory(),
        ];
    }
}
