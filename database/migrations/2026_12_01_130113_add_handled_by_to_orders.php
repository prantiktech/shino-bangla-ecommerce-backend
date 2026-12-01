<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The member of staff who last moved an order on or changed its payment
     * (2026-12-01), for the orders list's "Handled" column. Kept on the order
     * rather than read from its history each time, so the busiest screen in
     * the back office stays one query per relation.
     *
     * Existing orders are filled in from their history: the latest status
     * change made by someone other than the customer. Payment-only changes
     * made before today live only in the activity log and are not copied.
     *
     * `placed_by` is filled in the same way for orders staff completed from
     * an incomplete order before that column existed: the first history line
     * names them.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('handled_by')->nullable()->after('placed_by')->constrained('users')->nullOnDelete();
            $table->timestamp('handled_at')->nullable()->after('handled_by');
        });

        $byStaff = 'h.user_id is not null and (orders.user_id is null or h.user_id <> orders.user_id)';
        $latest = "from order_status_histories h where h.order_id = orders.id and h.from_status is not null and {$byStaff} order by h.id desc limit 1";

        DB::table('orders')
            ->whereNull('handled_by')
            ->whereExists(fn ($query) => $query->selectRaw('1')->fromRaw('order_status_histories h')
                ->whereColumn('h.order_id', 'orders.id')
                ->whereNotNull('h.from_status')
                ->whereRaw($byStaff))
            ->update([
                'handled_by' => DB::raw("(select h.user_id {$latest})"),
                'handled_at' => DB::raw("(select h.created_at {$latest})"),
            ]);

        $first = "from order_status_histories h where h.order_id = orders.id and h.from_status is null and {$byStaff} order by h.id limit 1";

        DB::table('orders')
            ->whereNull('placed_by')
            ->whereExists(fn ($query) => $query->selectRaw('1')->fromRaw('order_status_histories h')
                ->whereColumn('h.order_id', 'orders.id')
                ->whereNull('h.from_status')
                ->whereRaw($byStaff))
            ->update(['placed_by' => DB::raw("(select h.user_id {$first})")]);
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('handled_by');
            $table->dropColumn('handled_at');
        });
    }
};
