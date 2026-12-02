<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A product's own delivery charge, per zone (owner's request, 2026-12-01:
     * heavy items - 10 kg, 20 kg and up - cannot go at the normal charge).
     *
     * A product with a row for the delivery zone pays that charge instead of
     * the zone's normal rate; the rest of the cart still pays the normal rate,
     * and the two are added. `shipping_charge_per_piece` decides whether the
     * charge is multiplied by the quantity or paid once. A zone's "free above"
     * waives only the normal part. Money in poisha.
     */
    public function up(): void
    {
        Schema::create('product_shipping_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shipping_zone_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('charge');
            $table->timestamps();

            $table->unique(['product_id', 'shipping_zone_id']);
            $table->index(['shipping_zone_id', 'product_id']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->boolean('shipping_charge_per_piece')->default(true)->after('is_best_seller');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('shipping_charge_per_piece');
        });

        Schema::dropIfExists('product_shipping_charges');
    }
};
