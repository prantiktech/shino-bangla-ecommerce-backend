<?php

namespace App\Services\Catalog\Spreadsheet;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Builder;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\WriterInterface;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

/**
 * Writes products to a CSV or Excel file in the import layout, streaming
 * them in chunks so a 10,000-product export never holds the catalogue in
 * memory.
 */
class ProductExporter
{
    /**
     * Write the products the query selects to a file, returning its path.
     *
     * @param  Builder<Product>  $products
     */
    public function export(Builder $products, string $format, string $path): string
    {
        $writer = $this->writer($format);
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(ProductColumns::HEADERS));

        $products
            ->with(['category:id,slug', 'additionalCategories', 'brand:id,slug', 'tags:id,name', 'options.optionType', 'variants.optionValues'])
            ->orderBy('id')
            ->chunkById(500, function ($chunk) use ($writer): void {
                /** @var iterable<Product> $chunk */
                foreach ($chunk as $product) {
                    foreach ($product->variants as $variant) {
                        $writer->addRow(Row::fromValues($this->row($product, $variant)));
                    }
                }
            });

        $writer->close();

        return $path;
    }

    /**
     * A blank file with the headers and two example rows: a bolt sold in one
     * form, and an extinguisher sold in two weights.
     */
    public function template(string $format, string $path): string
    {
        $writer = $this->writer($format);
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(ProductColumns::HEADERS));

        $example = static fn (array $values): array => array_map(
            static fn (string $header): string => $values[$header] ?? '',
            ProductColumns::HEADERS,
        );

        $writer->addRows([
            Row::fromValues($example([
                'name' => 'M8 Hex Bolt', 'slug' => 'm8-hex-bolt', 'category' => 'fasteners', 'brand' => 'Acme',
                'status' => 'active', 'sku' => 'BOLT-M8', 'price' => '12.50', 'stock' => '500', 'tags' => 'bolt, steel',
            ])),
            Row::fromValues($example([
                'name' => 'CO2 Fire Extinguisher', 'slug' => 'co2-fire-extinguisher', 'category' => 'fire-safety',
                'status' => 'active', 'option' => 'Weight', 'value' => '2', 'unit' => 'kg', 'sku' => 'FE-CO2-2',
                'price' => '3500', 'stock' => '12', 'featured' => 'yes',
            ])),
            Row::fromValues($example([
                'name' => 'CO2 Fire Extinguisher', 'slug' => 'co2-fire-extinguisher', 'option' => 'Weight',
                'value' => '5', 'unit' => 'kg', 'sku' => 'FE-CO2-5', 'price' => '7200', 'discount_price' => '6900', 'stock' => '4',
            ])),
        ]);

        $writer->close();

        return $path;
    }

    /**
     * @return list<string>
     */
    protected function row(Product $product, ProductVariant $variant): array
    {
        $values = $variant->optionValues->values();
        $value = $values->get(0);

        $cells = [
            'name' => $product->name,
            'slug' => $product->slug,
            'category' => $product->category->slug ?? '',
            'brand' => $product->brand->slug ?? '',
            'status' => $product->status->value,
            'option' => $product->options->get(0)?->optionType->name ?? '',
            'value' => $value->value ?? '',
            'unit' => $value->unit ?? '',
            'sku' => $variant->sku,
            'price' => ProductColumns::toTaka($variant->price),
            'discount_price' => ProductColumns::toTaka($variant->discount_price),
            'cost_price' => ProductColumns::toTaka($variant->cost_price),
            'stock' => (string) $variant->stock,
            'low_stock_threshold' => (string) ($variant->low_stock_threshold ?? ''),
            'min_order_qty' => (string) $variant->min_order_qty,
            'max_order_qty' => (string) ($variant->max_order_qty ?? ''),
            'weight_grams' => (string) ($variant->weight_grams ?? ''),
            'short_description' => $product->short_description ?? '',
            'description' => $product->description ?? '',
            'tags' => $product->tags->pluck('name')->implode(', '),
            'also_in' => $product->additionalCategories->pluck('slug')->implode(', '),
            'video_url' => $product->video_url ?? '',
            'featured' => $product->is_featured ? 'yes' : 'no',
            'trending' => $product->is_trending ? 'yes' : 'no',
            'new_arrival' => $product->is_new_arrival ? 'yes' : 'no',
            'best_seller' => $product->is_best_seller ? 'yes' : 'no',
            'seo_title' => $product->seo_title ?? '',
            'seo_description' => $product->seo_description ?? '',
            'seo_keywords' => $product->seo_keywords ?? '',
            'option_2' => $product->options->get(1)?->optionType->name ?? '',
            'value_2' => $values->get(1)->value ?? '',
            'unit_2' => $values->get(1)->unit ?? '',
            'option_3' => $product->options->get(2)?->optionType->name ?? '',
            'value_3' => $values->get(2)->value ?? '',
            'unit_3' => $values->get(2)->unit ?? '',
        ];

        return array_map(static fn (string $header): string => $cells[$header], ProductColumns::HEADERS);
    }

    protected function writer(string $format): WriterInterface
    {
        return $format === 'csv' ? new CsvWriter : new XlsxWriter;
    }
}
