<?php

namespace App\Http\Resources\Api\V1;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * `roles` and `permissions` appear only when the caller has loaded those
     * relations, which keeps list endpoints from silently issuing a query per
     * row. The authenticated user's own profile always loads them, because the
     * frontend needs the effective permission set to decide what to render.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'email_verified' => $this->email_verified_at !== null,
            'email_verified_at' => $this->email_verified_at?->toAtomString(),
            'phone' => $this->phone,
            'phone_verified' => $this->phone_verified_at !== null,
            'avatar_url' => $this->avatar_url,
            // A Google sign-up has none until they choose one; the account page
            // then offers "set a password" rather than "change password".
            'has_password' => $this->password !== null,
            'google_linked' => $this->google_id !== null,
            'is_active' => $this->is_active,
            'is_staff' => $this->whenLoaded('roles', fn (): bool => $this->isStaff()),
            'roles' => $this->whenLoaded(
                'roles',
                fn () => $this->roles->pluck('name')->values()->all(),
            ),
            'permissions' => $this->whenLoaded(
                'roles',
                fn (): array => $this->effectivePermissionNames(),
            ),
            'last_login_at' => $this->last_login_at?->toAtomString(),
            'created_at' => $this->created_at?->toAtomString(),
            'updated_at' => $this->updated_at?->toAtomString(),
        ];
    }
}
