<?php

namespace Database\Factories;

use App\Enums\CategoryKind;
use App\Models\Category;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Category> */
class CategoryFactory extends Factory
{
    public function definition(): array
    {
        return ['name' => fake()->unique()->word(), 'kind' => CategoryKind::Expense];
    }

    public function income(): static
    {
        return $this->state(['kind' => CategoryKind::Income]);
    }
}
