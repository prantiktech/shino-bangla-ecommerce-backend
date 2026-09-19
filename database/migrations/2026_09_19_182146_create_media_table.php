<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Images uploaded for the catalogue and storefront.
     *
     * The file itself lives wherever the media driver put it; this table keeps
     * only the links to it. `sizes` maps a size name to its URL, so a driver
     * that produces its own renditions can return them, and one that does not
     * can return a single URL.
     *
     * An upload starts unattached (`model_*` null) and is claimed when the
     * record it belongs to is saved. Uploads never claimed are pruned.
     */
    public function up(): void
    {
        Schema::create('media', function (Blueprint $table) {
            $table->id();
            $table->string('driver', 32);
            $table->string('path');
            $table->string('url', 2048);
            $table->json('sizes');
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->string('mime_type', 64);
            $table->unsignedBigInteger('size_bytes');
            $table->string('alt')->nullable();
            // Declared by hand rather than with nullableMorphs(), whose own index
            // would duplicate the leading columns of the composite one below.
            $table->string('model_type')->nullable();
            $table->unsignedBigInteger('model_id')->nullable();
            $table->string('collection', 64)->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['model_type', 'model_id', 'collection', 'position']);
            $table->index(['model_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media');
    }
};
