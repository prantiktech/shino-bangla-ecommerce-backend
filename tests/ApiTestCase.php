<?php

namespace Tests;

use App\Enums\PermissionName;
use App\Models\Role;
use App\Models\User;
use Closure;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * Base class for tests that exercise HTTP endpoints.
 *
 * Roles and permissions are seeded for every test because they are part of the
 * application's fixed structure rather than test data: registration assigns the
 * customer role, and every back office route resolves a permission.
 */
abstract class ApiTestCase extends TestCase
{
    use RefreshDatabase;

    /**
     * A password that satisfies the configured policy.
     */
    protected const string VALID_PASSWORD = 'Str0ng-Passw0rd!';

    protected function afterRefreshingDatabase(): void
    {
        $this->seed(RolePermissionSeeder::class);
    }

    /**
     * Create a staff role granting exactly these permissions.
     *
     * Staff roles are built by the store owner at runtime rather than shipped
     * in code, so a test needing a staff member with particular capabilities
     * has to mint the role first, exactly as the back office would.
     */
    protected function staffRole(string $name, PermissionName ...$permissions): Role
    {
        $role = Role::query()->firstOrCreate([
            'name' => $name,
            'guard_name' => User::permissionGuard(),
        ]);

        $role->syncPermissions(array_map(
            static fn (PermissionName $permission): string => $permission->value,
            $permissions,
        ));

        return $role;
    }

    /**
     * Discard authentication state the test application has memoised.
     *
     * A real request resolves its user from scratch every time. The test
     * application keeps one container alive across calls, so a guard that has
     * already resolved a user goes on returning it even after the token behind
     * it was revoked or the account was deactivated. Call this between requests
     * whenever a test changes who the caller is, or what they are allowed to be.
     */
    protected function asFreshRequest(): static
    {
        $this->app['auth']->forgetGuards();

        return $this;
    }

    /**
     * Issue a real bearer token, so tests exercise the same path as clients.
     *
     * Sanctum::actingAs() would attach a transient token instead, which cannot
     * be revoked and so hides bugs in the sign out and token endpoints.
     */
    protected function tokenFor(User $user, ?string $device = null): string
    {
        return $user->issueAccessToken($device)->plainTextToken;
    }

    /**
     * Fail if the callback runs more than `$max` database queries.
     *
     * This is what keeps list endpoints fast as the catalogue grows: an N+1
     * - one query per row - passes every functional test on a handful of
     * rows and falls over on ten thousand. Pin list endpoints with enough
     * rows that a per-row query would blow the ceiling.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    protected function assertQueryCountAtMost(int $max, Closure $callback): mixed
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $result = $callback();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertLessThanOrEqual(
            $max,
            count($queries),
            'Too many queries ('.count($queries).'):'.PHP_EOL.implode(PHP_EOL, array_column($queries, 'query')),
        );

        return $result;
    }
}
