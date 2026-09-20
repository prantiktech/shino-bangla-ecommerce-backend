<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the shop's front page is made of, as the owner arranges it.
     *
     * The home page is a list of sections the administrator turns on, orders
     * and titles. Each section's `type` says what it shows; `settings` holds
     * the few knobs that differ between types - how many products, which
     * category, which order to show them in - rather than a column per type
     * that most rows would leave null.
     *
     * A section that names its own contents (a hand-picked row of products, a
     * chosen set of categories) lists them in `home_section_items`, which
     * points at whatever the section is made of. Sections that work it out
     * themselves - best sellers, the running flash sale - have no items.
     *
     * Banners are separate from sections because the same banner can be
     * scheduled, swapped and reused while the slider stays where it is.
     */
    public function up(): void
    {
        Schema::create('banners', function (Blueprint $table) {
            $table->id();
            $table->string('type', 16)->default('slider');
            $table->string('title')->nullable();
            $table->string('subtitle', 500)->nullable();
            $table->string('button_label', 64)->nullable();
            $table->string('link_url', 2048)->nullable();

            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['type', 'is_active', 'position']);
            $table->index(['starts_at', 'ends_at']);
        });

        Schema::create('home_sections', function (Blueprint $table) {
            $table->id();
            $table->string('type', 32);
            $table->string('title')->nullable();
            $table->string('subtitle', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('position')->default(0);
            $table->json('settings')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['is_active', 'position']);
        });

        Schema::create('home_section_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('home_section_id')->constrained()->cascadeOnDelete();
            $table->morphs('item');
            $table->unsignedSmallInteger('position')->default(0);

            $table->unique(['home_section_id', 'item_type', 'item_id'], 'home_section_items_unique');
            $table->index(['home_section_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('home_section_items');
        Schema::dropIfExists('home_sections');
        Schema::dropIfExists('banners');
    }
};
