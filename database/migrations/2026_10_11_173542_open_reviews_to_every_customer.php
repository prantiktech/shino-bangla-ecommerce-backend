<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Reviews stop being tied to an order (owner's decision, 2026-10-11).
     *
     * Any registered customer may review any product, once: the unique pair
     * becomes customer and product instead of order and product. Staff may
     * also enter reviews from the back office; those have no customer, carry
     * the name to show in `reviewer_name`, and record who entered them in
     * `created_by`. `source` tells the two apart for the shop's own records -
     * the storefront shows them the same.
     *
     * Before the new rule can hold, a customer who reviewed the same product
     * against two orders keeps only the newest review. The older ones are
     * soft-deleted, not erased, so they can still be looked up.
     */
    public function up(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $table->string('source', 16)->default('customer')->after('user_id');
            $table->string('reviewer_name', 100)->nullable()->after('source');
            $table->foreignId('created_by')->nullable()->after('moderated_by')->constrained('users')->nullOnDelete();
        });

        $this->retireDuplicates();

        Schema::table('reviews', function (Blueprint $table) {
            $table->dropUnique('reviews_live_order_product_unique');
        });

        Schema::table('reviews', function (Blueprint $table) {
            $table->dropColumn('live_order_id');
        });

        Schema::table('reviews', function (Blueprint $table) {
            // Staff reviews have no customer, so the column is null for them
            // and they never collide with each other.
            $table->unsignedBigInteger('live_user_id')->nullable()->virtualAs('case when deleted_at is null then user_id end');
            $table->unique(['live_user_id', 'live_product_id'], 'reviews_live_user_product_unique');
        });
    }

    public function down(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $table->dropUnique('reviews_live_user_product_unique');
        });

        Schema::table('reviews', function (Blueprint $table) {
            $table->dropColumn('live_user_id');
        });

        Schema::table('reviews', function (Blueprint $table) {
            $table->unsignedBigInteger('live_order_id')->nullable()->virtualAs('case when deleted_at is null then order_id end');
            $table->unique(['live_order_id', 'live_product_id'], 'reviews_live_order_product_unique');
        });

        Schema::table('reviews', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['source', 'reviewer_name']);
        });
    }

    /**
     * Soft-delete every live review but the newest for each customer and
     * product.
     */
    protected function retireDuplicates(): void
    {
        $keep = DB::table('reviews')
            ->whereNull('deleted_at')
            ->whereNotNull('user_id')
            ->groupBy('user_id', 'product_id')
            ->selectRaw('max(id) as id');

        DB::table('reviews')
            ->whereNull('deleted_at')
            ->whereNotNull('user_id')
            ->whereNotIn('id', DB::query()->fromSub($keep, 'newest')->select('id'))
            ->update(['deleted_at' => now()]);
    }
};
