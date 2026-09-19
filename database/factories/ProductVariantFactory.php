<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductVariant>
 */
class ProductVariantFactory extends Factory
{
    /**
     * Prices in poisha.
     *
     * @return array<model-property<ProductVariant>, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'sku' => strtoupper(fake()->unique()->bothify('SKU-####-????')),
            'is_default' => false,
            'price' => fake()->numberBetween(100, 50_000) * 100,
            'discount_price' => null,
            'cost_price' => null,
            'stock' => fake()->numberBetween(0, 200),
            'min_order_qty' => 1,
            'is_active' => true,
            'position' => 0,
        ];
    }
}
