<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Carts and Buy Now forms that never became an order (owner's request,
     * 2026-11-01), so staff can ring the customer and make the sale.
     *
     * The frontend reports one whenever a signed-in customer adds to their
     * cart, and whenever a visitor types a mobile number at checkout or on
     * Buy Now. A signed-in customer is kept by account; a visitor by what
     * they typed. Placing the order closes it as `converted`.
     *
     * `open_key` is what keeps one open record per customer per source - the
     * account or the mobile number, and `cart` or `buy_now` - so a customer
     * changing a quantity five times is one call to make, not five. It is
     * null once the record is converted or deleted, which lets the next
     * attempt start a new one.
     *
     * Lines keep a copy of the product as it was - name, variant, price - so
     * staff see what the customer saw even after the catalogue changes.
     */
    public function up(): void
    {
        Schema::create('incomplete_orders', function (Blueprint $table) {
            $table->id();
            $table->string('source', 16);
            $table->string('status', 16)->default('open');
            $table->string('open_key', 64)->nullable()->unique();

            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            $table->string('name')->nullable();
            $table->string('phone', 20)->nullable();
            $table->string('email')->nullable();
            $table->string('address_line1')->nullable();
            $table->string('address_line2')->nullable();
            $table->string('area')->nullable();
            $table->foreignId('district_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->string('postcode', 16)->nullable();
            $table->text('note')->nullable();

            $table->text('admin_note')->nullable();
            $table->foreignId('contacted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('contacted_at')->nullable();

            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('converted_at')->nullable();

            $table->timestamp('last_activity_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'last_activity_at']);
            $table->index('phone');
        });

        Schema::create('incomplete_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('incomplete_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('product_name');
            $table->string('variant_label', 64)->nullable();
            $table->string('sku', 64);
            $table->string('image_url')->nullable();
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('unit_price');
            $table->unsignedBigInteger('line_total');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incomplete_order_items');
        Schema::dropIfExists('incomplete_orders');
    }
};
