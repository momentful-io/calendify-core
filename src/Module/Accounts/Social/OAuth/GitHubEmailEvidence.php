<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social\OAuth;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderEmailEvidence;
use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Token\AccessToken;
use SensitiveParameter;

/** Explicit user:email profile only; public /user email is never verification evidence. @internal */
final class GitHubEmailEvidence
{
    public static function fetch(
        AbstractProvider $provider,
        #[SensitiveParameter] AccessToken $token,
    ): ProviderEmailEvidence {
        $request = $provider->getAuthenticatedRequest('GET', 'https://api.github.com/user/emails?per_page=100', $token);
        try {
            $rows = $provider->getParsedResponse($request);
        } catch (IdentityProviderException $failure) {
            if (!\in_array($failure->getCode(), [403, 404, 429], true)) {
                throw $failure;
            }

            return new ProviderEmailEvidence(null, null, 'unavailable');
        }
        if (!\is_array($rows) || !array_is_list($rows) || \count($rows) > 100) {
            throw new OperationFailed(
                'social.invalid_identity',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return self::primary($rows);
    }

    /** @param list<mixed> $rows */
    private static function primary(array $rows): ProviderEmailEvidence
    {
        $primary = null;
        foreach ($rows as $row) {
            if (!\is_array($row) || true !== ($row['primary'] ?? null)) {
                continue;
            }
            if (null !== $primary || !\is_string($row['email'] ?? null)) {
                throw new OperationFailed(
                    'social.invalid_identity',
                    failureKind: FailureKind::Authentication,
                    failureCode: 'authentication.invalid',
                );
            }
            $primary = new ProviderEmailEvidence(
                $row['email'],
                \is_bool($row['verified'] ?? null) ? $row['verified'] : null,
                'github_email_api',
            );
        }

        return $primary ?? new ProviderEmailEvidence(null, null, 'github_email_api');
    }
}
