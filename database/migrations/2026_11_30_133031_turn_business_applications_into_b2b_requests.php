<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The wholesale application becomes a B2B quotation request (owner's
     * request, 2026-11-30): name, phone and the products wanted are required;
     * company, email, a preferred brand, a message and attachments are
     * optional.
     *
     * The old business details are kept, only made optional, so applications
     * sent through the old form keep everything they had. `brand_id` null
     * means "any suitable brand".
     */
    public function up(): void
    {
        Schema::table('business_applications', function (Blueprint $table) {
            $table->string('business_name')->nullable()->change();
            $table->string('business_type', 24)->nullable()->change();
            $table->string('trade_license_number', 100)->nullable()->change();
            $table->string('business_address', 500)->nullable()->change();

            $table->foreignId('brand_id')->nullable()->after('interested_in')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('business_applications', function (Blueprint $table) {
            $table->dropConstrainedForeignId('brand_id');
        });

        // The old columns are left nullable: requests sent through the new
        // form have no values to put back in them.
    }
};
