<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The extra categories a product is also listed under (owner's request,
     * 2026-12-01: "a product can be set to multiple categories").
     *
     * `products.category_id` stays the product's main category - it decides
     * VAT, the breadcrumb, related products and which category a sale is
     * reported under. A row here only makes the product appear on another
     * category's listing, filters, counts and home sections.
     */
    public function up(): void
    {
        Schema::create('category_product', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['product_id', 'category_id']);
            $table->index(['category_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('category_product');
    }
};
