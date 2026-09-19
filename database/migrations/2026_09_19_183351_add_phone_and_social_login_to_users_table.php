<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Shoppers sign up with an email address or a Bangladeshi mobile number,
     * or with Google.
     *
     * So an account may have no email (phone sign-ups) and no password (Google
     * sign-ups). Phone numbers are stored normalised as +8801XXXXXXXXX, which is
     * what makes the unique index meaningful: 017..., 88017... and +88017...
     * are one number.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
            $table->string('password')->nullable()->change();

            $table->string('phone', 16)->nullable()->unique()->after('email_verified_at');
            $table->timestamp('phone_verified_at')->nullable()->after('phone');
            $table->string('google_id')->nullable()->unique()->after('password');
            $table->string('avatar_url', 2048)->nullable()->after('google_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['phone']);
            $table->dropUnique(['google_id']);
            $table->dropColumn(['phone', 'phone_verified_at', 'google_id', 'avatar_url']);
        });
    }
};
