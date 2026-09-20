<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stock received from suppliers: one entry per delivery, one item per
     * variant, with what it cost (poisha per unit). Recording a purchase adds
     * the stock through the ledger.
     *
     * Purchases are a record of what arrived, so there is no endpoint to edit
     * or delete one; a correction is a stock adjustment.
     */
    public function up(): void
    {
        Schema::create('purchase_entries', function (Blueprint $table) {
            $table->id();
            $table->string('reference_no', 64)->nullable();
            $table->string('supplier_name')->nullable();
            $table->date('received_on');
            $table->string('note', 1000)->nullable();
            $table->unsignedBigInteger('total_cost')->default(0);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index('received_on');
        });

        Schema::create('purchase_entry_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_entry_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_variant_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('unit_cost')->nullable();

            $table->index('product_variant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_entry_items');
        Schema::dropIfExists('purchase_entries');
    }
};
