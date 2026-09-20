<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every change to a variant's stock, as a ledger.
     *
     * `quantity` is signed: +10 received, -2 sold. `balance_after` is the stock
     * straight after the change, so the history can be read without adding
     * anything up, and any gap between the ledger and the variant's stock
     * shows as a jump. `reference` points at what caused it - a purchase, an
     * order, an import.
     *
     * Entries are never edited or deleted: a mistake is corrected by another
     * entry.
     */
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_variant_id')->constrained()->cascadeOnDelete();
            $table->string('type', 24);
            $table->integer('quantity');
            $table->integer('balance_after');
            $table->string('reference_type', 32)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['product_variant_id', 'id']);
            $table->index(['type', 'created_at']);
            $table->index(['reference_type', 'reference_id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
