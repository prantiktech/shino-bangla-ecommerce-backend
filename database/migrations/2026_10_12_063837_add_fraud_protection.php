<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Fake-order protection (owner's decision, 2026-10-12).
     *
     * Orders now keep the IP address they came from, in the clear, so staff can
     * see it and block it: `ip_address` is what this API saw, `customer_ip`
     * what the frontend reported as the shopper's (it renders on its own
     * server, so the two can differ). The existing `ip_hash` stays for the
     * rate checks that never needed the address itself.
     *
     * `contact_rules` lists phone numbers and IP addresses staff have blocked,
     * and phone numbers they have marked trusted - let through the duplicate
     * and delivery-history checks whatever the numbers say.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('ip_address', 45)->nullable()->after('ip_hash');
            $table->string('customer_ip', 45)->nullable()->after('ip_address');

            // The duplicate-order check and the delivery history both ask
            // "this number's orders since...".
            $table->index(['contact_phone', 'placed_at']);
        });

        Schema::create('contact_rules', function (Blueprint $table) {
            $table->id();
            $table->string('type', 8);
            $table->string('value', 45);
            $table->string('rule', 8);
            $table->string('reason', 255)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            // One live rule per phone number or address; a removed one frees
            // the slot.
            $table->string('live_value', 45)->nullable()->virtualAs('case when deleted_at is null then value end');
            $table->unique(['type', 'live_value'], 'contact_rules_live_type_value_unique');
            $table->index(['rule', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_rules');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['contact_phone', 'placed_at']);
            $table->dropColumn(['ip_address', 'customer_ip']);
        });
    }
};
