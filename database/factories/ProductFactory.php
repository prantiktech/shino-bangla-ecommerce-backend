<?php

namespace Database\Factories;

use App\Enums\ProductStatus;
use App\Models\Category;
use App\Models\OptionType;
use App\Models\Product;
use App\Models\ProductOptionValue;
use App\Models\ProductVariant;
use App\Services\Catalog\ProductSummaryRefresher;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Products come with one default variant, as every real product has at least
 * one. Use `withVariants()` for a product sold in several sizes.
 *
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    /**
     * @return array<model-property<Product>, mixed>
     */
    public function definition(): array
    {
        $name = ucfirst(fake()->word().' '.fake()->word().' '.fake()->word());

        return [
            'name' => $name,
            'slug' => Str::slug($name).'-'.fake()->unique()->numberBetween(1, 999_999),
            'category_id' => Category::factory(),
            'short_description' => fake()->sentence(),
            'status' => ProductStatus::Active,
            'published_at' => now(),
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (Product $product): void {
            if (! $product->variants()->exists()) {
                ProductVariant::factory()->for($product)->create(['is_default' => true]);
            }

            app(ProductSummaryRefresher::class)->refresh($product);
        });
    }

    public function draft(): static
    {
        return $this->state(['status' => ProductStatus::Draft, 'published_at' => null]);
    }

    public function hidden(): static
    {
        return $this->state(['status' => ProductStatus::Hidden]);
    }

    /**
     * Several variants instead of the single default one.
     */
    public function withVariants(int $count): static
    {
        return $this->afterCreating(function (Product $product) use ($count): void {
            // configure() has already given it a default variant; replace it.
            $product->variants()->forceDelete();

            // Several variants means the product is sold in sizes, so it needs
            // the option and values that go with them, as the rules require.
            $option = $product->option()->create([
                'option_type_id' => OptionType::query()->firstOrCreate(['name' => 'Size'])->id,
            ]);

            ProductVariant::factory()->count($count)->for($product)->sequence(
                static fn ($sequence): array => ['position' => $sequence->index, 'is_default' => $sequence->index === 0],
            )->create()->each(function (ProductVariant $variant, int $index) use ($option): void {
                $value = $option->values()->create([
                    'option_type_id' => $option->option_type_id,
                    'value' => (string) ($index + 1),
                    'unit' => 'kg',
                    'normalized' => ProductOptionValue::normalize((string) ($index + 1), 'kg'),
                    'position' => $index,
                ]);

                $variant->optionValues()->attach($value->id);
            });

            app(ProductSummaryRefresher::class)->refresh($product);
        });
    }
}
