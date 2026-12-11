<?php

namespace Database\Factories;

use App\Enums\AccountKind;
use App\Enums\Currency;
use App\Enums\Standing;
use App\Models\Account;
use App\Models\Entity;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Account> */
class AccountFactory extends Factory
{
    public function definition(): array
    {
        return [
            'entity_id' => Entity::factory(),
            'name' => fake()->unique()->words(2, true),
            'kind' => AccountKind::Bank,
            'currency' => Currency::CAD,
            'standing' => Standing::Confirmed,
        ];
    }

    public function usd(): static
    {
        return $this->state(['currency' => Currency::USD]);
    }
}
