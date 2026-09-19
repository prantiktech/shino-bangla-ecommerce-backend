<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Variants: the things actually priced, stocked and sold.
     *
     * Every product has at least one. A product sold in one form (a single
     * bolt size) has exactly one, marked default, with no option value. A
     * product sold in sizes has one per size.
     *
     * A product offers one option (Size, Weight...) whose values carry a unit
     * ("5" + "kg"). Variants link to option values through a pivot rather than
     * a column, so a second option could be added later without reshaping this
     * table - but only one is offered through the API.
     *
     * Money is in poisha. `discount_price`, when set, is what the shopper pays.
     */
    public function up(): void
    {
        Schema::create('product_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('option_type_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['product_id', 'option_type_id']);
        });

        Schema::create('product_option_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_option_id')->constrained()->cascadeOnDelete();
            $table->foreignId('option_type_id')->constrained()->restrictOnDelete();
            $table->string('value', 64);
            $table->string('unit', 16)->nullable();
            // Lower-cased value and unit with spaces removed ("5kg"): what the
            // storefront filters on, so "5 KG" and "5kg" are the same choice.
            $table->string('normalized', 96);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['product_option_id', 'normalized']);
            $table->index(['option_type_id', 'normalized']);
        });

        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('sku', 64);
            $table->boolean('is_default')->default(false);
            $table->unsignedBigInteger('price');
            $table->unsignedBigInteger('discount_price')->nullable();
            $table->unsignedBigInteger('cost_price')->nullable();
            $table->integer('stock')->default(0);
            $table->unsignedInteger('low_stock_threshold')->nullable();
            $table->unsignedInteger('min_order_qty')->default(1);
            $table->unsignedInteger('max_order_qty')->nullable();
            $table->unsignedInteger('weight_grams')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->string('live_sku', 64)->nullable()->virtualAs('case when deleted_at is null then sku end')->unique();
            $table->index(['product_id', 'position']);
            $table->index('stock');
        });

        Schema::create('variant_option_values', function (Blueprint $table) {
            $table->foreignId('product_variant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_option_value_id')->constrained()->cascadeOnDelete();

            $table->primary(['product_variant_id', 'product_option_value_id']);
            $table->index('product_option_value_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('variant_option_values');
        Schema::dropIfExists('product_variants');
        Schema::dropIfExists('product_option_values');
        Schema::dropIfExists('product_options');
    }
};
