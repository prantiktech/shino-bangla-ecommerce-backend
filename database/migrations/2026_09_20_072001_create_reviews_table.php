<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Customer reviews of products.
     *
     * Only somebody who actually received the product may review it, so a
     * review points at the order line it came from, and that pair is unique:
     * one review per product per order. Buying the same thing again earns
     * another review.
     *
     * Nothing appears on the shop until an administrator approves it. `status`
     * is that decision; `is_hidden` is a separate, reversible switch for
     * taking an approved review down without rejecting it. Averages count only
     * reviews that are both approved and not hidden.
     *
     * A review may be stars alone - the shop asked for that - so `comment` is
     * nullable. Photos attach through the media table.
     */
    public function up(): void
    {
        Schema::create('reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('order_item_id')->nullable()->constrained()->nullOnDelete();

            $table->unsignedTinyInteger('rating');
            $table->text('comment')->nullable();
            $table->string('status', 16)->default('pending');
            $table->boolean('is_hidden')->default(false);
            $table->boolean('is_featured')->default(false);

            /* Set when an administrator edits the customer's words. The
             * original is kept in the activity log's before/after. */
            $table->timestamp('admin_edited_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('moderated_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();
            $table->softDeletes();

            // One review per product per order, and still one after a delete:
            // the pair is null for a deleted row, and MySQL does not compare
            // nulls, so the slot frees up.
            $table->unsignedBigInteger('live_order_id')->nullable()->virtualAs('case when deleted_at is null then order_id end');
            $table->unsignedBigInteger('live_product_id')->nullable()->virtualAs('case when deleted_at is null then product_id end');
            $table->unique(['live_order_id', 'live_product_id'], 'reviews_live_order_product_unique');

            $table->index(['product_id', 'status', 'is_hidden']);
            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'created_at']);
            $table->index(['is_featured', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reviews');
    }
};
