<?php

namespace App\Models;

use Database\Factories\MediaFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An uploaded image: the links to it, not the file.
 *
 * Uploads start unattached and are claimed by the product, category, banner or
 * review they belong to when that record is saved.
 *
 * Deleting one through the API only marks it deleted; its files stay, so the
 * record and the image remain available should they be needed again.
 *
 * @property int $id
 * @property string $driver
 * @property string $path
 * @property string $url
 * @property array<string, string> $sizes
 * @property int|null $width
 * @property int|null $height
 * @property string $mime_type
 * @property int $size_bytes
 * @property string|null $alt
 * @property string|null $model_type
 * @property int|null $model_id
 * @property string|null $collection
 * @property int $position
 * @property int|null $uploaded_by
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 */
#[Fillable([
    'driver', 'path', 'url', 'sizes', 'width', 'height', 'mime_type', 'size_bytes',
    'alt', 'collection', 'position', 'uploaded_by',
])]
class Media extends Model
{
    /** @use HasFactory<MediaFactory> */
    use HasFactory, SoftDeletes;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sizes' => 'array',
            'width' => 'integer',
            'height' => 'integer',
            'size_bytes' => 'integer',
            'position' => 'integer',
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function model(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /**
     * Uploads nothing has claimed.
     *
     * @param  Builder<Media>  $query
     */
    public function scopeUnattached(Builder $query): void
    {
        $query->whereNull('model_id');
    }
}
