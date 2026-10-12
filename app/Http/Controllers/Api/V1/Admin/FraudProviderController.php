<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\ActivityLogName;
use App\Enums\FraudProviderName;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\UpdateFraudProviderRequest;
use App\Http\Resources\Api\V1\Admin\FraudProviderResource;
use App\Models\FraudCheckAccount;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The fraud-check services behind the Fraud check button: their keys and
 * which one is switched on. Seeing them needs `fraud.view`, changing them
 * `fraud.update`. A key is never shown again in full once saved.
 *
 * Only one service is asked at a time, so switching one on switches the
 * others off.
 */
class FraudProviderController extends Controller
{
    public function __construct(protected AuditLogger $audit) {}

    /**
     * Every service the shop can use, set up or not.
     */
    public function index(): AnonymousResourceCollection
    {
        return FraudProviderResource::collection(array_map(
            static fn (FraudProviderName $provider): FraudCheckAccount => FraudCheckAccount::for($provider),
            FraudProviderName::cases(),
        ));
    }

    /**
     * Set a service up. It can be switched on only once every key it needs
     * is in. The activity log records which keys changed, never their values.
     */
    public function update(UpdateFraudProviderRequest $request, string $provider): JsonResponse
    {
        $name = FraudProviderName::from($provider);
        $account = FraudCheckAccount::for($name);

        $before = ['is_enabled' => $account->is_enabled];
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

        $account->forceFill([
            'credentials' => $credentials,
            'is_enabled' => $request->boolean('is_enabled', $account->is_enabled),
        ]);

        if ($account->is_enabled && ! $account->isConfigured()) {
            throw ValidationException::withMessages([
                'is_enabled' => ["Enter {$name->label()}'s API URL and API key before switching it on."],
            ]);
        }

        DB::transaction(function () use ($account): void {
            $account->save();

            if ($account->is_enabled) {
                FraudCheckAccount::query()->whereKeyNot($account->id)->update(['is_enabled' => false]);
            }
        });

        $changes = $this->audit->diff($before, ['is_enabled' => $account->is_enabled]);

        if ($changes['attributes'] !== [] || $changedKeys !== []) {
            $this->audit->record(
                ActivityLogName::Admin,
                'fraud_provider_updated',
                "Changed the {$name->label()} fraud-check settings",
                subject: $account,
                changes: $changes,
                properties: ['provider' => $name->value, 'keys_changed' => $changedKeys],
                causer: $this->authenticatedUser($request),
            );
        }

        return (new FraudProviderResource($account))->response()->setStatusCode(Response::HTTP_OK);
    }
}
