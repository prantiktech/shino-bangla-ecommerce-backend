<?php

namespace App\Services\Fraud;

use App\Enums\ContactRuleKind;
use App\Enums\ContactRuleType;
use App\Enums\RoleName;
use App\Models\ContactRule;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Looks up what staff have decided about a phone number or IP address.
 */
class ContactRules
{
    public function forPhone(string $phone): ?ContactRule
    {
        return ContactRule::query()
            ->where('type', ContactRuleType::Phone)
            ->where('value', $phone)
            ->first();
    }

    /**
     * Whether this number belongs to a customer staff have blocked - either
     * the account's own mobile number or one the customer put on an order of
     * theirs, so a customer who signed up by email is caught too.
     *
     * Checked live rather than copied onto the blocked list, so unblocking the
     * customer never removes a block staff set on the number by hand, and a
     * number marked trusted cannot outweigh the account being blocked.
     * Deactivated staff accounts do not count.
     */
    public function belongsToBlockedCustomer(string $phone): bool
    {
        $fromOrders = Order::query()
            ->where('contact_phone', $phone)
            ->whereNotNull('user_id')
            ->distinct()
            ->pluck('user_id')
            ->all();

        $pivot = (string) config('permission.table_names.model_has_roles');
        $roles = (string) config('permission.table_names.roles');

        return User::query()
            ->where('is_active', false)
            ->where(static fn ($query) => $query->where('phone', $phone)->orWhereIn('id', $fromOrders))
            // Read straight off the pivot, for the reason given on
            // User::permissionGuard().
            ->whereIn('users.id', DB::table($pivot)
                ->join($roles, "{$roles}.id", '=', "{$pivot}.role_id")
                ->where("{$roles}.name", RoleName::Customer->value)
                ->where("{$pivot}.model_type", (new User)->getMorphClass())
                ->select("{$pivot}.model_id"))
            ->exists();
    }

    /**
     * The first of these addresses that staff have blocked.
     *
     * @param  list<string|null>  $ips
     */
    public function blockedIp(array $ips): ?ContactRule
    {
        $ips = array_values(array_unique(array_filter($ips, static fn (?string $ip): bool => $ip !== null && $ip !== '')));

        if ($ips === []) {
            return null;
        }

        return ContactRule::query()
            ->where('type', ContactRuleType::Ip)
            ->where('rule', ContactRuleKind::Blocked)
            ->whereIn('value', $ips)
            ->first();
    }
}
