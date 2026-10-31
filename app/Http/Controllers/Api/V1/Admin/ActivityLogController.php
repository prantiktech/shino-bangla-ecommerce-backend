<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\ActivityLogName;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Admin\ActivityResource;
use App\Models\User;
use App\Services\Audit\SubjectType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who did what. Requires `activity-log.view`.
 *
 * Four streams, filtered with `log`: `admin` (changes staff made, with
 * before-and-after), `account` (what shoppers did to their own accounts and
 * orders), `security` (failed sign-ins and refused access) and `system`
 * (payments, expiries - things the application did on its own).
 *
 * Entries are kept for a year and pruned nightly. They never contain
 * passwords, tokens or one-time codes.
 */
class ActivityLogController extends Controller
{
    /**
     * The log, newest first. Filters: `log`, `event`, `causer_id`,
     * `subject_type` + `subject_id`, `from`, `to`, and `q` on the description.
     * `subject_type` is a record's short name - `order`, `user`, `product` -
     * as entries show it; a class name is accepted too.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = $this->filtered($request);

        if ($request->filled('causer_id')) {
            $query->where('causer_id', $request->integer('causer_id'));
        }

        if ($request->filled('subject_type')) {
            $query->whereIn('subject_type', SubjectType::storedValues($request->string('subject_type')->toString()));

            if ($request->filled('subject_id')) {
                $query->where('subject_id', $request->integer('subject_id'));
            }
        }

        $entries = $query->orderByDesc('id')->paginate($this->perPage($request));

        return ActivityResource::collection($entries)->additional(['meta' => [
            'logs' => $this->logs(),
            'events' => $this->events(),
        ]]);
    }

    /**
     * Everything one member of staff has done, newest first - what the staff
     * screen opens for a colleague. Takes the same `log`, `event`, `from`,
     * `to` and `q` filters as the whole log; `meta.events` lists only the
     * kinds of event this person has caused.
     *
     * A shopper's id is a 404, as on the other staff endpoints, and so is a
     * deleted colleague's: their entries stay in the whole log, under
     * `causer_id`.
     */
    public function forStaff(Request $request, User $staff): AnonymousResourceCollection
    {
        $staff->loadMissing('roles');

        if (! $staff->isStaff()) {
            abort(Response::HTTP_NOT_FOUND);
        }

        $entries = $this->filtered($request)
            ->whereMorphedTo('causer', $staff)
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return ActivityResource::collection($entries)->additional(['meta' => [
            'staff' => ['id' => $staff->id, 'name' => $staff->name],
            'logs' => $this->logs(),
            'events' => $this->events($staff),
        ]]);
    }

    /**
     * The log with the filters every listing shares: `log`, `event`, `from`,
     * `to` and `q` on the description.
     *
     * @return Builder<Activity>
     */
    protected function filtered(Request $request): Builder
    {
        $query = Activity::query()->with('causer:id,name');

        $log = ActivityLogName::tryFrom($request->string('log')->toString());

        if ($log !== null) {
            $query->where('log_name', $log->value);
        }

        if ($request->filled('event')) {
            $query->where('event', $request->string('event')->toString());
        }

        if ($request->filled('from')) {
            $query->where('created_at', '>=', $request->date('from'));
        }

        if ($request->filled('to')) {
            $query->where('created_at', '<=', $request->date('to'));
        }

        if ($request->filled('q')) {
            $query->where('description', 'like', '%'.addcslashes($request->string('q')->toString(), '%_\\').'%');
        }

        return $query;
    }

    /**
     * @return list<string>
     */
    protected function logs(): array
    {
        return array_map(static fn (ActivityLogName $name): string => $name->value, ActivityLogName::cases());
    }

    /**
     * Everything that has happened to one record - an order, a product, a
     * review - so a question about it can be answered without searching.
     * `type` is its short name (`order`, `user`, `product`, `coupon`...), as
     * `subject.type` shows it; a class name is accepted too.
     */
    public function forSubject(Request $request, string $type, int $id): AnonymousResourceCollection
    {
        $entries = Activity::query()
            ->with('causer:id,name')
            ->whereIn('subject_type', SubjectType::storedValues($type))
            ->where('subject_id', $id)
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return ActivityResource::collection($entries);
    }

    /**
     * The kinds of event actually in the log, so the filter offers only what
     * would find something - only what one person caused, when given.
     *
     * @return list<string>
     */
    protected function events(?User $causer = null): array
    {
        $query = DB::table('activity_log');

        if ($causer !== null) {
            $query->where('causer_type', $causer->getMorphClass())->where('causer_id', $causer->getKey());
        }

        return array_values(array_filter(
            $query->distinct()->orderBy('event')->pluck('event')->all(),
            static fn (mixed $event): bool => is_string($event) && $event !== '',
        ));
    }
}
