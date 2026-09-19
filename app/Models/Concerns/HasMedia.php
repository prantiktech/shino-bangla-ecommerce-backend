<?php

namespace App\Models\Concerns;

use App\Models\Media;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;

/**
 * Images attached to a model, grouped into named collections: a brand's
 * `logo`, a product's `gallery`.
 */
trait HasMedia
{
    /**
     * @return MorphMany<Media, $this>
     */
    public function media(): MorphMany
    {
        return $this->morphMany(Media::class, 'model')->orderBy('position');
    }

    /**
     * @return MorphOne<Media, $this>
     */
    protected function mediaOne(string $collection): MorphOne
    {
        return $this->morphOne(Media::class, 'model')->where('collection', $collection);
    }

    /**
     * @return MorphMany<Media, $this>
     */
    protected function mediaMany(string $collection): MorphMany
    {
        return $this->morphMany(Media::class, 'model')->where('collection', $collection)->orderBy('position');
    }
}
