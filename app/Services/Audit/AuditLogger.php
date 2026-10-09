<?php

namespace App\Services\Audit;

use App\Enums\ActivityLogName;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Writes entries to the activity log with the request context attached.
 *
 * Every entry records who acted, what they acted on and what changed, plus the
 * IP address, device and request id the change came from. The request id is
 * the same one returned in the `X-Request-Id` header and in error responses,
 * so an entry can be matched to the application log for the same request.
 *
 * Never pass passwords, one-time codes, tokens or payment credentials in
 * `$changes` or `$properties`: the log is readable by any staff role granted
 * `activity-log.view`.
 */
class AuditLogger
{
    /**
     * @param  array{old?: array<string, mixed>, attributes?: array<string, mixed>}  $changes
     * @param  array<string, mixed>  $properties
     */
    public function record(
        ActivityLogName $log,
        string $event,
        string $description,
        ?Model $subject = null,
        array $changes = [],
        array $properties = [],
        ?Model $causer = null,
    ): void {
        $logger = activity()
            ->inLog($log)
            ->event($event)
            ->withProperties($properties + $this->context());

        if ($subject !== null) {
            $logger->performedOn($subject);
        }

        if ($causer !== null) {
            $logger->causedBy($causer);
        }

        if ($changes !== []) {
            $logger->withChanges($changes);
        }

        $logger->log($description);
    }

    /**
     * The before-and-after of what differs between two snapshots of a record,
     * in the shape `record()` takes. Keys whose value is the same on both sides
     * are left out, so an edit that changed nothing yields two empty arrays.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array{old: array<string, mixed>, attributes: array<string, mixed>}
     */
    public function diff(array $before, array $after): array
    {
        $changed = array_keys(array_filter(
            $after,
            static fn (mixed $value, string $key): bool => ($before[$key] ?? null) !== $value,
            ARRAY_FILTER_USE_BOTH,
        ));

        return [
            'old' => array_intersect_key($before, array_flip($changed)),
            'attributes' => array_intersect_key($after, array_flip($changed)),
        ];
    }

    /**
     * Where the change came from. Empty for console commands and queued jobs,
     * which have no client.
     *
     * @return array<string, string|null>
     */
    public function context(): array
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return [];
        }

        // Resolved at call time rather than injected: a logger built for one
        // request must not report the address of an earlier one.
        $request = app(Request::class);
        $requestId = $request->attributes->get('request_id');

        return [
            'ip' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 255, ''),
            'request_id' => is_string($requestId) ? $requestId : null,
        ];
    }
}
