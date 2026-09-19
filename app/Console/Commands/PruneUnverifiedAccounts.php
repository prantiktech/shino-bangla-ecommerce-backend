<?php

namespace App\Console\Commands;

use App\Enums\RoleName;
use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Deletes shopper sign-ups that never verified their email or phone.
 *
 * An unverified account cannot sign in, and keeping it would hold its address
 * or number unclaimed but occupied. Staff accounts are never touched: they are
 * created verified, and the role check keeps it that way regardless.
 */
#[Signature('accounts:prune-unverified')]
#[Description('Delete shopper accounts that never verified their email or phone')]
class PruneUnverifiedAccounts extends Command
{
    public function handle(): int
    {
        $hours = (int) config('security.unverified_account_ttl_hours');
        $removed = 0;

        User::query()
            ->whereNull('email_verified_at')
            ->whereNull('phone_verified_at')
            ->whereNull('google_id')
            ->where('created_at', '<', now()->subHours($hours))
            ->whereNotIn('id', $this->staffIds())
            ->chunkById(100, function (Collection $users) use (&$removed): void {
                foreach ($users as $user) {
                    // Erased outright rather than marked deleted: an abandoned
                    // sign-up was never a customer, so there is nothing to keep.
                    $user->tokens()->delete();
                    $user->forceDelete();
                    $removed++;
                }
            });

        $this->components->info("Removed {$removed} unverified account(s) older than {$hours} hours.");

        return self::SUCCESS;
    }

    /**
     * Everyone holding a role other than the shopper one, read off the pivot
     * for the reason given on {@see User::permissionGuard()}.
     */
    protected function staffIds(): QueryBuilder
    {
        $staffRoleIds = Role::query()
            ->where('guard_name', User::permissionGuard())
            ->where('name', '!=', RoleName::Customer->value)
            ->select('id');

        return DB::table((string) config('permission.table_names.model_has_roles'))
            ->where('model_type', (new User)->getMorphClass())
            ->whereIn(app(PermissionRegistrar::class)->pivotRole, $staffRoleIds)
            ->select((string) config('permission.column_names.model_morph_key'));
    }
}
