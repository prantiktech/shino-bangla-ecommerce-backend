<?php

namespace App\Http\Resources\Api\V1;

use App\Enums\PermissionPage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A back office screen and the actions a role may be granted on it.
 *
 * This is the shape the role editor is built from: one section per page, with
 * a checkbox per action inside it and a "select all" over the section.
 */
class PermissionPageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var PermissionPage $page */
        $page = $this->resource;

        return [
            'page' => $page->value,
            'label' => $page->label(),
            'permissions' => PermissionResource::collection($page->permissions()),
        ];
    }
}
