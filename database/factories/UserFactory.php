<?php

namespace Database\Factories;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<model-property<User>, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'is_active' => true,
            'last_login_at' => null,
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes): array => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * Indicate that the account has been deactivated.
     */
    /**
     * An account registered with a mobile number and no email address.
     */
    public function withPhone(?string $phone = null, bool $verified = true): static
    {
        return $this->state(fn (array $attributes): array => [
            'email' => null,
            'email_verified_at' => null,
            'phone' => $phone ?? '+88017'.fake()->unique()->numerify('########'),
            'phone_verified_at' => $verified ? now() : null,
        ]);
    }

    /**
     * An account created through Google, with no password of its own.
     */
    public function viaGoogle(): static
    {
        return $this->state(fn (array $attributes): array => [
            'password' => null,
            'google_id' => fake()->unique()->numerify('1############'),
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes): array => [
            'is_active' => false,
        ]);
    }

    /**
     * Give the user a role once it has been created.
     *
     * Roles live in their own tables, so they cannot be part of the attribute
     * state and are assigned in an `afterCreating` hook instead.
     */
    public function withRole(RoleName|Role|string $role): static
    {
        return $this->afterCreating(function (User $user) use ($role): void {
            $user->assignRole($role instanceof RoleName ? $role->value : $role);
        });
    }

    /**
     * Give the user a custom role granting exactly these permissions.
     *
     * Staff roles are created by the store owner at runtime rather than shipped
     * in code, so a test that needs a staff member with particular capabilities
     * has to mint the role too. The generated name keeps parallel states from
     * colliding.
     */
    public function withPermissions(PermissionName ...$permissions): static
    {
        return $this->afterCreating(function (User $user) use ($permissions): void {
            $role = Role::query()->firstOrCreate([
                'name' => 'test-role-'.Str::lower(Str::random(10)),
                'guard_name' => User::permissionGuard(),
            ]);

            $role->syncPermissions(array_map(
                static fn (PermissionName $permission): string => $permission->value,
                $permissions,
            ));

            $user->assignRole($role);
        });
    }

    /**
     * A shopper: the role every self service registration receives.
     */
    public function customer(): static
    {
        return $this->withRole(RoleName::Customer);
    }
}
