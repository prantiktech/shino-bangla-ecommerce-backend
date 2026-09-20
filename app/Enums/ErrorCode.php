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
