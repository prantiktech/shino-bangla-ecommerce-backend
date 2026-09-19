<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kalnoy\Nestedset\NestedSet;

return new class extends Migration
{
    /**
     * Categories, nested to any depth.
     *
     * Stored as a nested set (`_lft`, `_rgt`) as well as by `parent_id`, so
     * "every product under Fire Safety, at any depth" and a breadcrumb are
     * each one indexed range query rather than a walk up or down the tree.
     * Sibling order is the tree order itself.
     *
     * `vat_rate_bp` is the VAT rate in basis points; null means "inherit from
     * the parent", ending at the store default.
     */
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            NestedSet::columns($table);
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('vat_rate_bp')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('seo_title')->nullable();
            $table->string('seo_description', 500)->nullable();
            $table->string('seo_keywords', 500)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->string('live_slug')->nullable()->virtualAs('case when deleted_at is null then slug end')->unique();
            $table->index('is_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('categories');
    }
};
