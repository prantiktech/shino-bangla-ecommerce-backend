<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The couriers the shop sends parcels with, and the parcels it has sent.
     *
     * `courier_accounts` holds one row per courier the owner has set up. The
     * API keys are kept encrypted with the application key: anyone who reads
     * the database, or a backup of it, gets ciphertext. They are not settings
     * because settings are cached as one plain map and read on every request.
     *
     * `shipments` is one row per parcel booked for an order: who carries it,
     * the courier's own reference for it, and where the courier says it is.
     */
    public function up(): void
    {
        Schema::create('courier_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('courier', 24)->unique();
            $table->boolean('is_enabled')->default(false);
            $table->boolean('is_sandbox')->default(false);
            $table->text('credentials')->nullable();
            $table->json('options')->nullable();
            $table->string('webhook_secret', 64);
            $table->timestamps();
        });

        Schema::create('shipments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('courier', 24);
            $table->boolean('is_sandbox')->default(false);
            $table->string('consignment_id', 64);
            $table->string('tracking_code', 64)->nullable();
            $table->string('state', 24);
            $table->string('courier_status', 64)->nullable();
            $table->unsignedBigInteger('cod_amount');
            $table->unsignedInteger('weight_grams');
            $table->unsignedBigInteger('delivery_charge')->nullable();
            $table->json('delivery_area')->nullable();
            $table->string('note', 500)->nullable();
            $table->json('payload')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('synced_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['courier', 'consignment_id']);
            $table->index('order_id');
            // The poller's question: which parcels are still on the road?
            $table->index(['finished_at', 'synced_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipments');
        Schema::dropIfExists('courier_accounts');
    }
};
