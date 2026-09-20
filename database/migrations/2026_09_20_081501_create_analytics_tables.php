<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How busy the shop is, and the files staff take away from it.
     *
     * Visitors are counted, not identified. `visitor_hash` is an HMAC of the
     * address, the browser's user agent and the date, so the same person is
     * counted once a day and nothing about them can be read back or followed
     * from one day to the next. There is no IP address anywhere in here.
     *
     * Counts are kept per day rather than per visit: "how many people came on
     * Tuesday" is the question the shop asks, and one row per visit would be
     * millions of rows to answer it.
     */
    public function up(): void
    {
        Schema::create('visitor_days', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->string('visitor_hash', 64);
            $table->unsignedInteger('views')->default(1);
            $table->timestamp('created_at')->useCurrent();

            // One row per visitor per day is what makes the count unique
            // without storing who anybody is.
            $table->unique(['date', 'visitor_hash']);
            $table->index('date');
        });

        Schema::create('product_view_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedInteger('views')->default(0);

            $table->unique(['product_id', 'date']);
            $table->index(['date', 'views']);
        });

        Schema::create('report_exports', function (Blueprint $table) {
            $table->id();
            $table->string('type', 32);
            $table->string('format', 8)->default('xlsx');
            $table->string('status', 16)->default('queued');
            $table->json('filters')->nullable();

            $table->string('disk', 32)->nullable();
            $table->string('path')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->unsignedInteger('row_count')->nullable();
            $table->string('error', 500)->nullable();

            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('completed_at')->nullable();

            /* Reports hold sales figures, so the files do not lie around. */
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'id']);
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_exports');
        Schema::dropIfExists('product_view_days');
        Schema::dropIfExists('visitor_days');
    }
};
