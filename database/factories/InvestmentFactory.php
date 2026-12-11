<?php

namespace Database\Factories;

use App\Enums\Currency;
use App\Enums\Standing;
use App\Models\Envelope;
use App\Models\Investment;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Investment> */
class InvestmentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->words(2, true),
            'envelope_id' => Envelope::factory(),
            'currency' => Currency::CAD,
            'standing' => Standing::Confirmed,
        ];
    }
}
