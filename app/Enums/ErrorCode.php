<?php

namespace App\Enums;

/**
 * Stable, machine readable error identifiers returned in the `code` field of
 * every error response.
 *
 * The frontend branches on these, never on the human readable `message`, which
 * is free to change or be translated. Treat existing values as a public API:
 * add new cases rather than renaming old ones.
 */
enum ErrorCode: string
{
    case BadRequest = 'BAD_REQUEST';
    case ValidationFailed = 'VALIDATION_FAILED';
    case Unauthenticated = 'UNAUTHENTICATED';
    case InvalidCredentials = 'INVALID_CREDENTIALS';
    case AccountInactive = 'ACCOUNT_INACTIVE';
    case EmailNotVerified = 'EMAIL_NOT_VERIFIED';
    case InvalidToken = 'INVALID_TOKEN';
    case Forbidden = 'FORBIDDEN';

    /** A reserved role was edited, renamed or deleted. */
    case RoleReserved = 'ROLE_RESERVED';

    /** A role still assigned to staff was deleted. */
    case RoleInUse = 'ROLE_IN_USE';

    /** The caller tried to grant a permission they do not themselves hold. */
    case PermissionEscalation = 'PERMISSION_ESCALATION';

    /** The caller tried to delete or deactivate their own account. */
    case SelfModification = 'SELF_MODIFICATION';

    /** The password was right, but the account's email or phone is not yet verified. A code has been sent. */
    case AccountNotVerified = 'ACCOUNT_NOT_VERIFIED';

    /** The one-time code is wrong, or none was issued. */
    case OtpInvalid = 'OTP_INVALID';

    /** The one-time code was right but has expired. Request a new one. */
    case OtpExpired = 'OTP_EXPIRED';

    /** Too many wrong guesses; the code is void. Request a new one. */
    case OtpAttemptsExceeded = 'OTP_ATTEMPTS_EXCEEDED';

    /** A code was sent to this address or number too recently. See Retry-After. */
    case OtpCooldown = 'OTP_COOLDOWN';

    /** The Google sign-in token is invalid, expired, or was issued for another app. */
    case SocialTokenInvalid = 'SOCIAL_TOKEN_INVALID';

    /** A category still has subcategories or products, so it cannot be deleted. */
    case CategoryNotEmpty = 'CATEGORY_NOT_EMPTY';

    /** A category cannot be moved inside itself or one of its own subcategories. */
    case CategoryCycle = 'CATEGORY_CYCLE';

    /** A brand still has products, so it cannot be deleted. */
    case BrandInUse = 'BRAND_IN_USE';

    /** An option type (Size, Weight...) is still used by products, so it cannot be deleted. */
    case OptionTypeInUse = 'OPTION_TYPE_IN_USE';

    /** The cart token is unknown or no longer usable; start a new cart. */
    case CartTokenInvalid = 'CART_TOKEN_INVALID';

    /** The quantity is below the variant's minimum or above its maximum. */
    case QuantityOutOfRange = 'QUANTITY_OUT_OF_RANGE';

    /** The variant is no longer on sale. */
    case VariantUnavailable = 'VARIANT_UNAVAILABLE';

    /** No such coupon, or it is not active. */
    case CouponInvalid = 'COUPON_INVALID';

    /** The coupon has expired, or has not started yet. */
    case CouponExpired = 'COUPON_EXPIRED';

    /** The coupon has been used as often as it may be. */
    case CouponUsageExceeded = 'COUPON_USAGE_EXCEEDED';

    /** The order is below the coupon's minimum purchase. */
    case CouponMinimumNotMet = 'COUPON_MINIMUM_NOT_MET';

    /** Nothing delivers to that address. */
    case ShippingUnavailable = 'SHIPPING_UNAVAILABLE';

    /** The order cannot move from where it is to that status. */
    case InvalidOrderTransition = 'INVALID_ORDER_TRANSITION';

    /** The order has gone too far to be cancelled by the customer. */
    case OrderNotCancellable = 'ORDER_NOT_CANCELLABLE';

    /** Mobile number verification is on and the order came without a code. */
    case PhoneVerificationRequired = 'PHONE_VERIFICATION_REQUIRED';

    /** The same mobile number ordered too recently. */
    case DuplicateOrder = 'DUPLICATE_ORDER';

    /** The number's delivery history is below the shop's success ratio. */
    case DeliveryRiskTooHigh = 'DELIVERY_RISK_TOO_HIGH';

    /** Staff have blocked this mobile number or address. */
    case CustomerBlocked = 'CUSTOMER_BLOCKED';

    /** No fraud-check provider is connected, or it could not answer. */
    case FraudCheckUnavailable = 'FRAUD_CHECK_UNAVAILABLE';

    /** This mobile number already has a business application under review. */
    case BusinessApplicationExists = 'BUSINESS_APPLICATION_EXISTS';

    /** The customer has already reviewed this product. */
    case ReviewExists = 'REVIEW_EXISTS';

    /** Only a packed order that has not been booked can go to a courier. */
    case OrderNotShippable = 'ORDER_NOT_SHIPPABLE';

    /** The courier is switched off, or its keys have not been entered. */
    case CourierUnavailable = 'COURIER_UNAVAILABLE';

    /** The courier refused the request, or could not be reached. */
    case CourierRequestFailed = 'COURIER_REQUEST_FAILED';

    /** The same Idempotency-Key was used for a different order. */
    case IdempotencyConflict = 'IDEMPOTENCY_CONFLICT';

    /** There is nothing to order. */
    case EmptyCart = 'EMPTY_CART';

    /** That way of paying is switched off. */
    case PaymentMethodUnavailable = 'PAYMENT_METHOD_UNAVAILABLE';

    /** The order cannot be paid for now: it is settled, cancelled, or its window has closed. */
    case PaymentNotPayable = 'PAYMENT_NOT_PAYABLE';

    /** The payment gateway would not open a session. */
    case PaymentSessionFailed = 'PAYMENT_SESSION_FAILED';

    /** There is nothing to refund, or not that much. */
    case RefundNotPossible = 'REFUND_NOT_POSSIBLE';

    /** The incomplete order has already become an order; it cannot be completed again. */
    case IncompleteOrderConverted = 'INCOMPLETE_ORDER_CONVERTED';

    /** Not enough stock for the quantity asked for. `errors` lists what is available. */
    case InsufficientStock = 'INSUFFICIENT_STOCK';

    /** An uploaded file could not be read as an image, or is not an allowed kind. */
    case MediaInvalid = 'MEDIA_INVALID';

    case NotFound = 'NOT_FOUND';
    case MethodNotAllowed = 'METHOD_NOT_ALLOWED';
    case Conflict = 'CONFLICT';
    case PayloadTooLarge = 'PAYLOAD_TOO_LARGE';
    case UnsupportedMediaType = 'UNSUPPORTED_MEDIA_TYPE';
    case TooManyRequests = 'TOO_MANY_REQUESTS';
    case ServerError = 'SERVER_ERROR';
    case ServiceUnavailable = 'SERVICE_UNAVAILABLE';
}
