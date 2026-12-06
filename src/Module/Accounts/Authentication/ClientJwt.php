<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Authentication;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Dto\ClientAuthentication;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Credential\AccessToken;
use LogicException;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

/** Existing machine-only contract over the shared installed API JWT trust policy.
 * @internal
 */
final readonly class ClientJwt
{
    private AccessJwt $jwt;

    /** @param array<array-key, mixed> $publicKeys Trusted raw Ed25519 keys */
    public function __construct(
        ClockInterface $clock,
        string $issuer,
        string $audience,
        string $currentKeyId,
        #[SensitiveParameter] string $signingKey,
        #[SensitiveParameter] array $publicKeys,
        int $lifetimeSeconds = 600,
    ) {
        $this->jwt = new AccessJwt(
            $clock, $issuer, $audience, $currentKeyId, $signingKey, $publicKeys, $lifetimeSeconds,
        );
    }

    public function issue(ClientAuthentication $client): AccessToken
    {
        $this->requireClient($client->actor);

        return $this->jwt->issue($client->actor, $client->expiresAt);
    }

    private function requireClient(AuthenticatedAccount $actor): void
    {
        if (null === $actor->clientCredential || null !== $actor->sessionFamily) {
            throw new OperationFailed(
                'authentication.invalid',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
    }

    public function decode(#[SensitiveParameter] string $wire): AuthenticatedAccount
    {
        $actor = $this->jwt->decode($wire);
        $this->requireClient($actor);

        return $actor;
    }

    /** @return array<string, bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('credential.serialization_forbidden');
    }
}
