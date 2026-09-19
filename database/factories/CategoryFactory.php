<?php

namespace Database\Factories;

use App\Models\Category;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Category>
 */
class CategoryFactory extends Factory
{
    /**
     * A top-level category. Pass `parent_id` to nest one.
     *
     * @return array<model-property<Category>, mixed>
     */
    public function definition(): array
    {
        $name = ucfirst(fake()->word().' '.fake()->word());

        return [
            'name' => $name,
            'slug' => Str::slug($name).'-'.fake()->unique()->numberBetween(1, 999_999),
            'is_active' => true,
        ];
    }
}
