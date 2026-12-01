<?php

namespace App\Services\Catalog;

use App\Enums\CacheNamespace;
use App\Enums\ProductLinkType;
use App\Enums\SettingKey;
use App\Http\Resources\Api\V1\ImageResource;
use App\Models\Media;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Cache\CacheVersion;
use App\Services\Pricing\PriceQuote;
use App\Services\Pricing\PricingService;
use App\Services\Settings\SettingsRepository;
use App\Services\Tax\TaxService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Everything a product page shows, in two layers.
 *
 * The content - names, descriptions, images, specifications, breadcrumbs -
 * changes only when staff edit it, so it is assembled once and cached until
 * the next catalogue edit. Prices and stock change with every sale and depend
 * on who is looking, so they are read fresh on every request (one small
 * query) and laid over the cached content.
 */
class ProductPage
{
    public function __construct(
        protected ProductCatalog $catalog,
        protected CatalogIndex $index,
        protected PricingService $pricing,
        protected TaxService $tax,
        protected SettingsRepository $settings,
        protected CacheVersion $versions,
    ) {}

    /**
     * The page for a visible product, priced for this shopper, or null.
     *
     * @return array<string, mixed>|null
     */
    public function forSlug(string $slug, ?User $customer): ?array
    {
        /** @var array<string, mixed>|null $content */
        $content = Cache::remember(
            $this->versions->key('product-page:'.md5($slug), CacheNamespace::Catalog),
            now()->addDay(),
            fn (): ?array => $this->content($slug),
        );

        return $content === null ? null : $this->withPrices($content, $customer);
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function content(string $slug): ?array
    {
        $product = $this->catalog->visible()
            ->where('slug', $slug)
            ->with([
                'brand', 'brand.logo', 'category:id,name,slug', 'additionalCategories', 'tags:id,name,slug',
                'option.optionType', 'options.optionType', 'options.values.image', 'variants.optionValues', 'variants.image',
                'mainImage', 'gallery', 'links:products.id',
            ])
            ->first();

        if ($product === null) {
            return null;
        }

        $variants = $product->variants->where('is_active', true)->values();
        $image = static fn (?Media $media): ?array => $media === null ? null : (new ImageResource($media))->resolve();

        /** @var array<int, array<string, mixed>|null> $valueImages option value id => its picture */
        $valueImages = [];
        foreach ($product->options as $option) {
            foreach ($option->values as $optionValue) {
                $valueImages[$optionValue->id] = $image($optionValue->image);
            }
        }

        $links = [];
        foreach (ProductLinkType::cases() as $type) {
            $links[$type->value] = [];
        }
        foreach ($product->links as $linked) {
            $links[(string) $linked->getRelation('pivot')->getAttribute('type')][] = $linked->id;
        }

        return [
            'id' => $product->id,
            'name' => $product->name,
            'slug' => $product->slug,
            'short_description' => $product->short_description,
            'description' => $product->description,
            'specifications' => $product->specifications ?? [],
            'video_url' => $product->video_url,
            'brand' => $product->brand === null ? null : [
                'id' => $product->brand->id,
                'name' => $product->brand->name,
                'slug' => $product->brand->slug,
                'logo' => $image($product->brand->logo),
            ],
            'category' => $product->category === null ? null : [
                'id' => $product->category->id,
                'name' => $product->category->name,
                'slug' => $product->category->slug,
            ],
            'breadcrumbs' => $this->index->breadcrumbs($product->category_id),
            // The other categories it is listed under ("Also show in"), hidden ones left out.
            'also_in' => $this->alsoIn($product),
            'tags' => $product->tags->map(static fn ($tag): array => ['name' => $tag->name, 'slug' => $tag->slug])->values()->all(),
            'is_featured' => $product->is_featured,
            'is_trending' => $product->is_trending,
            'is_new_arrival' => $product->is_new_arrival,
            'is_best_seller' => $product->is_best_seller,
            'main_image' => $image($product->mainImage),
            'gallery' => $product->gallery->map(static fn (Media $media): ?array => $image($media))->values()->all(),
            'option' => $product->option === null ? null : [
                'id' => $product->option->option_type_id,
                'name' => $product->option->optionType?->name,
            ],
            // Every option with the values on sale, for one picker per option
            // (Color, then Size). A value only some variants use still shows;
            // the picker greys out the combinations that do not exist.
            'options' => $this->options($product, $variants, $image),
            'variants' => $variants->map(static function (ProductVariant $variant) use ($image, $valueImages): array {
                $value = $variant->optionValues->first();
                // The variant's value of each option, in the order of `options`:
                // ["red", "8mm"] is Color red, Size 8 mm.
                $choices = $variant->optionValues->map(static fn ($optionValue): string => $optionValue->normalized)->values()->all();

                return [
                    'id' => $variant->id,
                    'sku' => $variant->sku,
                    'is_default' => $variant->is_default,
                    // The first option's value, as before: what single-option pages use.
                    'value' => $value?->normalized,
                    'label' => $variant->optionLabel(),
                    'choices' => $choices,
                    // Its own picture, else its colour's (the first option's value).
                    'image' => $image($variant->image) ?? ($value === null ? null : ($valueImages[$value->id] ?? null)),
                ];
            })->all(),
            'rating' => ['average' => round((float) $product->rating_avg, 2), 'count' => $product->rating_count],
            'vat_rate_bp' => $this->tax->rateForCategory($product->category_id),
            'links' => $links,
            'seo' => [
                'title' => $product->seo_title ?? $product->name,
                'description' => $product->seo_description ?? $product->short_description,
                'keywords' => $product->seo_keywords,
            ],
            'published_at' => $product->published_at?->toAtomString(),
            'updated_at' => $product->updated_at?->toAtomString(),
        ];
    }

    /**
     * Lay fresh prices and stock over the cached content.
     *
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    protected function withPrices(array $content, ?User $customer): array
    {
        /** @var list<array<string, mixed>> $variants */
        $variants = $content['variants'];
        $ids = array_column($variants, 'id');

        $live = ProductVariant::query()
            ->whereIn('id', $ids)
            ->where('is_active', true)
            ->get(['id', 'product_id', 'price', 'discount_price', 'stock', 'low_stock_threshold', 'min_order_qty', 'max_order_qty'])
            ->keyBy('id');

        $quotes = $this->pricing->quoteMany($customer, $live);
        $lowStock = $this->settings->integer(SettingKey::LowStockThreshold);
        $priced = [];

        foreach ($variants as $variant) {
            $current = $live->get($variant['id']);
            $quote = $quotes[$variant['id']] ?? null;

            // Deactivated since the content was cached.
            if ($current === null || $quote === null) {
                continue;
            }

            $priced[] = $variant + self::price($quote) + [
                'in_stock' => $current->stock > 0,
                'low_stock' => $current->stock > 0 && $current->stock <= ($current->low_stock_threshold ?? $lowStock),
                'min_qty' => $quote->minQty,
                'max_qty' => $quote->maxQty,
            ];
        }

        $prices = array_column($priced, 'price');

        $content['variants'] = $priced;
        $content['price'] = $prices === [] ? null : ['min' => min($prices), 'max' => max($prices)];
        $content['in_stock'] = in_array(true, array_column($priced, 'in_stock'), true);

        return $content;
    }

    /**
     * The price fields every priced thing carries. Money in poisha, VAT not
     * included.
     *
     * @return array{price: int, compare_at: int|null, discount_percent: int|null}
     */
    public static function price(PriceQuote $quote): array
    {
        return [
            'price' => $quote->unitPrice,
            'compare_at' => $quote->compareAt,
            'discount_percent' => $quote->discountPercent(),
        ];
    }

    /**
     * @return list<array{name: string, slug: string}>
     */
    protected function alsoIn(Product $product): array
    {
        $visible = $this->index->categories();
        $also = [];

        foreach ($product->additionalCategories as $category) {
            if (isset($visible[$category->id])) {
                $also[] = ['name' => (string) $category->name, 'slug' => (string) $category->slug];
            }
        }

        return $also;
    }

    /**
     * The product's options for the pickers: each with the values that at
     * least one variant on sale uses, in the order they were listed.
     *
     * @param  Collection<int, ProductVariant>  $variants  the variants on sale
     * @param  callable(?Media): (array<string, mixed>|null)  $image
     * @return list<array{id: int, name: string|null, values: list<array{value: string, label: string, image: array<string, mixed>|null}>}>
     */
    protected function options(Product $product, Collection $variants, callable $image): array
    {
        $used = [];

        foreach ($variants as $variant) {
            foreach ($variant->optionValues as $optionValue) {
                $used[$optionValue->id] = true;
            }
        }

        $options = [];

        foreach ($product->options as $option) {
            $values = [];

            foreach ($option->values as $optionValue) {
                if (isset($used[$optionValue->id])) {
                    $values[] = [
                        'value' => $optionValue->normalized,
                        'label' => $optionValue->label(),
                        'image' => $image($optionValue->image),
                    ];
                }
            }

            $options[] = ['id' => $option->option_type_id, 'name' => $option->optionType?->name, 'values' => $values];
        }

        return $options;
    }
}
