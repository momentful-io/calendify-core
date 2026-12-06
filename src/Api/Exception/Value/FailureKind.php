<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Exception\Value;

/** Transport-independent categories for controlled operation failures. */
enum FailureKind: string
{
    case InvalidInput = 'invalid_input';
    case Authentication = 'authentication';
    case AccessDenied = 'access_denied';
    case NotFound = 'not_found';
    case Precondition = 'precondition';
    case RateLimited = 'rate_limited';
    case Conflict = 'conflict';
    case Unavailable = 'unavailable';
    case Incomplete = 'incomplete';
    case Internal = 'internal';
}
