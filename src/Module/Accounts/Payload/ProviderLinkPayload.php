<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Payload;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderLinkBinding;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Json\StrictJson;
use InvalidArgumentException;
use JsonException;
use SensitiveParameter;
use stdClass;

/** Closed target-link intent; never an ordinary ready reauthentication proof. @internal */
final class ProviderLinkPayload
{
    public const string SCHEMA = 'urn:calendify:payload:action-provider-link:1';

    public static function encode(ProviderLinkBinding $binding): string
    {
        return json_encode([
            'schema' => self::SCHEMA,
            'data' => [
                'provider' => $binding->provider,
                'family' => null === $binding->family ? null : (string) $binding->family,
                'account_version' => $binding->accountVersion,
            ],
        ], \JSON_THROW_ON_ERROR);
    }

    public static function decode(#[SensitiveParameter] string $bytes): ProviderLinkBinding
    {
        try {
            $root = (new StrictJson(maxBytes: 4096))->decode($bytes);
            if (!$root instanceof stdClass || ($root->schema ?? null) !== self::SCHEMA
                || 2 !== \count(
                    get_object_vars($root),
                )
                || !($root->data ?? null) instanceof stdClass) {
                throw new OperationFailed('account.link_failed');
            }

            return self::binding($root->data);
        } catch (InvalidArgumentException|JsonException) {
            throw new OperationFailed('account.link_failed');
        }
    }

    private static function binding(stdClass $value): ProviderLinkBinding
    {
        $data = get_object_vars($value);
        if (3 !== \count($data) || [] !== array_diff(['provider', 'family', 'account_version'], array_keys($data))
            || !\is_string($data['provider'])
            || !\is_string($data['account_version'])
            || (null !== $data['family'] && !\is_string($data['family']))) {
            throw new OperationFailed('account.link_failed');
        }

        return new ProviderLinkBinding(
            $data['provider'],
            null === $data['family'] ? null : Identity::fromString($data['family']),
            $data['account_version'],
        );
    }
}
