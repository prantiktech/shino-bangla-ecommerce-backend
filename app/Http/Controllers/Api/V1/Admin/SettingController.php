<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\ActivityLogName;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\UpdateSettingsRequest;
use App\Http\Resources\Api\V1\Admin\SettingsResource;
use App\Services\Audit\AuditLogger;
use App\Services\Settings\SettingsRepository;

/**
 * The store-wide settings, as the back office edits them.
 */
class SettingController extends Controller
{
    public function __construct(
        protected SettingsRepository $settings,
        protected AuditLogger $audit,
    ) {}

    /**
     * Every setting. Requires `settings.view`.
     */
    public function show(): SettingsResource
    {
        return new SettingsResource($this->settings->all());
    }

    /**
     * Change some settings. Requires `settings.update`.
     *
     * Send only the keys being changed. The storefront sees the new values on
     * its next request.
     */
    public function update(UpdateSettingsRequest $request): SettingsResource
    {
        /** @var array<string, mixed> $values */
        $values = $request->validated();

        $changes = $this->settings->update($values);

        if ($changes['attributes'] !== []) {
            $this->audit->record(
                ActivityLogName::Admin,
                'updated',
                'Changed store settings',
                changes: $changes,
                causer: $this->authenticatedUser($request),
            );
        }

        return new SettingsResource($this->settings->all());
    }
}
