<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\ActivityLogName;
use App\Enums\ContactRuleKind;
use App\Enums\ContactRuleType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreContactRuleRequest;
use App\Http\Resources\Api\V1\Admin\ContactRuleResource;
use App\Models\ContactRule;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\IdentifierNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phone numbers and IP addresses staff have blocked, and phone numbers they
 * have vouched for.
 *
 * A blocked one cannot place orders at all. A trusted phone number skips the
 * duplicate-order and delivery-history checks - which is how staff let in a
 * customer those checks turned away. Reading needs `fraud.view`, changing
 * `fraud.update`; every change is in the activity log.
 */
class ContactRuleController extends Controller
{
    public function __construct(protected AuditLogger $audit) {}

    /**
     * The list, newest first. `type` (phone, ip), `rule` (blocked, trusted)
     * and `q` (part of the number or address) filter.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = ContactRule::query()->with('creator:id,name');

        $type = ContactRuleType::tryFrom($request->string('type')->toString());
        $rule = ContactRuleKind::tryFrom($request->string('rule')->toString());

        if ($type !== null) {
            $query->where('type', $type);
        }

        if ($rule !== null) {
            $query->where('rule', $rule);
        }

        if ($request->filled('q')) {
            $query->where('value', 'like', '%'.addcslashes($request->string('q')->toString(), '%_\\').'%');
        }

        return ContactRuleResource::collection($query->orderByDesc('id')->paginate($this->perPage($request)));
    }

    /**
     * Block a phone number or address, or trust a phone number. A value that
     * already has a rule gets this one instead.
     */
    public function store(StoreContactRuleRequest $request, IdentifierNormalizer $numbers): JsonResponse
    {
        $type = ContactRuleType::from($request->string('type')->toString());
        $value = $request->string('value')->trim()->toString();

        if ($type === ContactRuleType::Phone) {
            $value = $numbers->normalize($value)->value ?? $value;
        }

        $rule = ContactRule::query()->where('type', $type)->where('value', $value)->first() ?? new ContactRule;
        $before = $rule->exists ? ['rule' => $rule->rule->value, 'reason' => $rule->reason] : [];

        $rule->forceFill([
            'type' => $type,
            'value' => $value,
            'rule' => ContactRuleKind::from($request->string('rule')->toString()),
            'reason' => $request->filled('reason') ? $request->string('reason')->toString() : null,
            'user_id' => $this->authenticatedUser($request)->id,
        ])->save();

        $this->audit->record(
            ActivityLogName::Admin,
            $rule->rule === ContactRuleKind::Blocked ? 'contact_blocked' : 'contact_trusted',
            ucfirst($rule->rule->value).' '.($type === ContactRuleType::Phone ? 'the number ' : 'the address ').$value,
            subject: $rule,
            changes: ['old' => $before, 'attributes' => ['rule' => $rule->rule->value, 'reason' => $rule->reason]],
            causer: $this->authenticatedUser($request),
        );

        return ContactRuleResource::make($rule->load('creator:id,name'))
            ->response()
            ->setStatusCode($before === [] ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    /**
     * Remove a rule: the number or address is treated like any other again.
     */
    public function destroy(Request $request, ContactRule $rule): JsonResponse
    {
        $this->audit->record(
            ActivityLogName::Admin,
            'contact_rule_removed',
            "Removed the {$rule->rule->value} rule on {$rule->value}",
            subject: $rule,
            changes: ['old' => ['rule' => $rule->rule->value, 'reason' => $rule->reason]],
            causer: $this->authenticatedUser($request),
        );

        $rule->delete();

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }
}
