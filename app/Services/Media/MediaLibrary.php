<?php

namespace App\Services\Media;

use App\Enums\ActivityLogName;
use App\Models\Media;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Uploads and removes catalogue images, keeping the stored files and the
 * `media` rows that point at them in step.
 */
class MediaLibrary
{
    public function __construct(
        protected MediaManager $drivers,
        protected AuditLogger $audit,
    ) {}

    /**
     * Store an upload through the default driver and record its links.
     *
     * The row is written after the file, and the file removed again if the row
     * cannot be: an orphaned file costs disk space forever, whereas the reverse
     * - a row pointing at nothing - would show customers a broken image.
     */
    public function upload(UploadedFile $file, User $uploader, ?string $alt = null): Media
    {
        $driver = $this->drivers->driver();
        $stored = $driver->store($file);

        try {
            $media = Media::create([
                'driver' => $stored->driver,
                'path' => $stored->path,
                'url' => $stored->url,
                'sizes' => $stored->sizes,
                'width' => $stored->width,
                'height' => $stored->height,
                'mime_type' => $stored->mimeType,
                'size_bytes' => $stored->sizeBytes,
                'alt' => $alt,
                'uploaded_by' => $uploader->getKey(),
            ]);
        } catch (Throwable $exception) {
            $driver->delete($stored->path);

            throw $exception;
        }

        $this->audit->record(
            ActivityLogName::Admin,
            'created',
            'Uploaded an image',
            subject: $media,
            properties: ['url' => $media->url],
            causer: $uploader,
        );

        return $media;
    }

    /**
     * Remove an image everywhere: its files, through the driver that stored
     * them, and its row.
     */
    public function delete(Media $media, ?User $actor = null): void
    {
        $this->drivers->driver($media->driver)->delete($media->path);

        $media->delete();

        if ($actor !== null) {
            $this->audit->record(
                ActivityLogName::Admin,
                'deleted',
                'Deleted an image',
                subject: $media,
                properties: ['url' => $media->url],
                causer: $actor,
            );
        }
    }

    /**
     * Delete uploads nothing claimed within the grace period - images picked
     * in a form that was then abandoned.
     *
     * @return int the number removed
     */
    public function pruneUnattached(Carbon $olderThan): int
    {
        $removed = 0;

        Media::query()
            ->unattached()
            ->where('created_at', '<', $olderThan)
            ->chunkById(100, function ($uploads) use (&$removed): void {
                foreach ($uploads as $media) {
                    $this->delete($media);
                    $removed++;
                }
            });

        return $removed;
    }
}
