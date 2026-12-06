<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Console;

use DomainException;

/** Closed operator error codes; exception messages never become arbitrary Console output. */
final class OperatorErrors
{
    public static function code(DomainException $failure, string $fallback): string
    {
        return match ($failure->getMessage()) {
            'write.precondition_failed', 'roles.definition_conflict' => 'write.conflict',
            'roles.last_administrator' => 'roles.last_administrator',
            'roles.key_conflict' => 'roles.key_conflict',
            'account.activation_required' => 'account.activation_required',
            'account.identifier_conflict', 'credential.not_found', 'credential.expiry_outside_policy', 'credential.integration_account_required' => $failure->getMessage(),
            'access.denied' => 'access.denied',
            'authentication.no_longer_valid' => 'authentication.invalid',
            default => $fallback,
        };
    }
}
