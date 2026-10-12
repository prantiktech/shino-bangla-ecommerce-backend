<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The fraud-check services the owner has set up, one row each.
     *
     * Kept like `courier_accounts` and for the same reason: the API key is
     * encrypted with the application key, which settings - cached as one
     * plain map - cannot be.
     */
    public function up(): void
    {
        Schema::create('fraud_check_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 24)->unique();
            $table->boolean('is_enabled')->default(false);
            $table->text('credentials')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fraud_check_accounts');
    }
};
