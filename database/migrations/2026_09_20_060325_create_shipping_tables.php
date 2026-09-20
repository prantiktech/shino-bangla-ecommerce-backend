<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Delivery zones and what each charges.
     *
     * A zone covers a set of districts - "Inside Dhaka", "Outside Dhaka" -
     * and holds its own rates. A rate is flat, by weight, or by order value,
     * whichever the zone is set up for; `free_above` waives the charge on
     * large enough orders. Money in poisha, weight in grams.
     */
    public function up(): void
    {
        Schema::create('shipping_zones', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('type', 24)->default('custom');
            $table->string('rate_basis', 16)->default('flat');
            $table->unsignedBigInteger('free_above')->nullable();
            $table->unsignedSmallInteger('delivery_days_min')->nullable();
            $table->unsignedSmallInteger('delivery_days_max')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['is_active', 'sort_order']);
        });

        Schema::create('shipping_zone_locations', function (Blueprint $table) {
            $table->foreignId('shipping_zone_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();

            $table->primary(['shipping_zone_id', 'location_id']);
            // One place belongs to one zone, so a delivery address always
            // resolves to a single charge.
            $table->unique('location_id');
        });

        Schema::create('shipping_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shipping_zone_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('range_from')->default(0);
            $table->unsignedBigInteger('range_to')->nullable();
            $table->unsignedBigInteger('charge');
            $table->unsignedBigInteger('per_extra_kg')->nullable();
            $table->timestamps();

            $table->index(['shipping_zone_id', 'range_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipping_rates');
        Schema::dropIfExists('shipping_zone_locations');
        Schema::dropIfExists('shipping_zones');
    }
};
