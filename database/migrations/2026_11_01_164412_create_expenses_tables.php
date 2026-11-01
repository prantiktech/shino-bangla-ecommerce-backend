<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the shop spends that is not stock: rent, salaries, marketing,
     * packaging (owner's request, 2026-11-01). The accounting page takes them
     * off gross profit to give net profit.
     *
     * Courier charges for parcels booked through a courier are already known
     * from the booking, so they are not entered here - a category for them
     * would count them twice.
     *
     * A handful of categories are created with the table so the page is
     * usable at once; the owner renames or adds to them.
     */
    public function up(): void
    {
        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 64);
            $table->string('live_name', 64)->nullable()->virtualAs('case when deleted_at is null then name end')->unique();
            $table->string('description')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expense_category_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount');
            $table->date('spent_on');
            $table->string('description');
            $table->string('paid_via', 50)->nullable();
            $table->string('reference', 100)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['spent_on', 'expense_category_id']);
        });

        $now = now();

        DB::table('expense_categories')->insert(array_map(static fn (string $name): array => [
            'name' => $name,
            'created_at' => $now,
            'updated_at' => $now,
        ], ['Rent', 'Salaries', 'Marketing', 'Packaging', 'Utilities', 'Transport', 'Other']));
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('expense_categories');
    }
};
