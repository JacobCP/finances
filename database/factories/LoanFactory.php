<?php

namespace Database\Factories;

use App\Enums\Currency;
use App\Enums\LoanDirection;
use App\Enums\Standing;
use App\Models\Envelope;
use App\Models\Loan;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Loan> */
class LoanFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'direction' => LoanDirection::Given,
            'currency' => Currency::CAD,
            'envelope_id' => Envelope::factory(),
            'standing' => Standing::Confirmed,
        ];
    }

    public function taken(): static
    {
        return $this->state(['direction' => LoanDirection::Taken]);
    }
}
