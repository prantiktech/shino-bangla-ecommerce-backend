<?php

namespace App\Services\Fraud;

use App\Enums\ContactRuleKind;
use App\Enums\ContactRuleType;
use App\Models\ContactRule;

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
