<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How much of an order has been paid, in poisha (2026-10-31), so an order
     * can be partially paid: staff take part of the money up front - often to
     * confirm the order - and the rest is due on delivery.
     *
     * Orders already paid for are filled in with their whole total, so none of
     * them suddenly shows money still owed. Refunds do not lower it; they are
     * kept in their own table.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('amount_paid')->default(0)->after('grand_total');
        });

        DB::table('orders')
            ->whereIn('payment_status', ['paid', 'partially_refunded', 'refunded'])
            ->update(['amount_paid' => DB::raw('grand_total')]);
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('amount_paid');
        });
    }
};
