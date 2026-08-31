<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PermissionPage;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\PermissionPageResource;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PermissionController extends Controller
{
    /**
     * The permission catalogue, grouped into the pages of the back office.
     *
     * Requires the `roles.view` permission. This is what the role editor is
     * drawn from: a section per page, a checkbox per action within it. The
     * grouping is served rather than hard coded in the frontend so that adding
     * a permission puts it on the right screen without a frontend release.
     */
    public function index(): AnonymousResourceCollection
    {
        return PermissionPageResource::collection(PermissionPage::cases());
    }
}
