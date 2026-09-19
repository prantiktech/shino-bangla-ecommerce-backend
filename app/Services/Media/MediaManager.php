<?php

namespace App\Services\Media;

use Illuminate\Support\Manager;
use InvalidArgumentException;

/**
 * Builds media drivers by name, from `config/media.php`.
 *
 * To add an external media service, write a class implementing
 * {@see MediaStorage}, add a `create<Name>Driver()` method here that builds it
 * from its config, and set `MEDIA_DRIVER` to its name.
 *
 * @method MediaStorage driver(?string $driver = null)
 */
class MediaManager extends Manager
{
    public function getDefaultDriver(): string
    {
        return (string) $this->config->get('media.driver', 'local');
    }

    protected function createLocalDriver(): MediaStorage
    {
        /** @var array{disk: string, directory: string, sizes: array<string, int>, quality: int} $config */
        $config = $this->config->get('media.drivers.local');

        if (! is_array($config) || ($config['sizes'] ?? []) === []) {
            throw new InvalidArgumentException('The local media driver needs at least one size configured.');
        }

        return new LocalMediaStorage(
            disk: $config['disk'],
            directory: $config['directory'],
            sizes: $config['sizes'],
            quality: $config['quality'],
        );
    }
}
