<?php

namespace App\Services\Media;

/**
 * What a media driver reports back after storing a file: the links to it, and
 * enough about the image for the frontend to reserve space before it loads.
 */
final readonly class StoredMedia
{
    /**
     * @param  string  $path  driver-specific location, used to delete it later
     * @param  string  $url  the canonical, largest link
     * @param  array<string, string>  $sizes  rendition name => link
     */
    public function __construct(
        public string $driver,
        public string $path,
        public string $url,
        public array $sizes,
        public ?int $width,
        public ?int $height,
        public string $mimeType,
        public int $sizeBytes,
    ) {}
}
