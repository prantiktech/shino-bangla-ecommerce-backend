<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The kinds of choice a product can offer - Size, Weight, Volume.
     *
     * Shared across products so the storefront can filter the whole
     * catalogue by, say, "Weight: 5 kg", whichever product it belongs to.
     */
    public function up(): void
    {
        Schema::create('option_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();

            $table->string('live_name')->nullable()->virtualAs('case when deleted_at is null then name end')->unique();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('option_types');
    }
};
