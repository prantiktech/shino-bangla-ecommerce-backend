<?php

namespace App\Observers;

use App\Enums\CacheNamespace;
use App\Services\Cache\CacheVersion;

/**
 * Invalidates everything the storefront caches from the catalogue whenever a
 * brand, category, product or variant changes.
 *
 * Model events do not fire for query-builder updates, so bulk operations that
 * bypass the models must call {@see CacheVersion::bump()} themselves.
 */
class CatalogCacheObserver
{
    public function __construct(protected CacheVersion $versions) {}

    public function saved(): void
    {
        $this->versions->bump(CacheNamespace::Catalog);
    }

    public function deleted(): void
    {
        $this->versions->bump(CacheNamespace::Catalog);
    }

    public function restored(): void
    {
        $this->versions->bump(CacheNamespace::Catalog);
    }
}
