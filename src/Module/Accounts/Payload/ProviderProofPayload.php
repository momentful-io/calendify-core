<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Payload;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\SensitiveAccountAction;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderProofBinding;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Json\StrictJson;
use InvalidArgumentException;
use JsonException;
use SensitiveParameter;
use stdClass;
use ValueError;

/** Closed minimal current-proof bytes; no complete account/profile/target payload. @internal */
final class ProviderProofPayload
{
    public const string SCHEMA = 'urn:calendify:payload:action-provider-proof:1';

    public static function encode(ProviderProofBinding $binding): string
    {
        return json_encode([
            'schema' => self::SCHEMA,
            'data' => [
                'purpose' => $binding->purpose->value,
                'provider' => $binding->provider,
                'link' => (string) $binding->link,
                'subject_hash' => $binding->subjectHash,
                'family' => null === $binding->family ? null : (string) $binding->family,
                'account_version' => $binding->accountVersion,
                'ready' => $binding->ready,
            ],
        ], \JSON_THROW_ON_ERROR);
    }

    public static function decode(#[SensitiveParameter] string $bytes): ProviderProofBinding
    {
        try {
            $root = (new StrictJson(maxBytes: 4096))->decode($bytes);
            if (!$root instanceof stdClass || ($root->schema ?? null) !== self::SCHEMA
                || 2 !== \count(
                    get_object_vars($root),
                )
                || !($root->data ?? null) instanceof stdClass) {
                throw new OperationFailed(
                    'account.reauthentication_failed',
                    failureKind: FailureKind::Authentication,
                    failureCode: 'authentication.invalid',
                );
            }

            return self::binding($root->data);
        } catch (InvalidArgumentException|JsonException|ValueError) {
            throw new OperationFailed(
                'account.reauthentication_failed',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
    }

    private static function binding(stdClass $data): ProviderProofBinding
    {
        $fields = get_object_vars($data);
        $names = ['purpose', 'provider', 'link', 'subject_hash', 'family', 'account_version', 'ready'];
        if (\count($fields) !== \count($names) || [] !== array_diff($names, array_keys($fields))
            || !\is_bool($data->ready)
            || (null !== $data->family && !\is_string($data->family))) {
            throw new OperationFailed(
                'account.reauthentication_failed',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return new ProviderProofBinding(
            SensitiveAccountAction::from(self::text($fields, 'purpose')),
            self::text($fields, 'provider'), Identity::fromString(self::text($fields, 'link')),
            self::text($fields, 'subject_hash'), null === $data->family ? null : Identity::fromString($data->family),
            self::text($fields, 'account_version'), $data->ready,
        );
    }

    /** @param array<string, mixed> $fields */
    private static function text(array $fields, string $name): string
    {
        $value = $fields[$name];
        if (!\is_string($value)) {
            throw new OperationFailed(
                'account.reauthentication_failed',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return $value;
    }
}
