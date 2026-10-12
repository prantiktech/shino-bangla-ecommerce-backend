<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\ActivityLogName;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\FraudLookupRequest;
use App\Http\Resources\Api\V1\Admin\FraudCheckResource;
use App\Models\Order;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\IdentifierNormalizer;
use App\Services\Fraud\FraudReport;
use Illuminate\Http\Request;

/**
 * The Fraud check tab on an order, and the same check for any number.
 *
 * Opening the tab shows the shop's own delivery history for the order's
 * mobile number at once. The fraud-check provider - which may charge per
 * lookup - is asked only when staff press the button. Requires `fraud.view`.
 */
class FraudCheckController extends Controller
{
    public function __construct(
        protected FraudReport $reports,
        protected AuditLogger $audit,
    ) {}

    /**
     * The order's mobile number: the shop's own history, any rule on it, and
     * what courier protection would decide. Also the addresses the order came
     * from, for blocking.
     */
    public function show(Order $order): FraudCheckResource
    {
        return $this->forOrder($order, false);
    }

    /**
     * The button: ask the fraud-check provider as well. Answers
     * `FRAUD_CHECK_UNAVAILABLE` while none is connected.
     */
    public function provider(Request $request, Order $order): FraudCheckResource
    {
        $report = $this->forOrder($order, true);

        $this->recordLookup($request, $order->contact_phone, $order);

        return $report;
    }

    /**
     * The same check for any number, without an order. `provider=1` asks the
     * provider too.
     */
    public function lookup(FraudLookupRequest $request, IdentifierNormalizer $numbers): FraudCheckResource
    {
        $phone = $numbers->normalize($request->string('phone')->toString())->value ?? $request->string('phone')->toString();
        $askProvider = $request->boolean('provider');

        $report = new FraudCheckResource($this->reports->build($phone, $askProvider));

        if ($askProvider) {
            $this->recordLookup($request, $phone, null);
        }

        return $report;
    }

    protected function forOrder(Order $order, bool $askProvider): FraudCheckResource
    {
        return new FraudCheckResource($this->reports->build($order->contact_phone, $askProvider) + [
            'order' => [
                'id' => $order->id,
                'number' => $order->number,
                'ip_address' => $order->ip_address,
                'customer_ip' => $order->customer_ip,
            ],
        ]);
    }

    /**
     * A provider lookup may cost the shop money, so each one that was made is
     * written down.
     */
    protected function recordLookup(Request $request, string $phone, ?Order $order): void
    {
        $this->audit->record(
            ActivityLogName::Admin,
            'fraud_checked',
            "Asked the fraud-check provider about {$phone}",
            subject: $order,
            properties: ['phone' => $phone],
            causer: $this->authenticatedUser($request),
        );
    }
}
