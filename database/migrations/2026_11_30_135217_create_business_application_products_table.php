<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The products a buyer picked on the B2B Request form (owner's request,
     * 2026-11-30): product only, no size or quantity.
     *
     * The name is copied at the time of the request, so it still reads
     * correctly after the product is renamed or deleted; `product_id` then
     * stays as a link while the product exists.
     */
    public function up(): void
    {
        Schema::create('business_application_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('product_name');
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['business_application_id', 'product_id'], 'business_products_application_product_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_application_products');
    }
};
