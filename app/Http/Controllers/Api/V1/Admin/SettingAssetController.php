<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\ActivityLogName;
use App\Enums\SettingKey;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\UploadSettingAssetRequest;
use App\Http\Resources\Api\V1\Admin\SettingsResource;
use App\Services\Audit\AuditLogger;
use App\Services\Settings\SettingsRepository;
use App\Services\Settings\SystemAssets;
use Illuminate\Http\UploadedFile;

/**
 * Uploads the store's own images: logo, favicon and the logo printed on
 * invoices.
 */
class SettingAssetController extends Controller
{
    /**
     * The URL segment for each uploadable file, and the setting it fills.
     *
     * @var array<string, SettingKey>
     */
    public const array ASSETS = [
        'logo' => SettingKey::LogoUrl,
        'favicon' => SettingKey::FaviconUrl,
        'invoice-logo' => SettingKey::InvoiceLogoUrl,
    ];

    /**
     * Replace one of the store's files. Requires `settings.update`.
     *
     * Responds with every setting, the new link included.
     */
    public function __invoke(
        UploadSettingAssetRequest $request,
        string $asset,
        SystemAssets $assets,
        SettingsRepository $settings,
        AuditLogger $audit,
    ): SettingsResource {
        $file = $request->file('file');

        if (! $file instanceof UploadedFile) {
            abort(422);
        }

        $changes = $assets->replace(self::ASSETS[$asset], $file);

        $audit->record(
            ActivityLogName::Admin,
            'updated',
            "Replaced the store {$asset}",
            changes: $changes,
            causer: $this->authenticatedUser($request),
        );

        return new SettingsResource($settings->all());
    }
}
