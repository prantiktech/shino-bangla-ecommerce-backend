<?php

namespace App\Models\Concerns;

use App\Enums\ActivityLogName;
use App\Services\Audit\AuditLogger;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Records every create, update and delete of the model in the activity log,
 * with the old and new values of what changed and who changed it.
 *
 * Summary columns the application maintains itself (price range, stock
 * flag, ratings, counters, search text) are left out: they change as a
 * consequence of other edits and would bury the edits that matter.
 */
trait LogsAdminChanges
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName(ActivityLogName::Admin)
            ->logAll()
            ->logExcept(array_merge(
                ['id', 'created_at', 'updated_at', 'deleted_at', 'live_slug', 'live_sku', 'live_name', '_lft', '_rgt'],
                $this->derivedAttributes(),
            ))
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * Adds where the change came from - IP address, device, request id - as
     * every other activity log entry has.
     */
    public function beforeActivityLogged(Activity $activity, string $eventName): void
    {
        $activity->properties = collect($activity->properties ?? [])->merge(app(AuditLogger::class)->context());
    }

    /**
     * Attributes the application keeps in step itself, which are never worth
     * a log entry of their own.
     *
     * @return list<string>
     */
    protected function derivedAttributes(): array
    {
        return [];
    }
}
