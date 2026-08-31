<?php

namespace App\Http\Resources\Api\V1;

use App\Enums\PermissionName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One tickable action in the role editor.
 *
 * Built from the {@see PermissionName} enum rather than from the permissions
 * table: the catalogue is fixed in code, so a query would add nothing but a
 * round trip. `name` is the value to send back when saving a role.
 */
class PermissionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var PermissionName $permission */
        $permission = $this->resource;

        return [
            'name' => $permission->value,
            'action' => $permission->action(),
            'label' => $permission->label(),
        ];
    }
}
