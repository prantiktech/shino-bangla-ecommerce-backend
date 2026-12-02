<?php

namespace App\Services\Catalog;

use App\Models\Media;
use App\Models\Product;
use App\Services\Media\MediaAttacher;

/**
 * Keeps the images placed inside a product's description.
 *
 * The back office uploads an image and writes its address into the
 * description HTML. Nothing else claims that upload, so without this the
 * daily prune of unattached uploads would delete it and leave a broken image
 * in the text. Here every upload the description shows is attached to the
 * product's "description" collection, and one taken out of the text is let go
 * to be pruned like any other.
 *
 * Only this shop's own uploads are claimed: an image from another website, or
 * one already belonging to some other record, is left in the text untouched.
 */
class DescriptionImages
{
    public const COLLECTION = 'description';

    public function __construct(protected MediaAttacher $media) {}

    public function sync(Product $product): void
    {
        $addresses = $this->addresses($product->description);
        $ids = [];

        if ($addresses !== []) {
            $ids = Media::query()
                ->whereIn('url', $addresses)
                ->where(function ($query) use ($product): void {
                    $query->whereNull('model_id')->orWhere(function ($query) use ($product): void {
                        $query->where('model_type', $product->getMorphClass())
                            ->where('model_id', $product->getKey())
                            ->where('collection', self::COLLECTION);
                    });
                })
                ->orderBy('id')
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
        }

        $this->media->sync($product, self::COLLECTION, array_values($ids), 'description');
    }

    /**
     * The `src` of every image in the HTML, as plain addresses.
     *
     * @return list<string>
     */
    protected function addresses(?string $html): array
    {
        if ($html === null || ! str_contains($html, '<img')) {
            return [];
        }

        preg_match_all('/<img\b[^>]*?\bsrc\s*=\s*(["\'])(.*?)\1/is', $html, $matches);

        return array_values(array_unique(array_map(
            static fn (string $src): string => html_entity_decode($src, ENT_QUOTES | ENT_HTML5),
            $matches[2],
        )));
    }
}
