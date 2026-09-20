<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Orders, their lines, and how each order got to where it is.
     *
     * An order is a record of what was agreed, so it copies everything it
     * needs rather than pointing at it: the product name and price as they
     * were, the VAT rate that applied, the address it goes to. Editing a
     * product or moving house later never rewrites a past order.
     *
     * `user_id` is null for a guest order placed through Buy Now; the phone
     * number is what identifies the buyer, and is how the order is later
     * attached to an account that proves it owns that number.
     *
     * Money is in poisha, VAT rates in basis points.
     */
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('number', 24)->unique();

            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('is_guest')->default(false);
            $table->string('account_type', 32)->default('retail');
            $table->foreignId('customer_group_id')->nullable()->constrained()->nullOnDelete();
            $table->string('customer_group_name', 64)->nullable();

            $table->string('contact_name');
            $table->string('contact_phone', 16);
            $table->string('contact_email')->nullable();

            $table->string('status', 24)->default('pending');
            $table->string('payment_status', 24)->default('unpaid');
            $table->string('payment_method', 24);
            $table->string('source', 16)->default('cart');

            $table->json('shipping_address');
            $table->json('billing_address')->nullable();
            $table->foreignId('shipping_zone_id')->nullable()->constrained()->nullOnDelete();
            $table->string('shipping_zone_name')->nullable();
            $table->unsignedSmallInteger('delivery_days_min')->nullable();
            $table->unsignedSmallInteger('delivery_days_max')->nullable();

            $table->unsignedBigInteger('subtotal');
            $table->unsignedBigInteger('discount_total')->default(0);
            $table->string('coupon_code', 32)->nullable();
            $table->unsignedBigInteger('vat_total')->default(0);
            $table->unsignedBigInteger('shipping_total')->default(0);
            $table->unsignedBigInteger('shipping_vat')->default(0);
            $table->unsignedBigInteger('grand_total');
            $table->string('currency', 3)->default('BDT');
            $table->unsignedInteger('weight_grams')->default(0);

            $table->string('customer_note', 1000)->nullable();
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->timestamp('payment_expires_at')->nullable();
            $table->timestamp('stock_released_at')->nullable();
            $table->timestamp('placed_at');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('ip_hash', 64)->nullable();
            $table->timestamps();

            $table->index(['status', 'placed_at']);
            $table->index(['user_id', 'placed_at']);
            $table->index(['contact_phone', 'number']);
            $table->index(['payment_status', 'payment_expires_at']);
            $table->index('placed_at');
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained()->nullOnDelete();

            $table->string('product_name');
            $table->string('variant_label', 64)->nullable();
            $table->string('sku', 64);
            $table->string('image_url', 2048)->nullable();

            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('unit_price');
            $table->unsignedBigInteger('compare_at')->nullable();
            $table->unsignedBigInteger('unit_cost')->nullable();
            $table->string('price_source', 16)->default('base');
            $table->unsignedBigInteger('discount_amount')->default(0);
            $table->unsignedSmallInteger('vat_rate_bp')->default(0);
            $table->unsignedBigInteger('vat_amount')->default(0);
            $table->unsignedBigInteger('line_total');

            $table->index('order_id');
            $table->index('product_id');
            $table->index('product_variant_id');
        });

        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24);
            $table->string('note', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['order_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_status_histories');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
    }
};
