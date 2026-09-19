<?php

namespace Database\Factories;

use App\Models\Media;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Media>
 */
class MediaFactory extends Factory
{
    /**
     * An unattached upload stored by the local driver.
     *
     * @return array<model-property<Media>, mixed>
     */
    public function definition(): array
    {
        $path = 'media/'.now()->format('Y/m').'/'.Str::ulid()->toBase32();
        $base = rtrim((string) config('app.url'), '/').'/storage/'.$path;

        return [
            'driver' => 'local',
            'path' => $path,
            'url' => "{$base}/full.webp",
            'sizes' => [
                'thumb' => "{$base}/thumb.webp",
                'card' => "{$base}/card.webp",
                'full' => "{$base}/full.webp",
            ],
            'width' => 1600,
            'height' => 1200,
            'mime_type' => 'image/webp',
            'size_bytes' => fake()->numberBetween(20_000, 400_000),
            'alt' => null,
            'collection' => null,
            'position' => 0,
        ];
    }
}
