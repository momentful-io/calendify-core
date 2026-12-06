<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Authentication;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;

/** Same current human activation/block rule for local and external signin. */
final class InteractiveAccount
{
    public static function require(string $kind, string $state, bool $activated): void
    {
        if ('user' !== $kind) {
            throw new OperationFailed(
                'authentication.invalid',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
        if ('blocked' === $state) {
            throw new OperationFailed(
                'authentication.blocked',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
        if ('active' !== $state || !$activated) {
            throw new OperationFailed(
                'authentication.not_active',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
    }
}
