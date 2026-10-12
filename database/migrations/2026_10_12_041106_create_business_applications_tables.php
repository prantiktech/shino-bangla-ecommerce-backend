<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Businesses asking to buy wholesale, from the public form (owner's
     * request, 2026-10-12). B2B pricing is not built; this only collects the
     * applications for staff to follow up.
     *
     * The trade licence and national ID files are kept on the private disk
     * and listed in `business_application_documents`. Deleting an application
     * soft-deletes it like everything else, but erases its documents for good:
     * an identity card is not something to keep once it is no longer needed.
     */
    public function up(): void
    {
        Schema::create('business_applications', function (Blueprint $table) {
            $table->id();

            $table->string('business_name');
            $table->string('business_type', 24);
            $table->string('trade_license_number', 100);
            $table->string('bin_tin', 50)->nullable();
            $table->string('business_address', 500);
            $table->foreignId('district_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->text('interested_in')->nullable();

            $table->string('contact_name');
            $table->string('designation', 100)->nullable();
            $table->string('phone', 20);
            $table->string('email')->nullable();
            $table->string('alternate_phone', 20)->nullable();
            $table->text('message')->nullable();

            $table->string('status', 16)->default('new');
            $table->text('admin_note')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();

            // The applicant's account, when they happened to be signed in.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('ip_hash', 64)->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'created_at']);
            $table->index('phone');
        });

        Schema::create('business_application_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_application_id')->constrained()->cascadeOnDelete();
            $table->string('type', 24);
            $table->string('path');
            $table->string('original_name');
            $table->string('mime_type', 100);
            $table->unsignedInteger('size_bytes');
            $table->timestamp('created_at')->useCurrent();

            // Named by hand: the generated name is longer than MySQL's 64.
            $table->index(['business_application_id', 'type'], 'business_documents_application_type_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_application_documents');
        Schema::dropIfExists('business_applications');
    }
};
