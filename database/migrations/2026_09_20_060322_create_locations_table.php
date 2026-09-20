<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Bangladesh's divisions and districts, for addresses and for saying
     * which places a delivery zone covers. Seeded from
     * {@see Database\Seeders\BangladeshLocationSeeder}.
     */
    public function up(): void
    {
        Schema::create('locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('locations')->cascadeOnDelete();
            $table->string('level', 16);
            $table->string('name');
            $table->string('name_bn')->nullable();
            $table->timestamps();

            $table->index(['level', 'parent_id']);
            $table->index('name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('locations');
    }
};
