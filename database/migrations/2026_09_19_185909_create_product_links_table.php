<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hand-picked links from one product to others: related products,
     * cross-sells ("you may also need") and upsells ("consider instead").
     */
    public function up(): void
    {
        Schema::create('product_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('linked_product_id')->constrained('products')->cascadeOnDelete();
            $table->string('type', 16);
            $table->unsignedSmallInteger('position')->default(0);

            $table->unique(['product_id', 'type', 'linked_product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_links');
    }
};
