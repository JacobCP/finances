<?php

namespace Database\Factories;

use App\Enums\EntityKind;
use App\Models\Entity;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Entity> */
class EntityFactory extends Factory
{
    public function definition(): array
    {
        return ['name' => fake()->unique()->company(), 'kind' => EntityKind::Business];
    }
}
