<?php

namespace App\Console\Commands;

use App\Services\Media\MediaLibrary;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Deletes uploaded images that nothing claimed - picked in a back office form
 * that was then abandoned - so they do not accumulate on disk.
 */
#[Signature('media:prune-unattached')]
#[Description('Delete uploaded images that were never attached to anything')]
class PruneUnattachedMedia extends Command
{
    public function handle(MediaLibrary $library): int
    {
        $hours = (int) config('media.unattached_ttl_hours');

        $removed = $library->pruneUnattached(now()->subHours($hours));

        $this->components->info("Removed {$removed} unattached upload(s) older than {$hours} hours.");

        return self::SUCCESS;
    }
}
