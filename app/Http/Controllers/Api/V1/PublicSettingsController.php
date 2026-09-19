<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\PublicSettingsResource;
use App\Services\Settings\SettingsRepository;

/**
 * The store details the storefront shows everyone: name, contact details,
 * logo, and which payment methods are on offer.
 */
class PublicSettingsController extends Controller
{
    /**
     * Public and cacheable. Internal settings - VAT defaults, timeouts, stock
     * thresholds - are never included.
     */
    public function __invoke(SettingsRepository $settings): PublicSettingsResource
    {
        return new PublicSettingsResource($settings->publicValues());
    }
}
