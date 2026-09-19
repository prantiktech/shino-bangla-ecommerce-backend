<?php

namespace App\Services\Media;

use App\Models\Media;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Attaches uploaded images to the record they belong to.
 *
 * An image belongs to one record. Attaching one already used elsewhere is
 * refused, since removing it there would silently strip it from here too.
 */
class MediaAttacher
{
    /**
     * Make these uploads, in this order, the whole of the owner's collection.
     *
     * Images dropped from the collection become unattached again and are
     * cleaned up by the daily prune.
     *
     * @param  list<int>  $mediaIds
     *
     * @throws ValidationException
     */
    public function sync(Model $owner, string $collection, array $mediaIds, string $field): void
    {
        $mediaIds = array_values(array_unique($mediaIds));
        $morphType = $owner->getMorphClass();
        $ownerKey = $owner->getKey();

        $uploads = Media::query()->whereKey($mediaIds)->get()->keyBy('id');

        foreach ($mediaIds as $id) {
            $media = $uploads->get($id);

            $belongsHere = $media !== null
                && ($media->model_id === null
                    || ($media->model_type === $morphType && $media->model_id === $ownerKey && $media->collection === $collection));

            if (! $belongsHere) {
                throw ValidationException::withMessages([
                    $field => ['That image does not exist or is already used elsewhere. Upload it again.'],
                ]);
            }
        }

        Media::query()
            ->where('model_type', $morphType)
            ->where('model_id', $ownerKey)
            ->where('collection', $collection)
            ->whereKeyNot($mediaIds)
            ->update(['model_type' => null, 'model_id' => null, 'collection' => null, 'position' => 0]);

        foreach ($mediaIds as $position => $id) {
            $uploads->get($id)?->forceFill([
                'model_type' => $morphType,
                'model_id' => $ownerKey,
                'collection' => $collection,
                'position' => $position,
            ])->save();
        }
    }

    /**
     * Give a copy of a record the same images. The copies point at the same
     * files; nothing is re-uploaded.
     */
    public function copy(Model $from, Model $to): void
    {
        Media::query()
            ->where('model_type', $from->getMorphClass())
            ->where('model_id', $from->getKey())
            ->get()
            ->each(static function (Media $media) use ($to): void {
                $copy = $media->replicate();
                $copy->forceFill(['model_type' => $to->getMorphClass(), 'model_id' => $to->getKey()])->save();
            });
    }
}
