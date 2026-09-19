<?php

namespace App\Services\Media;

use App\Exceptions\MediaInvalidException;
use Illuminate\Http\UploadedFile;

/**
 * A place images are stored.
 *
 * The application never reads image bytes back: it keeps the links a driver
 * returns and hands them to the frontend. That is what lets an external media
 * service replace local storage by implementing this interface alone.
 */
interface MediaStorage
{
    /**
     * The driver's name, recorded on each upload so it can later be deleted
     * through the same driver even after the default has changed.
     */
    public function name(): string;

    /**
     * Store an uploaded image and return its links.
     *
     * @throws MediaInvalidException when the file cannot be read as an image
     */
    public function store(UploadedFile $file): StoredMedia;

    /**
     * Remove a stored image and every rendition of it.
     */
    public function delete(string $path): void;
}
