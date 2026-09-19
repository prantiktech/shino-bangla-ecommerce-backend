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
