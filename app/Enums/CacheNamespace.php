<?php

namespace App\Enums;

/**
 * Groups of cached data that are invalidated together.
 *
 * Every cache key built through {@see \App\Services\Cache\CacheVersion} embeds
 * the current version of the namespaces it depends on. Bumping a namespace
 * makes all of those keys unreachable at once, which is how an edit in the
 * back office reaches the storefront without the cache store supporting tags.
 */
enum CacheNamespace: string
{
    case Catalog = 'catalog';
    case Storefront = 'storefront';
    case Content = 'content';
    case Settings = 'settings';
    case Shipping = 'shipping';
}
