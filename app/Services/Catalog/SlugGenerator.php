<?php

namespace App\Services\Catalog;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * URL slugs that are unique among the records that are not deleted.
 *
 * Bangla names are transliterated ("অগ্নি নির্বাপক" becomes
 * "ogni-nirwapk"), so every name yields a usable slug.
 */
class SlugGenerator
{
    /**
     * @param  class-string<Model>  $model
     */
    public function unique(string $model, string $source, ?int $ignoreId = null): string
    {
        $base = Str::limit(Str::slug($source), 180, '');

        if ($base === '') {
            $base = Str::lower(Str::random(8));
        }

        $candidate = $base;
        $suffix = 2;

        // toBase() keeps the soft-delete scope, so deleted records' slugs are
        // free to reuse, matching the `live_slug` unique index.
        while ($model::query()
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->toBase()
            ->where('slug', $candidate)
            ->exists()
        ) {
            $candidate = "{$base}-{$suffix}";
            $suffix++;
        }

        return $candidate;
    }
}
