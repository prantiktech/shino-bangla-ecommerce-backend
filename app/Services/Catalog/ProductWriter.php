<?php

namespace App\Services\Catalog;

use App\Enums\ActivityLogName;
use App\Enums\ProductLinkType;
use App\Enums\ProductStatus;
use App\Enums\StockMovementType;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\ProductOptionValue;
use App\Models\ProductVariant;
use App\Models\Tag;
use App\Services\Audit\AuditLogger;
use App\Services\Content\HtmlSanitizer;
use App\Services\Inventory\StockReason;
use App\Services\Inventory\StockService;
use App\Services\Media\MediaAttacher;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Creates, edits and copies products together with everything that hangs off
 * them - option, variants, tags, images - in one transaction, so a product is
 * never left half-saved or without a variant.
 *
 * Input is the validated request payload. A product sold in one form has
 * `option_type_id` null and exactly one variant; a product sold in sizes names
 * its option type and gives each variant a `value` (and optional `unit`). The
 * first variant is the default one.
 */
class ProductWriter
{
    /**
     * Product columns taken straight from the payload.
     */
    protected const array ATTRIBUTES = [
        'name', 'brand_id', 'category_id', 'short_description', 'specifications', 'video_url',
        'is_featured', 'is_trending', 'is_new_arrival', 'is_best_seller', 'shipping_charge_per_piece',
        'seo_title', 'seo_description', 'seo_keywords',
    ];

    public function __construct(
        protected SlugGenerator $slugs,
        protected HtmlSanitizer $sanitizer,
        protected MediaAttacher $media,
        protected DescriptionImages $descriptionImages,
        protected ProductSummaryRefresher $summary,
        protected StockService $stock,
        protected AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  StockReason|null  $stockReason  how stock set here is recorded in the ledger; the product form by default
     */
    public function create(array $data, ?StockReason $stockReason = null): Product
    {
        return DB::transaction(function () use ($data, $stockReason): Product {
            $product = new Product;
            $this->fill($product, $data);
            $product->save();

            $this->syncRelations($product, $data, $stockReason);

            return $product->refresh();
        });
    }

    /**
     * Anything left out of the payload is left as it was. Sending `variants`
     * replaces the whole set: variants not listed are deleted.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Product $product, array $data, ?StockReason $stockReason = null): Product
    {
        return DB::transaction(function () use ($product, $data, $stockReason): Product {
            $this->fill($product, $data);
            $product->save();

            $this->syncRelations($product, $data, $stockReason);

            return $product->refresh();
        });
    }

    /**
     * Mark a product deleted, with its variants, so their SKUs are free to be
     * used again. Nothing is erased.
     */
    public function delete(Product $product): void
    {
        DB::transaction(static function () use ($product): void {
            $product->variants()->get()->each(static fn (ProductVariant $variant) => $variant->delete());
            $product->delete();
        });
    }

    /**
     * A copy to edit into a new product: same details, variants, tags and
     * images, saved as a draft with its own slug and SKUs.
     */
    public function duplicate(Product $source): Product
    {
        return DB::transaction(function () use ($source): Product {
            $source->load(['tags', 'options.values', 'variants.optionValues']);

            // Generated columns (`live_*`) are computed by the database and
            // cannot be written, so they are left out of every copy.
            $copy = $source->replicate(['live_slug', 'published_at', 'rating_avg', 'rating_count', 'sold_count', 'view_count', 'search_text']);
            $copy->name = Str::limit($source->name.' (copy)', 255, '');
            $copy->slug = $this->slugs->unique(Product::class, $copy->name);
            $copy->status = ProductStatus::Draft;
            $copy->save();

            $copy->tags()->sync($source->tags->modelKeys());

            $copy->additionalCategories()->sync($source->additionalCategories()->get()->mapWithKeys(
                static fn ($category): array => [$category->id => ['position' => (int) $category->getRelation('pivot')->getAttribute('position')]],
            )->all());

            foreach ($source->shippingCharges()->get() as $charge) {
                $copy->shippingCharges()->create(['shipping_zone_id' => $charge->shipping_zone_id, 'charge' => $charge->charge]);
            }

            $valueMap = [];

            foreach ($source->options as $sourceOption) {
                $option = $copy->options()->create([
                    'option_type_id' => $sourceOption->option_type_id,
                    'position' => $sourceOption->position,
                ]);

                foreach ($sourceOption->values as $value) {
                    $newValue = $option->values()->create(Arr::except($value->getAttributes(), ['id', 'product_option_id', 'created_at', 'updated_at']));
                    $valueMap[$value->id] = $newValue->id;
                    // A colour's picture comes along too, pointing at the same file.
                    $this->media->copy($value, $newValue);
                }
            }

            foreach ($source->variants as $variant) {
                $newVariant = $variant->replicate(['live_sku']);
                $newVariant->product_id = $copy->id;
                $newVariant->sku = $this->copySku($variant->sku);
                // Stock is physical: the copy has none until some is received.
                $newVariant->stock = 0;
                $newVariant->save();

                $newVariant->optionValues()->sync(array_values(array_intersect_key(
                    $valueMap,
                    array_flip($variant->optionValues->modelKeys()),
                )));

                $this->media->copy($variant, $newVariant);
            }

            $this->media->copy($source, $copy);
            $this->summary->refresh($copy);

            return $copy->refresh();
        });
    }

    /**
     * Make the product's "Also show in" categories the ones sent, in that
     * order, without its main category. When only the main category changed,
     * the current list is kept, less the new main one.
     *
     * @param  array<string, mixed>  $data
     */
    protected function syncAdditionalCategories(Product $product, array $data): void
    {
        $before = $this->additionalCategoryNames($product);

        $ids = array_key_exists('additional_category_ids', $data)
            ? $this->ids((array) ($data['additional_category_ids'] ?? []))
            : $product->additionalCategories()->pluck('categories.id')->map(static fn ($id): int => (int) $id)->all();

        $ids = array_values(array_unique(array_filter(
            $ids,
            static fn (int $id): bool => $id !== (int) $product->category_id,
        )));

        $pivot = [];

        foreach ($ids as $position => $id) {
            $pivot[$id] = ['position' => $position];
        }

        $product->additionalCategories()->sync($pivot);
        $after = $this->additionalCategoryNames($product);

        // A pivot, so the product's own logging never sees it. A new
        // product's categories are part of its creation.
        if ($product->wasRecentlyCreated === false && $after !== $before) {
            $this->audit->record(
                ActivityLogName::Admin,
                'categories_updated',
                "Changed the categories {$product->name} is also shown in",
                subject: $product,
                changes: ['old' => ['additional_categories' => $before], 'attributes' => ['additional_categories' => $after]],
            );
        }
    }

    /**
     * Make the product's own delivery charges the ones sent, one per zone. An
     * empty list puts the product back on every zone's normal rate.
     *
     * @param  list<mixed>  $charges
     */
    protected function syncShippingCharges(Product $product, array $charges): void
    {
        $before = $this->shippingChargeSummary($product);
        $wanted = [];

        foreach ($charges as $entry) {
            if (is_array($entry) && isset($entry['zone_id'], $entry['charge'])) {
                $wanted[(int) $entry['zone_id']] = (int) $entry['charge'];
            }
        }

        $product->shippingCharges()->whereNotIn('shipping_zone_id', array_keys($wanted))->delete();

        foreach ($wanted as $zoneId => $charge) {
            $product->shippingCharges()->updateOrCreate(['shipping_zone_id' => $zoneId], ['charge' => $charge]);
        }

        $after = $this->shippingChargeSummary($product);

        // Its own table, so the product's own logging never sees it. A new
        // product's charges are part of its creation.
        if ($product->wasRecentlyCreated === false && $after !== $before) {
            $this->audit->record(
                ActivityLogName::Admin,
                'shipping_charges_updated',
                "Changed the delivery charges of {$product->name}",
                subject: $product,
                changes: ['old' => ['shipping_charges' => $before], 'attributes' => ['shipping_charges' => $after]],
            );
        }
    }

    /**
     * Zone name => charge in poisha, for the activity log.
     *
     * @return array<string, int>
     */
    protected function shippingChargeSummary(Product $product): array
    {
        $summary = [];

        foreach ($product->shippingCharges()->with('zone:id,name')->get() as $charge) {
            $summary[$charge->zone->name ?? "Zone {$charge->shipping_zone_id}"] = $charge->charge;
        }

        return $summary;
    }

    /**
     * @return list<string>
     */
    protected function additionalCategoryNames(Product $product): array
    {
        return array_values($product->additionalCategories()->pluck('categories.name')->map(static fn ($name): string => (string) $name)->all());
    }

    /**
     * @return list<string>
     */
    protected function tagNames(Product $product): array
    {
        return array_values($product->tags()->orderBy('tags.name')->pluck('tags.name')->all());
    }

    /**
     * Replace one type of hand-picked link with this list of product ids.
     *
     * @param  list<int>  $productIds
     */
    public function syncLinks(Product $product, ProductLinkType $type, array $productIds): void
    {
        $productIds = array_values(array_diff(array_unique($productIds), [$product->id]));

        DB::transaction(function () use ($product, $type, $productIds): void {
            $before = $this->linkedIds($product, $type);

            DB::table('product_links')->where('product_id', $product->id)->where('type', $type->value)->delete();

            DB::table('product_links')->insert(array_map(
                static fn (int $id, int $position): array => [
                    'product_id' => $product->id,
                    'linked_product_id' => $id,
                    'type' => $type->value,
                    'position' => $position,
                ],
                $productIds,
                array_keys($productIds),
            ));

            // Written by query, so the product's own logging never sees it.
            if ($productIds !== $before) {
                $this->audit->record(
                    ActivityLogName::Admin,
                    'product_links_updated',
                    "Changed the {$type->value} products of {$product->name}",
                    subject: $product,
                    changes: ['old' => [$type->value => $before], 'attributes' => [$type->value => $productIds]],
                );
            }
        });
    }

    /**
     * @return list<int>
     */
    protected function linkedIds(Product $product, ProductLinkType $type): array
    {
        return array_values(array_map('intval', DB::table('product_links')
            ->where('product_id', $product->id)
            ->where('type', $type->value)
            ->orderBy('position')
            ->pluck('linked_product_id')
            ->all()));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function fill(Product $product, array $data): void
    {
        $product->fill(Arr::only($data, self::ATTRIBUTES));

        if (array_key_exists('description', $data)) {
            $product->description = $this->sanitizer->clean(is_string($data['description']) ? $data['description'] : null);
        }

        if (isset($data['slug']) && is_string($data['slug']) && $data['slug'] !== '') {
            $product->slug = $this->slugs->unique(Product::class, $data['slug'], $product->id);
        } elseif (! $product->exists) {
            $product->slug = $this->slugs->unique(Product::class, $product->name);
        }

        if (isset($data['status'])) {
            $product->status = ProductStatus::from((string) $data['status']);
        }

        // First time on sale: this is what "newest" sorts by.
        if ($product->status === ProductStatus::Active && $product->published_at === null) {
            $product->published_at = now();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function syncRelations(Product $product, array $data, ?StockReason $stockReason): void
    {
        if (array_key_exists('tags', $data)) {
            $before = $this->tagNames($product);
            $product->tags()->sync($this->tagIds(array_values((array) $data['tags'])));
            $after = $this->tagNames($product);

            // A pivot, so the product's own logging never sees it. A new
            // product's tags are part of its creation.
            if ($product->wasRecentlyCreated === false && $after !== $before) {
                $this->audit->record(
                    ActivityLogName::Admin,
                    'tags_updated',
                    "Changed the tags of {$product->name}",
                    subject: $product,
                    changes: ['old' => ['tags' => $before], 'attributes' => ['tags' => $after]],
                );
            }
        }

        // Also re-checked when only the main category changes: a category
        // cannot be the main one and an extra one at the same time.
        if (array_key_exists('additional_category_ids', $data) || array_key_exists('category_id', $data)) {
            $this->syncAdditionalCategories($product, $data);
        }

        if (array_key_exists('shipping_charges', $data)) {
            $this->syncShippingCharges($product, array_values((array) ($data['shipping_charges'] ?? [])));
        }

        if (array_key_exists('main_image_id', $data)) {
            $this->media->sync($product, 'main', $this->ids([$data['main_image_id']]), 'main_image_id');
        }

        if (array_key_exists('gallery_image_ids', $data)) {
            $this->media->sync($product, 'gallery', $this->ids((array) $data['gallery_image_ids']), 'gallery_image_ids');
        }

        // Uploads placed inside the description are claimed, or the daily
        // prune of unattached uploads would delete them.
        if (array_key_exists('description', $data)) {
            $this->descriptionImages->sync($product);
        }

        if (array_key_exists('variants', $data)) {
            /** @var list<array<string, mixed>> $variants */
            $variants = array_values((array) $data['variants']);

            [$options, $choices] = $this->optionsFrom($data, $variants);
            $valueIds = $this->syncOptions($product, $options, $choices);
            $this->syncVariants($product, $variants, $valueIds, $stockReason);
        }

        $product->unsetRelations();
        $this->summary->refresh($product);
    }

    /**
     * The options and each variant's choice of values, in one shape whatever
     * form the payload used.
     *
     * The newer form sends `options` (each with its values) and a `values`
     * list on each variant. The older one names one `option_type_id` and puts
     * each variant's `value` and `unit` on the variant; it becomes a single
     * option whose values are the variants' values, in order.
     *
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>  $variants
     * @return array{0: list<array{option_type_id: int, values: list<array<string, mixed>>}>, 1: list<list<array<string, mixed>>>}
     */
    protected function optionsFrom(array $data, array $variants): array
    {
        if (array_key_exists('options', $data)) {
            $options = [];

            foreach (array_values((array) ($data['options'] ?? [])) as $option) {
                $option = (array) $option;
                $options[] = [
                    'option_type_id' => (int) $option['option_type_id'],
                    'values' => array_values(array_map(static fn ($value): array => (array) $value, (array) ($option['values'] ?? []))),
                ];
            }

            $choices = array_map(
                static fn (array $variant): array => array_values(array_map(static fn ($value): array => (array) $value, (array) ($variant['values'] ?? []))),
                $variants,
            );

            return [$options, $choices];
        }

        $optionTypeId = isset($data['option_type_id']) ? (int) $data['option_type_id'] : null;

        if ($optionTypeId === null) {
            return [[], array_fill(0, count($variants), [])];
        }

        $choices = array_map(
            static fn (array $variant): array => [['value' => $variant['value'] ?? '', 'unit' => $variant['unit'] ?? null]],
            $variants,
        );

        return [[['option_type_id' => $optionTypeId, 'values' => array_map(static fn (array $choice): array => $choice[0], $choices)]], $choices];
    }

    /**
     * Make the product's options and their values match, returning the option
     * value ids each variant is made of. Values are matched by their
     * normalised form ("5 KG" is "5kg"), so editing keeps ids - and the
     * filters and pictures hanging off them - stable.
     *
     * @param  list<array{option_type_id: int, values: list<array<string, mixed>>}>  $options
     * @param  list<list<array<string, mixed>>>  $choices
     * @return list<list<int>>
     */
    protected function syncOptions(Product $product, array $options, array $choices): array
    {
        $existing = $product->options()->get()->keyBy('option_type_id');
        $keptOptions = [];
        /** @var array<int, array<string, int>> $valueIds option position => normalised value => id */
        $valueIds = [];

        foreach ($options as $position => $data) {
            $option = $existing->get($data['option_type_id']) ?? new ProductOption(['product_id' => $product->id]);
            $option->option_type_id = $data['option_type_id'];
            $option->position = $position;
            $option->save();
            $keptOptions[] = $option->id;

            $existingValues = $option->values()->get()->keyBy('normalized');
            $kept = [];

            foreach ($data['values'] as $valuePosition => $value) {
                $text = trim((string) ($value['value'] ?? ''));
                $unit = isset($value['unit']) && trim((string) $value['unit']) !== '' ? trim((string) $value['unit']) : null;
                $normalized = ProductOptionValue::normalize($text, $unit);

                // The older form lists a value once per variant; keep the first.
                if (isset($valueIds[$position][$normalized])) {
                    continue;
                }

                $optionValue = $existingValues->get($normalized) ?? new ProductOptionValue([
                    'product_option_id' => $option->id,
                    'normalized' => $normalized,
                ]);

                $optionValue->fill([
                    'option_type_id' => $data['option_type_id'],
                    'value' => $text,
                    'unit' => $unit,
                    'position' => count($kept),
                ])->save();

                $valueIds[$position][$normalized] = $optionValue->id;
                $kept[] = $optionValue->id;

                if (array_key_exists('image_id', $value)) {
                    $this->media->sync($optionValue, 'image', $this->ids([$value['image_id']]), "options.{$position}.values.{$valuePosition}.image_id");
                }
            }

            $this->dropValues($option->values()->whereKeyNot($kept)->get());
        }

        foreach ($product->options()->whereKeyNot($keptOptions)->with('values')->get() as $gone) {
            $this->dropValues($gone->values);
            $gone->delete();
        }

        return array_map(static function (array $choice) use ($valueIds): array {
            $ids = [];

            foreach (array_values($choice) as $position => $value) {
                $normalized = ProductOptionValue::normalize(trim((string) ($value['value'] ?? '')), isset($value['unit']) && trim((string) $value['unit']) !== '' ? trim((string) $value['unit']) : null);

                if (isset($valueIds[$position][$normalized])) {
                    $ids[] = $valueIds[$position][$normalized];
                }
            }

            return $ids;
        }, $choices);
    }

    /**
     * Delete option values no longer offered. Their pictures are let go
     * first, so the daily prune of unattached uploads cleans them up.
     *
     * @param  iterable<ProductOptionValue>  $values
     */
    protected function dropValues(iterable $values): void
    {
        foreach ($values as $value) {
            $this->media->sync($value, 'image', [], 'options');
            $value->delete();
        }
    }

    /**
     * @param  list<array<string, mixed>>  $variants
     * @param  list<list<int>>  $valueIds
     *
     * @throws ValidationException
     */
    protected function syncVariants(Product $product, array $variants, array $valueIds, ?StockReason $stockReason): void
    {
        $existing = $product->variants()->get()->keyBy('id');
        $listed = [];

        foreach ($variants as $position => $data) {
            $id = isset($data['id']) ? (int) $data['id'] : null;

            if ($id !== null && ! $existing->has($id)) {
                throw ValidationException::withMessages([
                    "variants.{$position}.id" => ['This variant does not belong to the product.'],
                ]);
            }

            if ($id !== null) {
                $listed[] = $id;
            }
        }

        // Variants left out are deleted first, so a new variant may take over
        // the SKU of one it replaces. Soft deleted, like every delete: orders
        // will keep pointing at them.
        $existing->except($listed)->each(static fn (ProductVariant $variant) => $variant->delete());

        foreach ($variants as $position => $data) {
            $id = isset($data['id']) ? (int) $data['id'] : null;

            $variant = ($id !== null ? $existing->get($id) : null) ?? new ProductVariant;
            $isNew = ! $variant->exists;
            $variant->fill(Arr::only($data, [
                'sku', 'price', 'discount_price', 'cost_price', 'low_stock_threshold',
                'min_order_qty', 'max_order_qty', 'weight_grams', 'is_active',
            ]));
            $variant->product_id = $product->id;
            $variant->position = $position;
            $variant->is_default = $position === 0;
            $variant->save();

            // Stock never changes silently: the product form's count goes
            // through the ledger like any other change.
            if (array_key_exists('stock', $data)) {
                $this->stock->setTo(
                    $variant,
                    (int) $data['stock'],
                    $stockReason->type ?? ($isNew ? StockMovementType::Initial : StockMovementType::Adjustment),
                    $stockReason?->reference,
                    $stockReason->note ?? ($isNew ? 'Opening stock' : 'Edited in the product form'),
                );
            }

            $variant->optionValues()->sync($valueIds[$position] ?? []);

            if (array_key_exists('image_id', $data)) {
                $this->media->sync($variant, 'image', $this->ids([$data['image_id']]), "variants.{$position}.image_id");
            }
        }
    }

    /**
     * @param  list<mixed>  $names
     * @return list<int>
     */
    protected function tagIds(array $names): array
    {
        $ids = [];

        foreach ($names as $name) {
            $name = trim((string) $name);

            if ($name === '') {
                continue;
            }

            $slug = Str::slug($name) !== '' ? Str::slug($name) : md5($name);

            $ids[] = Tag::query()->firstOrCreate(['slug' => $slug], ['name' => $name])->id;
        }

        return array_values(array_unique($ids));
    }

    /**
     * Image ids from the payload, blanks dropped.
     *
     * @param  array<mixed>  $values
     * @return list<int>
     */
    protected function ids(array $values): array
    {
        return array_values(array_map('intval', array_filter($values, static fn (mixed $id): bool => is_numeric($id))));
    }

    protected function copySku(string $sku): string
    {
        $base = Str::limit($sku, 56, '').'-COPY';
        $candidate = $base;
        $suffix = 2;

        while (ProductVariant::query()->where('sku', $candidate)->exists()) {
            $candidate = "{$base}{$suffix}";
            $suffix++;
        }

        return $candidate;
    }
}
