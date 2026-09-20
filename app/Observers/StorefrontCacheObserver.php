<?php

namespace App\Observers;

use App\Enums\CacheNamespace;
use App\Services\Cache\CacheVersion;

/**
 * Invalidates the cached home page whenever anything it is built from changes:
 * a banner, a section, or which items a section holds.
 *
 * The home page is served from one cached document, so an owner who reorders
 * their sections expects the shop to show it at once.
 */
class StorefrontCacheObserver
{
    public function __construct(protected CacheVersion $versions) {}

    public function saved(): void
    {
        $this->versions->bump(CacheNamespace::Storefront);
    }

    public function deleted(): void
    {
        $this->versions->bump(CacheNamespace::Storefront);
    }

    public function restored(): void
    {
        $this->versions->bump(CacheNamespace::Storefront);
    }
}
