<?php

namespace App\Observers;

use App\Enums\CacheNamespace;
use App\Services\Cache\CacheVersion;

/**
 * Invalidates cached pages and FAQs when staff edit them.
 */
class ContentCacheObserver
{
    public function __construct(protected CacheVersion $versions) {}

    public function saved(): void
    {
        $this->versions->bump(CacheNamespace::Content);
    }

    public function deleted(): void
    {
        $this->versions->bump(CacheNamespace::Content);
    }

    public function restored(): void
    {
        $this->versions->bump(CacheNamespace::Content);
    }
}
