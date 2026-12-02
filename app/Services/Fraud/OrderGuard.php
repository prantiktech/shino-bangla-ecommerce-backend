<?php

namespace App\Services\Fraud;

use App\Enums\ActivityLogName;
use App\Enums\ContactRuleKind;
use App\Enums\OrderStatus;
use App\Enums\OtpPurpose;
use App\Enums\SettingKey;
use App\Exceptions\ApiException;
use App\Exceptions\CustomerBlockedException;
use App\Exceptions\DeliveryRiskTooHighException;
use App\Exceptions\DuplicateOrderException;
use App\Exceptions\PhoneVerificationRequiredException;
use App\Models\ContactRule;
use App\Models\Order;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\Identifier;
use App\Services\Auth\IdentifierNormalizer;
use App\Services\Auth\OtpService;
use App\Services\Checkout\OrderDraft;
use App\Services\Settings\SettingsRepository;
use Illuminate\Support\Carbon;

/**
 * The fake-order checks run just before an order is placed, as the owner has
 * set them under Order settings.
 *
 * In order, cheapest and most certain first:
 *
 * 1. **Blocked** phone number or IP address, or the number of a customer
 *    staff have blocked on the Customers page: refused, always.
 * 2. **Trusted** phone number: the duplicate and delivery checks are skipped -
 *    this is how staff let a blocked customer through.
 * 3. **Duplicate order block**: the same number ordered within the window.
 *    Cancelled orders do not count, so fixing a mistake is not punished.
 * 4. **Courier protection**: the number's delivered share of finished parcels
 *    at this shop is below the ratio - once it has at least the minimum
 *    number of them, so one refused parcel does not shut a customer out.
 *    Only this shop's orders are used; the fraud-check provider is for staff.
 * 5. **Mobile number verification**: the code sent to the number. Last, so a
 *    code is not used up by an order that was going to be refused anyway. A
 *    signed-in customer whose own verified number is on the order skips it.
 *
 * Every refusal is in the activity log, so staff can see who was turned away.
 */
class OrderGuard
{
    public function __construct(
        protected SettingsRepository $settings,
        protected ContactRules $rules,
        protected DeliveryHistory $history,
        protected OtpService $otp,
        protected IdentifierNormalizer $numbers,
        protected AuditLogger $audit,
    ) {}

    /**
     * @throws ApiException when the order may not be placed
     */
    public function check(OrderDraft $draft, ?string $phoneCode): void
    {
        $phone = $draft->contactPhone;

        try {
            $this->checkRules($draft, $phone);
            $this->checkCode($draft, $phone, $phoneCode);
        } catch (ApiException $refusal) {
            $this->refused($draft, $phone, $refusal);
        }
    }

    /**
     * Only the block: for an order staff place after speaking to the
     * customer, where the repeat-order, delivery-history and code checks have
     * nothing left to prove. A blocked number stays blocked.
     *
     * @throws CustomerBlockedException
     */
    public function checkBlocked(OrderDraft $draft): void
    {
        $phone = $draft->contactPhone;

        try {
            $this->checkBlock($draft, $phone, $phone === '' ? null : $this->rules->forPhone($phone));
        } catch (ApiException $refusal) {
            $this->refused($draft, $phone, $refusal);
        }
    }

    protected function checkRules(OrderDraft $draft, string $phone): void
    {
        $rule = $phone === '' ? null : $this->rules->forPhone($phone);

        $this->checkBlock($draft, $phone, $rule);

        if ($rule?->rule === ContactRuleKind::Trusted || $phone === '') {
            return;
        }

        $this->checkDuplicate($phone);
        $this->checkDeliveryHistory($phone);
    }

    /**
     * @throws CustomerBlockedException
     */
    protected function checkBlock(OrderDraft $draft, string $phone, ?ContactRule $rule): void
    {
        if ($rule?->rule === ContactRuleKind::Blocked || $this->rules->blockedIp([$draft->ipAddress, $draft->customerIp]) !== null) {
            throw new CustomerBlockedException;
        }

        // A blocked customer's number, even as a guest through Buy Now - and
        // before the trusted shortcut, which must not outweigh the block.
        if ($phone !== '' && $this->rules->belongsToBlockedCustomer($phone)) {
            throw new CustomerBlockedException;
        }
    }

    /**
     * Every refusal goes in the activity log, so staff can see who was
     * turned away, then reaches the caller.
     *
     * @throws ApiException
     */
    protected function refused(OrderDraft $draft, string $phone, ApiException $refusal): never
    {
        $this->audit->record(
            ActivityLogName::Security,
            'order_refused',
            'Refused an order: '.$refusal->errorCode()->value,
            properties: [
                'phone' => $phone,
                'reason' => $refusal->errorCode()->value,
                'ip_address' => $draft->ipAddress,
                'customer_ip' => $draft->customerIp,
            ],
            causer: $draft->customer,
        );

        throw $refusal;
    }

    protected function checkDuplicate(string $phone): void
    {
        if (! $this->settings->boolean(SettingKey::DuplicateOrderBlock)) {
            return;
        }

        $minutes = max(1, $this->settings->integer(SettingKey::DuplicateOrderMinutes));

        $latest = Order::query()
            ->where('contact_phone', $phone)
            ->where('status', '!=', OrderStatus::Cancelled)
            ->where('placed_at', '>', now()->subMinutes($minutes))
            ->max('placed_at');

        if ($latest === null) {
            return;
        }

        $secondsLeft = now()->diffInSeconds(Carbon::parse((string) $latest)->addMinutes($minutes), false);

        throw new DuplicateOrderException(max(1, (int) ceil($secondsLeft / 60)));
    }

    protected function checkDeliveryHistory(string $phone): void
    {
        if (! $this->settings->boolean(SettingKey::CourierProtection)) {
            return;
        }

        $history = $this->history->forPhone($phone);

        if ($history['finished'] < max(1, $this->settings->integer(SettingKey::CourierMinParcels))) {
            return;
        }

        if (($history['success_rate'] ?? 100) < $this->settings->integer(SettingKey::CourierMinSuccessRate)) {
            throw new DeliveryRiskTooHighException;
        }
    }

    protected function checkCode(OrderDraft $draft, string $phone, ?string $code): void
    {
        if (! $this->settings->boolean(SettingKey::OrderPhoneVerification) || $this->alreadyProven($draft, $phone)) {
            return;
        }

        $identifier = $this->numbers->normalize($phone);

        if ($identifier === null || $identifier->isEmail() || $code === null || $code === '') {
            throw new PhoneVerificationRequiredException;
        }

        $this->otp->verify(OtpPurpose::OrderVerification, $identifier, $code);
    }

    /**
     * A signed-in customer ordering to their own number, already verified on
     * their account, has nothing left to prove.
     */
    protected function alreadyProven(OrderDraft $draft, string $phone): bool
    {
        $customer = $draft->customer;

        return $customer !== null
            && $customer->phone_verified_at !== null
            && $customer->phone === $phone;
    }

    /**
     * The number an order code is sent to, normalised; null if it is not a
     * Bangladeshi mobile number.
     */
    public function identifierFor(string $phone): ?Identifier
    {
        $identifier = $this->numbers->normalize($phone);

        return $identifier !== null && ! $identifier->isEmail() ? $identifier : null;
    }
}
