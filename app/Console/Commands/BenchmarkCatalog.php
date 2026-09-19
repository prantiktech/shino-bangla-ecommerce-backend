<?php

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Times the storefront endpoints against whatever catalogue is in the
 * database, as a shopper would hit them: one cold request to fill the cache,
 * then the median of several warm ones.
 *
 * Seed a realistic catalogue first (see BenchmarkCatalogSeeder) in a scratch
 * database. Times are server-side only - no network, no TLS.
 */
#[Signature('catalog:benchmark {--runs=15 : Warm requests per endpoint}')]
#[Description('Time the storefront endpoints against the current catalogue')]
class BenchmarkCatalog extends Command
{
    public function handle(Kernel $kernel): int
    {
        $product = Product::query()->where('status', 'active')->whereHas('option')->inRandomOrder()->first();
        $category = Category::query()->whereNull('parent_id')->first();

        if ($product === null || $category === null) {
            $this->components->error('The catalogue is empty. Seed BenchmarkCatalogSeeder into a scratch database first.');

            return self::FAILURE;
        }

        $endpoints = [
            'Product list (newest)' => '/api/v1/products',
            'Product list, category + in stock' => "/api/v1/products?category={$category->slug}&in_stock=1",
            'Product list, price sort, page 20' => '/api/v1/products?sort=price_asc&page=20',
            'Search (English)' => '/api/v1/products?q=hex+bolt',
            'Search (Bangla)' => '/api/v1/products?q='.rawurlencode('অগ্নি নির্বাপক'),
            'Filter counts (facets)' => "/api/v1/products/facets?category={$category->slug}",
            'Live search suggestions' => '/api/v1/products/suggest?q='.rawurlencode('valve'),
            'Product page' => "/api/v1/products/{$product->slug}",
            'Category tree' => '/api/v1/categories',
        ];

        $rows = [];
        $runs = max(1, (int) $this->option('runs'));

        foreach ($endpoints as $label => $uri) {
            RateLimiter::clear('catalog:127.0.0.1');

            $cold = $this->time($kernel, $uri, $status);
            $warm = [];

            for ($run = 0; $run < $runs; $run++) {
                $warm[] = $this->time($kernel, $uri, $status);
            }

            sort($warm);

            $rows[] = [$label, $status, number_format($cold, 1), number_format($warm[intdiv(count($warm), 2)], 1), number_format((float) end($warm), 1)];
        }

        $this->table(['Endpoint', 'Status', 'Cold ms', 'Warm median ms', 'Warm max ms'], $rows);

        return self::SUCCESS;
    }

    protected function time(Kernel $kernel, string $uri, ?int &$status): float
    {
        $request = Request::create($uri, 'GET', server: ['HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => '127.0.0.1']);

        $started = hrtime(true);
        $response = $kernel->handle($request);
        $elapsed = (hrtime(true) - $started) / 1e6;

        $kernel->terminate($request, $response);
        $status = $response->getStatusCode();

        return $elapsed;
    }
}
