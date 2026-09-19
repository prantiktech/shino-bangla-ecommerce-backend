<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Customer groups decide which prices a shopper sees.
     *
     * Only the default "Retail" group exists, and nothing in the API exposes or
     * edits groups: this is groundwork for business accounts, which will get
     * their own group once an administrator approves them. Until then every
     * shopper - a guest, or a user with no approved group - is priced as Retail.
     */
    public function up(): void
    {
        Schema::create('customer_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        DB::table('customer_groups')->insert([
            'name' => 'Retail',
            'slug' => 'retail',
            'is_default' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::table('users', function (Blueprint $table) {
            $table->string('account_type', 32)->default('retail')->after('is_active');
            $table->foreignId('customer_group_id')->nullable()->after('account_type')
                ->constrained('customer_groups')->nullOnDelete();
            $table->timestamp('customer_group_approved_at')->nullable()->after('customer_group_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('customer_group_id');
            $table->dropColumn(['account_type', 'customer_group_approved_at']);
        });

        Schema::dropIfExists('customer_groups');
    }
};
