<?php

namespace App\Services\Catalog\Spreadsheet;

use App\Enums\ProductImportStatus;
use App\Enums\StockMovementType;
use App\Models\Brand;
use App\Models\Category;
use App\Models\OptionType;
use App\Models\Product;
use App\Models\ProductImport;
use App\Models\ProductOptionValue;
use App\Models\ProductVariant;
use App\Services\Catalog\ProductRules;
use App\Services\Catalog\ProductWriter;
use App\Services\Catalog\SlugGenerator;
use App\Services\Inventory\StockReason;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Throwable;

/**
 * Creates and updates products from a spreadsheet in the layout of
 * {@see ProductColumns}.
 *
 * A row is matched to an existing product by its SKU, then by the product's
 * slug; anything unmatched becomes a new product. A product's rows are
 * validated by the same rules as the back office form and saved together,
 * so one product with a mistake is refused while the rest of the file goes
 * in. Variants of an existing product that the file leaves out are kept.
 *
 * Categories must already exist (matched by slug or name). A brand that does
 * not exist yet is created.
 */
class ProductImporter
{
    public const int MAX_ROWS = 20_000;

    protected const int MAX_REPORTED_ERRORS = 1_000;

    /** @var array<string, int|null> */
    protected array $categories = [];

    /**
     * For the product being imported: payload variant index => file row.
     *
     * @var array<int, int>
     */
    protected array $variantRows = [];

    /** @var array<string, int> */
    protected array $brands = [];

    /** @var array<string, int> */
    protected array $optionTypes = [];

    public function __construct(
        protected ProductWriter $writer,
        protected SlugGenerator $slugs,
    ) {}

    public function run(ProductImport $import): void
    {
        $import->forceFill(['status' => ProductImportStatus::Processing, 'started_at' => now()])->save();

        try {
            $groups = $this->read($import);
        } catch (Throwable $exception) {
            report($exception);

            $import->forceFill([
                'status' => ProductImportStatus::Failed,
                'errors' => [['row' => 0, 'sku' => null, 'messages' => ['The file could not be read. Save it as .xlsx or UTF-8 .csv and try again.']]],
                'finished_at' => now(),
            ])->save();

            return;
        }

        $errors = [];
        $created = $updated = $failed = 0;
        $reason = new StockReason(StockMovementType::Import, "Import #{$import->id}", $import);

        foreach ($groups as $rows) {
            try {
                $this->importGroup($rows, $reason) ? $created++ : $updated++;
            } catch (ValidationException $exception) {
                $failed += count($rows);
                array_push($errors, ...$this->rowErrors($rows, $exception));
            } catch (Throwable $exception) {
                report($exception);
                $failed += count($rows);
                $errors[] = ['row' => (int) array_key_first($rows), 'sku' => null, 'messages' => ['This product could not be saved.']];
            }
        }

        $import->forceFill([
            'status' => ProductImportStatus::Completed,
            'products_created' => $created,
            'products_updated' => $updated,
            'rows_failed' => $failed,
            'errors' => array_slice($errors, 0, self::MAX_REPORTED_ERRORS),
            'finished_at' => now(),
        ])->save();

        Storage::disk('local')->delete($import->file_path);
    }

    /**
     * Read the file into products: row groups keyed by row number.
     *
     * @return list<array<int, array<string, string>>>
     */
    protected function read(ProductImport $import): array
    {
        $path = Storage::disk('local')->path($import->file_path);
        $reader = $this->reader($import->original_name);
        $reader->open($path);

        $headers = null;
        $groups = [];
        $total = 0;

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $number => $row) {
                /** @var Row $row */
                $cells = array_map(static fn ($value): string => trim(is_scalar($value) ? (string) $value : ''), $row->toArray());

                if ($headers === null) {
                    $headers = array_map(static fn (string $header): string => Str::snake(mb_strtolower(trim($header, " \u{FEFF}"))), $cells);

                    continue;
                }

                if (implode('', $cells) === '') {
                    continue;
                }

                if (++$total > self::MAX_ROWS) {
                    break 2;
                }

                $values = [];
                foreach ($headers as $index => $header) {
                    $values[$header] = $cells[$index] ?? '';
                }

                $key = mb_strtolower($values['slug'] ?? '') ?: mb_strtolower($values['name'] ?? '') ?: 'row-'.$number;
                $groups[$key][(int) $number] = $values;
            }

            break; // Only the first sheet.
        }

        $reader->close();
        $import->forceFill(['total_rows' => $total])->save();

        return array_values($groups);
    }

    /**
     * Save one product's rows. Returns true when a product was created.
     *
     * @param  array<int, array<string, string>>  $rows
     *
     * @throws ValidationException
     */
    protected function importGroup(array $rows, StockReason $reason): bool
    {
        /** @var array<string, string> $first */
        $first = reset($rows) ?: [];
        $product = $this->existingProduct($rows);
        $payload = $this->productPayload($first, $product === null);

        if (($first['option_2'] ?? '') !== '' || ($product !== null && $product->options->count() > 1)) {
            // Several options (Color and Size): every row is one combination.
            [$payload['options'], $payload['variants']] = $this->multiOptionPayload($rows, $product, $first);
        } else {
            // A file that names no option leaves an existing product's option
            // alone; a new product without one is sold in a single form.
            $optionName = $first['option'] ?? '';
            $payload['option_type_id'] = $optionName !== ''
                ? $this->optionTypeId($optionName)
                : $product?->option?->option_type_id;
            $payload['variants'] = $this->variantsPayload($rows, $product, $payload['option_type_id'] !== null);
        }

        $validator = Validator::make($payload, ProductRules::rules($payload, $product?->id, $product === null), [
            'category_id.required' => 'Category is required.',
            'category_id.exists' => 'Category not found. Use an existing category\'s slug or exact name.',
            'additional_category_ids.*.exists' => 'A category in "also_in" was not found. Use existing categories\' slugs or exact names, separated by commas.',
            'additional_category_ids.max' => 'A product can be shown in at most '.ProductRules::MAX_ADDITIONAL_CATEGORIES.' more categories.',
        ]);
        $validator->after(static fn ($validator) => ProductRules::check($validator, $payload));
        $data = $validator->validate();

        if ($product === null) {
            $this->writer->create($data, $reason);

            return true;
        }

        $this->writer->update($product, $data, $reason);

        return false;
    }

    /**
     * @param  array<int, array<string, string>>  $rows
     */
    protected function existingProduct(array $rows): ?Product
    {
        $skus = array_filter(array_column($rows, 'sku'));

        $productId = $skus === [] ? null : ProductVariant::query()->whereIn('sku', $skus)->value('product_id');

        if ($productId !== null) {
            return Product::query()->with(['option', 'options', 'variants.optionValues'])->where('id', $productId)->first();
        }

        $first = reset($rows) ?: [];
        $slug = $first['slug'] ?? '';

        return $slug === '' ? null : Product::query()->with(['option', 'options', 'variants.optionValues'])->where('slug', $slug)->first();
    }

    /**
     * Product-level fields from the first row. When updating, blank cells
     * leave the field as it is; when creating, required ones are required.
     *
     * @param  array<string, string>  $row
     * @return array<string, mixed>
     */
    protected function productPayload(array $row, bool $creating): array
    {
        $payload = [];
        $set = static function (string $key, mixed $value) use (&$payload, $creating): void {
            if ($value !== '' && $value !== null) {
                $payload[$key] = $value;
            } elseif ($creating) {
                $payload[$key] = null;
            }
        };

        $set('name', $row['name'] ?? '');
        $set('slug', $row['slug'] ?? '');
        $set('status', $row['status'] ?? '');
        $set('short_description', $row['short_description'] ?? '');
        $set('description', $row['description'] ?? '');
        $set('video_url', $row['video_url'] ?? '');
        $set('seo_title', $row['seo_title'] ?? '');
        $set('seo_description', $row['seo_description'] ?? '');
        $set('seo_keywords', $row['seo_keywords'] ?? '');

        if (($row['category'] ?? '') !== '' || $creating) {
            // An unknown category is sent as an id that cannot exist, so the
            // validator reports it rather than as merely "missing".
            $payload['category_id'] = ($row['category'] ?? '') === '' ? null : ($this->categoryId($row['category']) ?? -1);
        }

        if (($row['brand'] ?? '') !== '') {
            $payload['brand_id'] = $this->brandId($row['brand']);
        }

        // "Also show in" categories. Like `category`, an unknown one is sent
        // as an id that cannot exist, so the row reports it.
        if (($row['also_in'] ?? '') !== '') {
            $payload['additional_category_ids'] = array_values(array_unique(array_map(
                fn (string $reference): int => $this->categoryId($reference) ?? -1,
                array_values(array_filter(array_map('trim', explode(',', $row['also_in'])), static fn (string $part): bool => $part !== '')),
            )));
        }

        if (($row['tags'] ?? '') !== '') {
            $payload['tags'] = array_values(array_filter(array_map('trim', explode(',', $row['tags']))));
        }

        foreach (ProductColumns::FLAGS as $flag) {
            if (($row[$flag] ?? '') !== '') {
                $payload['is_'.$flag] = ProductColumns::toBool($row[$flag]);
            }
        }

        if ($creating) {
            $payload = array_filter($payload, static fn (mixed $value): bool => $value !== null) + ['name' => null, 'category_id' => null];
        }

        return $payload;
    }

    /**
     * The product's full set of variants: those already saved, with the
     * file's rows laid over them by SKU, and new SKUs appended.
     *
     * @param  array<int, array<string, string>>  $rows
     * @return list<array<string, mixed>>
     */
    protected function variantsPayload(array $rows, ?Product $product, bool $hasOption): array
    {
        $variants = [];

        foreach ($product->variants ?? [] as $variant) {
            $value = $variant->optionValues->first();
            $variants[mb_strtolower($variant->sku)] = array_filter([
                'id' => $variant->id,
                'sku' => $variant->sku,
                'value' => $hasOption ? $value?->value : null,
                'unit' => $hasOption ? $value?->unit : null,
                'price' => $variant->price,
                'discount_price' => $variant->discount_price,
                'cost_price' => $variant->cost_price,
                'low_stock_threshold' => $variant->low_stock_threshold,
                'min_order_qty' => $variant->min_order_qty,
                'max_order_qty' => $variant->max_order_qty,
                'weight_grams' => $variant->weight_grams,
                'is_active' => $variant->is_active,
            ], static fn (mixed $value): bool => $value !== null);
        }

        $touched = [];

        foreach ($rows as $number => $row) {
            $key = mb_strtolower($row['sku'] ?? '');
            $touched[$key] = $number;
            $variant = $variants[$key] ?? ['sku' => $row['sku'] ?? ''];

            foreach (['value', 'unit'] as $field) {
                if (($row[$field] ?? '') !== '') {
                    $variant[$field] = $row[$field];
                }
            }

            $variant = $this->withNumbers($variant, $row);

            if (! $hasOption) {
                unset($variant['value'], $variant['unit']);
            }

            $variants[$key] = $variant;
        }

        $this->variantRows = [];
        foreach (array_keys($variants) as $index => $key) {
            if (isset($touched[$key])) {
                $this->variantRows[$index] = $touched[$key];
            }
        }

        return array_values($variants);
    }

    /**
     * A row's prices (taka to poisha) and quantities laid over a variant.
     *
     * @param  array<string, mixed>  $variant
     * @param  array<string, string>  $row
     * @return array<string, mixed>
     */
    protected function withNumbers(array $variant, array $row): array
    {
        foreach (ProductColumns::MONEY as $field) {
            if (($row[$field] ?? '') !== '') {
                $variant[$field] = ProductColumns::toPoisha($row[$field]) ?? $row[$field];
            }
        }

        foreach (['stock', 'low_stock_threshold', 'min_order_qty', 'max_order_qty', 'weight_grams'] as $field) {
            if (($row[$field] ?? '') !== '') {
                $variant[$field] = is_numeric($row[$field]) ? (int) $row[$field] : $row[$field];
            }
        }

        return $variant;
    }

    /**
     * Options and variants for a product with several options. The option
     * names come from the first row (`option`, `option_2`, `option_3`), or
     * the product's own when a column is blank; each row gives its variant's
     * value for each, laid over the saved variant with that SKU. An option's
     * values are those its variants use, in order. Pictures of option values
     * are kept: a spreadsheet does not carry them.
     *
     * @param  array<int, array<string, string>>  $rows
     * @param  array<string, string>  $first
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    protected function multiOptionPayload(array $rows, ?Product $product, array $first): array
    {
        $typeIds = [];

        foreach (ProductColumns::OPTION_COLUMNS as $index => [$nameColumn]) {
            $name = $first[$nameColumn] ?? '';
            $typeId = $name !== '' ? $this->optionTypeId($name) : $product?->options->get($index)?->option_type_id;

            if ($typeId === null) {
                break;
            }

            $typeIds[] = (int) $typeId;
        }

        $variants = [];

        foreach ($product->variants ?? [] as $variant) {
            $variants[mb_strtolower($variant->sku)] = array_filter([
                'id' => $variant->id,
                'sku' => $variant->sku,
                'values' => $variant->optionValues->map(static fn ($value): array => ['value' => $value->value, 'unit' => $value->unit])->values()->all(),
                'price' => $variant->price,
                'discount_price' => $variant->discount_price,
                'cost_price' => $variant->cost_price,
                'low_stock_threshold' => $variant->low_stock_threshold,
                'min_order_qty' => $variant->min_order_qty,
                'max_order_qty' => $variant->max_order_qty,
                'weight_grams' => $variant->weight_grams,
                'is_active' => $variant->is_active,
            ], static fn (mixed $value): bool => $value !== null);
        }

        $touched = [];

        foreach ($rows as $number => $row) {
            $key = mb_strtolower($row['sku'] ?? '');
            $touched[$key] = $number;
            $variant = $variants[$key] ?? ['sku' => $row['sku'] ?? '', 'values' => []];

            foreach (ProductColumns::OPTION_COLUMNS as $index => [, $valueColumn, $unitColumn]) {
                if ($index < count($typeIds) && ($row[$valueColumn] ?? '') !== '') {
                    $variant['values'][$index] = ['value' => $row[$valueColumn], 'unit' => ($row[$unitColumn] ?? '') !== '' ? $row[$unitColumn] : null];
                }
            }

            $variants[$key] = $this->withNumbers($variant, $row);
        }

        $options = [];

        foreach ($typeIds as $index => $typeId) {
            $values = [];

            foreach ($variants as $variant) {
                $value = $variant['values'][$index] ?? null;

                if (is_array($value)) {
                    $values[ProductOptionValue::normalize((string) $value['value'], isset($value['unit']) ? (string) $value['unit'] : null)] ??= $value;
                }
            }

            $options[] = ['option_type_id' => $typeId, 'values' => array_values($values)];
        }

        $this->variantRows = [];
        foreach (array_keys($variants) as $index => $key) {
            if (isset($touched[$key])) {
                $this->variantRows[$index] = $touched[$key];
            }

            ksort($variants[$key]['values']);
            $variants[$key]['values'] = array_values($variants[$key]['values']);
        }

        return [$options, array_values($variants)];
    }

    /**
     * Turn validation messages into per-row errors, so the person fixing the
     * file knows which line to look at.
     *
     * @param  array<int, array<string, string>>  $rows
     * @return list<array{row: int, sku: string|null, messages: list<string>}>
     */
    protected function rowErrors(array $rows, ValidationException $exception): array
    {
        $rowNumbers = array_keys($rows);
        $byRow = [];

        foreach ($exception->errors() as $field => $messages) {
            $row = $rowNumbers[0];

            if (preg_match('/^variants\.(\d+)\./', $field, $matches) === 1) {
                $row = $this->variantRows[(int) $matches[1]] ?? $row;
            }

            foreach ($messages as $message) {
                $byRow[$row][] = $message;
            }
        }

        $errors = [];
        foreach ($byRow as $row => $messages) {
            $errors[] = ['row' => $row, 'sku' => ($rows[$row]['sku'] ?? '') !== '' ? $rows[$row]['sku'] : null, 'messages' => array_values(array_unique($messages))];
        }

        return $errors;
    }

    /**
     * A category by slug or exact name (any case), or null.
     */
    protected function categoryId(string $reference): ?int
    {
        $key = mb_strtolower($reference);

        if (! array_key_exists($key, $this->categories)) {
            $id = Category::query()->where('slug', $reference)->value('id')
                ?? Category::query()->whereRaw('lower(name) = ?', [$key])->value('id');

            $this->categories[$key] = $id === null ? null : (int) $id;
        }

        return $this->categories[$key];
    }

    protected function brandId(string $reference): int
    {
        $key = mb_strtolower($reference);

        if (isset($this->brands[$key])) {
            return $this->brands[$key];
        }

        $id = Brand::query()->where('slug', $reference)->value('id')
            ?? Brand::query()->whereRaw('lower(name) = ?', [$key])->value('id');

        if ($id === null) {
            $brand = new Brand(['name' => $reference, 'is_active' => true]);
            $brand->slug = $this->slugs->unique(Brand::class, $reference);
            $brand->save();
            $id = $brand->id;
        }

        return $this->brands[$key] = (int) $id;
    }

    protected function optionTypeId(string $name): int
    {
        $key = mb_strtolower($name);

        return $this->optionTypes[$key] ??= (int) (
            OptionType::query()->whereRaw('lower(name) = ?', [$key])->value('id')
            ?? OptionType::query()->create(['name' => $name])->id
        );
    }

    /**
     * The concrete readers are named rather than the shared interface, which
     * is generic over its own iterator type and says nothing useful here.
     */
    protected function reader(string $filename): CsvReader|XlsxReader
    {
        return str_ends_with(mb_strtolower($filename), '.csv') ? new CsvReader : new XlsxReader;
    }
}
