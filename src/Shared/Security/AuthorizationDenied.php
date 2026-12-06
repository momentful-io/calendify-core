<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Security;

use Calendify\Core\Api\Exception\AccessDenied;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\Value\Identity;
use LogicException;
use SensitiveParameter;

/** Internal current decision, without request bodies, names, secrets or backend diagnostics. */
final class AuthorizationDenied extends AccessDenied
{
    public readonly string $action;

    /** @param list<string> $fields */
    public function __construct(
        public readonly ?AccountAuthority $actor,
        #[SensitiveParameter] string $action,
        public readonly ?Identity $resource = null,
        string $publicCode = 'access.denied',
        array $fields = [],
    ) {
        $this->action = preg_match('/\A[a-z][a-z0-9_.-]{0,95}\z/', $action) ? $action : 'permission.invalid';
        [$kind, $code] = match ($publicCode) {
            'resource.not_found' => [FailureKind::NotFound, 'resource.not_found'],
            'catalogue.personal_authentication_required' => [FailureKind::Authentication, 'authentication.required'],
            default => [FailureKind::AccessDenied, 'access.denied'],
        };
        parent::__construct($publicCode, $fields, failureKind: $kind, failureCode: $code);
    }

    /** Only closed API member names; no submitted values enter diagnostics.
     * @param list<string> $fields
     */
    public function forFields(array $fields): self
    {
        foreach ($fields as $field) {
            if (!preg_match('/\A[a-zA-Z][a-zA-Z0-9]{0,63}\z/', $field)) {
                throw new LogicException('permission.invalid_fields');
            }
        }

        return new self(
            $this->actor,
            $this->action,
            $this->resource,
            $this->getMessage(),
            'resource.not_found' === $this->publicCode() ? [] : array_values(array_unique($fields)),
        );
    }
}
