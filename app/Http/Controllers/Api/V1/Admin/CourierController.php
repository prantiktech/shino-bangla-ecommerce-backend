<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\ActivityLogName;
use App\Enums\CourierName;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\CourierAreasRequest;
use App\Http\Requests\Api\V1\Admin\UpdateCourierRequest;
use App\Http\Resources\Api\V1\Admin\CourierAccountResource;
use App\Http\Resources\Api\V1\Admin\CourierLookupResource;
use App\Http\Resources\Api\V1\Admin\CourierOptionResource;
use App\Models\CourierAccount;
use App\Services\Audit\AuditLogger;
use App\Services\Couriers\CourierManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The couriers the shop ships with: their keys, whether they are offered, and
 * the lists - places, pickup stores - the shipping screen picks from.
 *
 * Setting a courier up needs `couriers.update`, and seeing its settings
 * `couriers.view`. Picking one to ship with needs only `orders.fulfil`, and
 * never shows a key.
 */
class CourierController extends Controller
{
    public function __construct(
        protected CourierManager $couriers,
        protected AuditLogger $audit,
    ) {}

    /**
     * Every courier the shop can use, set up or not. Requires `couriers.view`.
     */
    public function index(): AnonymousResourceCollection
    {
        return CourierAccountResource::collection(array_map(
            static fn (CourierName $courier): CourierAccount => CourierAccount::for($courier),
            CourierName::cases(),
        ));
    }

    /**
     * Set a courier up. Requires `couriers.update`.
     *
     * A courier can be switched on only once every key it needs is in. Keys
     * left out or sent empty keep their saved value. The activity log records
     * which keys changed, never what they were changed to.
     */
    public function update(UpdateCourierRequest $request, string $courier): JsonResponse
    {
        $name = CourierName::from($courier);
        $account = CourierAccount::for($name);

        $before = $this->snapshot($account);
        $credentials = $account->credentials ?? [];
        $changedKeys = [];

        /** @var array<string, string|null> $submitted */
        $submitted = $request->validated('credentials', []);

        foreach ($submitted as $key => $value) {
            $value = is_string($value) ? trim($value) : '';

            if ($value !== '' && ($credentials[$key] ?? null) !== $value) {
                $credentials[$key] = $value;
                $changedKeys[] = $key;
            }
        }

        /** @var array<string, int|null> $options */
        $options = $request->validated('options', []);

        $account->forceFill([
            'credentials' => $credentials,
            'options' => array_filter(array_merge($account->options ?? [], $options), static fn (mixed $value): bool => $value !== null),
            'is_sandbox' => $name->supportsSandbox() && $request->boolean('is_sandbox', $account->is_sandbox),
            'is_enabled' => $request->boolean('is_enabled', $account->is_enabled),
        ]);

        if ($account->is_enabled && ! $account->isConfigured()) {
            throw ValidationException::withMessages([
                'is_enabled' => ["Enter every key {$name->label()} needs, and pick a pickup store if it asks for one, before switching it on."],
            ]);
        }

        $account->save();

        $changes = $this->audit->diff($before, $this->snapshot($account));

        if ($changes['attributes'] !== [] || $changedKeys !== []) {
            $this->audit->record(
                ActivityLogName::Admin,
                'courier_updated',
                "Changed the {$name->label()} courier settings",
                subject: $account,
                changes: $changes,
                properties: ['courier' => $name->value, 'keys_changed' => $changedKeys],
                causer: $this->authenticatedUser($request),
            );
        }

        // Always 200: the row may have been created by this request, but to
        // the owner it is an edit of a courier that was always listed.
        return (new CourierAccountResource($account))->response()->setStatusCode(Response::HTTP_OK);
    }

    /**
     * Try the saved keys with one harmless request. Requires `couriers.update`.
     *
     * Answers `COURIER_REQUEST_FAILED` with the courier's own explanation when
     * they do not work.
     */
    public function check(string $courier): JsonResponse
    {
        $account = CourierAccount::for(CourierName::from($courier));

        $this->couriers->client($account)->check();

        return response()->json(['data' => [
            'courier' => $account->courier,
            'is_sandbox' => $account->is_sandbox,
            'message' => "{$account->courier->label()} accepted the keys.",
        ]]);
    }

    /**
     * The merchant's pickup stores registered with the courier, for choosing
     * the default one. Requires `couriers.view`.
     */
    public function stores(string $courier): AnonymousResourceCollection
    {
        $account = CourierAccount::for(CourierName::from($courier));

        return CourierLookupResource::collection($this->couriers->client($account)->stores());
    }

    /**
     * The couriers that can be shipped with right now - switched on and set up
     * - for the shipping dialog. Requires `orders.fulfil`.
     */
    public function available(): AnonymousResourceCollection
    {
        return CourierOptionResource::collection($this->couriers->usable());
    }

    /**
     * The courier's places to deliver to. Requires `orders.fulfil`.
     *
     * Pathao: no filter for its cities, then `city_id` for zones and `zone_id`
     * for areas. RedX: one list, searched with `q`. Lists are kept for a day.
     */
    public function areas(CourierAreasRequest $request, string $courier): AnonymousResourceCollection
    {
        /** @var array<string, int|string> $filters */
        $filters = array_filter($request->validated(), static fn (mixed $value): bool => $value !== null);

        return CourierLookupResource::collection($this->couriers->forBooking(CourierName::from($courier))->areas($filters));
    }

    /**
     * What the activity log compares: everything but the keys.
     *
     * @return array<string, mixed>
     */
    protected function snapshot(CourierAccount $account): array
    {
        return [
            'is_enabled' => $account->is_enabled,
            'is_sandbox' => $account->is_sandbox,
            'options' => $account->options ?? [],
        ];
    }
}
