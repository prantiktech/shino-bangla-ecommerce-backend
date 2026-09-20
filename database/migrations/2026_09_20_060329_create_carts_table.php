<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Shopping carts, for signed-in customers and for visitors who have not
     * signed in yet.
     *
     * A guest cart is identified by a token the API issues once and the
     * frontend keeps; only its hash is stored, so a leaked database does not
     * hand out other people's carts. When the visitor signs in, the guest
     * cart is merged into their own and marked `merged`.
     *
     * `price_at_add` remembers what a line cost when it went in, so the cart
     * can say "the price has changed" rather than quietly charging more.
     */
    public function up(): void
    {
        Schema::create('carts', function (Blueprint $table) {
            $table->id();
            $table->char('token_hash', 64)->nullable()->unique();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('status', 16)->default('active');
            $table->string('coupon_code', 32)->nullable();
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['status', 'last_activity_at']);
        });

        Schema::create('cart_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cart_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_variant_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('quantity');
            $table->boolean('saved_for_later')->default(false);
            $table->unsignedBigInteger('price_at_add');
            $table->timestamps();

            $table->unique(['cart_id', 'product_variant_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cart_items');
        Schema::dropIfExists('carts');
    }
};
