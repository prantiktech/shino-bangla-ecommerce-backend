<?php

namespace App\Services\Settings;

use App\Enums\SettingKey;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The store's own files - logo, favicon, invoice logo - kept on the API's
 * storage rather than sent to the media service, and stored as uploaded: a
 * favicon must stay an .ico, and an invoice logo is embedded into PDFs.
 */
class SystemAssets
{
    protected const string DIRECTORY = 'system';

    public function __construct(protected SettingsRepository $settings) {}

    /**
     * Store a new file for the setting, point the setting at it, and delete the
     * file it replaces.
     *
     * The file name is random so that browsers and CDNs, which cache the old
     * logo aggressively, pick up the new one immediately.
     *
     * @return array{old: array<string, mixed>, attributes: array<string, mixed>}
     */
    public function replace(SettingKey $key, UploadedFile $file): array
    {
        $previous = $this->settings->string($key);
        $extension = strtolower($file->guessExtension() ?? $file->getClientOriginalExtension());
        $name = Str::slug($key->value).'-'.Str::lower(Str::random(12)).'.'.$extension;

        $path = $this->disk()->putFileAs(self::DIRECTORY, $file, $name, 'public');
        $url = $this->disk()->url((string) $path);

        $changes = $this->settings->update([$key->value => $url]);

        if ($previous !== null) {
            $this->deleteByUrl($previous);
        }

        return $changes;
    }

    /**
     * Delete a file this class stored, identified by its public URL. URLs
     * pointing anywhere else are ignored, never followed.
     */
    protected function deleteByUrl(string $url): void
    {
        $prefix = rtrim($this->disk()->url(self::DIRECTORY), '/').'/';

        if (! str_starts_with($url, $prefix)) {
            return;
        }

        $name = basename(substr($url, strlen($prefix)));

        $this->disk()->delete(self::DIRECTORY.'/'.$name);
    }

    protected function disk(): Filesystem
    {
        return Storage::disk((string) config('media.drivers.local.disk', 'public'));
    }
}
