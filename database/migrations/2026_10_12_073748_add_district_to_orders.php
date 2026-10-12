<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The district an order goes to, as its own column (2026-10-12), for the
     * dashboard's "where orders come from" list.
     *
     * It was already in the order's saved address, but grouping thousands of
     * orders by a value inside a JSON document is slow; a plain indexed column
     * is not. Existing orders are filled in from their saved address.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('district_id')->nullable()->after('shipping_address')->constrained('locations')->nullOnDelete();
            $table->index(['district_id', 'placed_at']);
        });

        DB::table('orders')
            ->select(['id', 'shipping_address'])
            ->whereNull('district_id')
            ->orderBy('id')
            ->chunkById(500, function ($orders): void {
                foreach ($orders as $order) {
                    $address = json_decode((string) $order->shipping_address, true);
                    $district = is_array($address) && is_numeric($address['district_id'] ?? null) ? (int) $address['district_id'] : null;

                    if ($district !== null && DB::table('locations')->where('id', $district)->exists()) {
                        DB::table('orders')->where('id', $order->id)->update(['district_id' => $district]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // The foreign key leans on the index; it has to go first.
            $table->dropForeign(['district_id']);
            $table->dropIndex(['district_id', 'placed_at']);
            $table->dropColumn('district_id');
        });
    }
};
