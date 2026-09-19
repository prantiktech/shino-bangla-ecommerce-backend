<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Products. What is sold and stocked is a variant (see the next
     * migration); a product is what the shopper browses.
     *
     * The block of summary columns - price range, stock, rating, sales, views,
     * search text - is kept up to date from the variants, reviews and orders,
     * so the storefront can filter and sort 10,000 products with plain indexed
     * queries instead of joining and aggregating on every page view. Prices
     * are in poisha. `min_price`/`max_price` are the retail price range.
     *
     * Every storefront list filters on `status` first, hence the composite
     * indexes that lead with it.
     */
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug');
            $table->foreignId('brand_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('category_id')->constrained()->restrictOnDelete();
            $table->text('short_description')->nullable();
            $table->longText('description')->nullable();
            $table->json('specifications')->nullable();
            $table->string('video_url', 2048)->nullable();
            $table->string('status', 16)->default('draft');
            $table->boolean('is_featured')->default(false);
            $table->boolean('is_trending')->default(false);
            $table->boolean('is_new_arrival')->default(false);
            $table->boolean('is_best_seller')->default(false);
            $table->string('seo_title')->nullable();
            $table->string('seo_description', 500)->nullable();
            $table->string('seo_keywords', 500)->nullable();

            $table->unsignedBigInteger('min_price')->default(0);
            $table->unsignedBigInteger('max_price')->default(0);
            $table->boolean('in_stock')->default(false);
            $table->decimal('rating_avg', 3, 2)->default(0);
            $table->unsignedInteger('rating_count')->default(0);
            $table->unsignedInteger('sold_count')->default(0);
            $table->unsignedInteger('view_count')->default(0);
            $table->text('search_text')->nullable();

            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->string('live_slug')->nullable()->virtualAs('case when deleted_at is null then slug end')->unique();

            $table->index(['status', 'category_id', 'published_at']);
            $table->index(['status', 'brand_id']);
            $table->index(['status', 'published_at']);
            $table->index(['status', 'min_price']);
            $table->index(['status', 'sold_count']);
            $table->index(['status', 'rating_avg']);
            $table->index(['status', 'view_count']);
            $table->index(['status', 'in_stock']);
            $table->index(['status', 'is_featured']);
            $table->index(['status', 'is_trending']);
            $table->index(['status', 'is_new_arrival']);
            $table->index(['status', 'is_best_seller']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
