<?php

namespace Database\Factories;

use App\Models\OptionType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OptionType>
 */
class OptionTypeFactory extends Factory
{
    /**
     * @return array<model-property<OptionType>, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => ucfirst(fake()->unique()->word()),
        ];
    }
}
