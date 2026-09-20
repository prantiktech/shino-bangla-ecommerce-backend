<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Attempts to pay for an order through a gateway, and money sent back.
     *
     * One row per attempt rather than one per order: a shopper whose card is
     * refused tries again, and the shop needs to see that it happened. The
     * order carries the outcome; these rows are the paper trail behind it.
     *
     * `tran_id` is what the gateway knows the attempt by, and is unique, so an
     * IPN and a browser redirect racing each other cannot both confirm it.
     * `payload` keeps the gateway's own answer minus anything sensitive, for
     * the arguments that happen months later.
     *
     * Money is in poisha, like everywhere else; what goes to the gateway is
     * taka, converted at the edge.
     */
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();

            $table->string('gateway', 24)->default('sslcommerz');
            $table->string('tran_id', 64)->unique();
            $table->string('state', 32)->default('initiated');
            $table->unsignedBigInteger('amount');
            $table->string('currency', 3)->default('BDT');

            /* What the gateway tells us once it has taken the money. */
            $table->string('val_id', 64)->nullable();
            $table->string('bank_tran_id', 64)->nullable();
            $table->string('card_type', 64)->nullable();
            $table->string('card_issuer', 128)->nullable();
            $table->unsignedBigInteger('amount_received')->nullable();
            $table->string('failure_reason', 255)->nullable();

            /* Where the shopper was sent to pay. */
            $table->text('gateway_url')->nullable();
            $table->string('session_key', 128)->nullable();

            $table->json('payload')->nullable();
            $table->timestamp('initiated_at')->nullable();
            $table->timestamp('validated_at')->nullable();
            $table->string('ip_hash', 64)->nullable();
            $table->timestamps();

            $table->index(['order_id', 'id']);
            $table->index(['state', 'created_at']);
            $table->index('bank_tran_id');
        });

        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();

            $table->unsignedBigInteger('amount');
            $table->string('state', 32)->default('requested');
            $table->string('reason', 500);

            /* What the gateway calls this refund, so its progress can be asked about later. */
            $table->string('refund_ref_id', 64)->nullable();
            $table->string('gateway_status', 64)->nullable();
            $table->json('payload')->nullable();

            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['order_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refunds');
        Schema::dropIfExists('payments');
    }
};
