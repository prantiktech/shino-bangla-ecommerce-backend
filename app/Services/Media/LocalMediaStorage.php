<?php

namespace App\Services\Media;

use App\Exceptions\MediaInvalidException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Config;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\Exceptions\DecoderException;
use Intervention\Image\ImageManager;

/**
 * Stores images on a local filesystem disk, as resized WebP copies.
 *
 * The original upload is decoded and re-encoded rather than stored as-is. That
 * keeps page weight down - a product list loads the 600px card, not a 4MB
 * photo - and it discards anything riding along in the file: EXIF data such as
 * the GPS position of the phone that took it, or a payload disguised as an
 * image. The original bytes are never written to disk.
 */
class LocalMediaStorage implements MediaStorage
{
    /**
     * @param  array<string, int>  $sizes  rendition name => longest edge in pixels
     */
    public function __construct(
        protected string $disk,
        protected string $directory,
        protected array $sizes,
        protected int $quality,
    ) {}

    public function name(): string
    {
        return 'local';
    }

    public function store(UploadedFile $file): StoredMedia
    {
        $manager = new ImageManager(new GdDriver(new Config(
            autoOrientation: true,
            decodeAnimation: false,
            strip: true,
        )));

        try {
            $image = $manager->decodePath($file->getRealPath());
        } catch (DecoderException $exception) {
            throw new MediaInvalidException($exception);
        }

        $path = $this->directory.'/'.now()->format('Y/m').'/'.Str::ulid()->toBase32();
        $encoder = new WebpEncoder(quality: $this->quality, strip: true);
        $sizes = [];
        $largest = null;

        foreach ($this->sizes as $name => $edge) {
            $rendition = (clone $image)->scaleDown($edge, $edge);
            $encoded = $rendition->encode($encoder);
            $filename = "{$path}/{$name}.webp";

            $this->filesystem()->put($filename, $encoded->toString());

            $sizes[$name] = $this->filesystem()->url($filename);

            if ($largest === null || $edge > $largest['edge']) {
                $largest = [
                    'edge' => $edge,
                    'url' => $sizes[$name],
                    'width' => $rendition->width(),
                    'height' => $rendition->height(),
                    'bytes' => $encoded->size(),
                ];
            }
        }

        if ($largest === null) {
            throw new MediaInvalidException;
        }

        return new StoredMedia(
            driver: $this->name(),
            path: $path,
            url: $largest['url'],
            sizes: $sizes,
            width: $largest['width'],
            height: $largest['height'],
            mimeType: 'image/webp',
            sizeBytes: $largest['bytes'],
        );
    }

    public function delete(string $path): void
    {
        // Every rendition of an upload shares one directory, so removing it
        // removes them all - including any a later size configuration added.
        $this->filesystem()->deleteDirectory($path);
    }

    protected function filesystem(): Filesystem
    {
        return Storage::disk($this->disk);
    }
}
