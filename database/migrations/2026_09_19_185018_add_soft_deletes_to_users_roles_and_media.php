<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Deleting through the API marks a row deleted rather than removing it.
     *
     * A deleted account must not keep its email address, phone number or
     * Google id to itself, or nobody could ever register them again; likewise a
     * deleted role's name. A plain unique index would still see the deleted
     * row, and one that included `deleted_at` would not work either, since
     * MySQL treats every NULL as distinct. So uniqueness moves to generated
     * columns that hold the value only while the row is live, and are NULL -
     * which a unique index ignores - once it is deleted.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->softDeletes();

            $table->dropUnique(['email']);
            $table->dropUnique(['phone']);
            $table->dropUnique(['google_id']);

            $table->index('email');
            $table->index('phone');
            $table->index('google_id');
        });

        Schema::table('users', function (Blueprint $table) {
            foreach (['email', 'phone', 'google_id'] as $column) {
                $table->string("live_{$column}")
                    ->nullable()
                    ->virtualAs("case when deleted_at is null then {$column} end")
                    ->unique();
            }
        });

        $roles = (string) config('permission.table_names.roles', 'roles');

        Schema::table($roles, function (Blueprint $table) {
            $table->softDeletes();
            $table->dropUnique(['name', 'guard_name']);
        });

        Schema::table($roles, function (Blueprint $table) {
            $table->string('live_name')->nullable()->virtualAs('case when deleted_at is null then name end');
            $table->unique(['live_name', 'guard_name']);
        });

        Schema::table('media', function (Blueprint $table) {
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });

        $roles = (string) config('permission.table_names.roles', 'roles');

        Schema::table($roles, function (Blueprint $table) {
            $table->dropUnique(['live_name', 'guard_name']);
            $table->dropColumn('live_name');
        });

        Schema::table($roles, function (Blueprint $table) {
            $table->dropSoftDeletes();
            $table->unique(['name', 'guard_name']);
        });

        Schema::table('users', function (Blueprint $table) {
            foreach (['email', 'phone', 'google_id'] as $column) {
                $table->dropUnique(["live_{$column}"]);
                $table->dropColumn("live_{$column}");
                $table->dropIndex([$column]);
                $table->unique($column);
            }

            $table->dropSoftDeletes();
        });
    }
};
