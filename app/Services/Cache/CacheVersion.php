<?php

namespace App\Services\Cache;

use App\Enums\CacheNamespace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Versioned cache namespaces: invalidation without cache tags.
 *
 * The database cache store used in development has no tags, and deleting every
 * key a change might affect is guesswork. Instead each namespace has a counter,
 * and cache keys embed the counters they depend on. Bumping a counter makes
 * every key built on the old value unreachable at once; those entries then
 * expire on their own TTL.
 */
class CacheVersion
{
    /**
     * The namespace's current version.
     */
    public function current(CacheNamespace $namespace): int
    {
        $version = Cache::get($this->counterKey($namespace));

        return is_numeric($version) ? (int) $version : 1;
    }

    /**
     * Invalidate everything cached under these namespaces.
     *
     * Deferred until the surrounding transaction commits. Bumping inside it
     * would let a concurrent request rebuild the cache from data that is about
     * to be rolled back - or, just as bad, from the old data before the commit.
     */
    public function bump(CacheNamespace ...$namespaces): void
    {
        DB::afterCommit(function () use ($namespaces): void {
            foreach ($namespaces as $namespace) {
                $key = $this->counterKey($namespace);

                if (! Cache::has($key)) {
                    Cache::forever($key, 1);
                }

                Cache::increment($key);
            }
        });
    }

    /**
     * A cache key that changes whenever any of the given namespaces is bumped.
     */
    public function key(string $name, CacheNamespace ...$namespaces): string
    {
        $parts = [$name];

        foreach ($namespaces as $namespace) {
            $parts[] = $namespace->value.$this->current($namespace);
        }

        return implode(':', $parts);
    }

    protected function counterKey(CacheNamespace $namespace): string
    {
        return 'cache-version:'.$namespace->value;
    }
}
