<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Authentication;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Credential\AccessToken;
use Calendify\Core\Api\Value\Identity;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Eddsa;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Token;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\PermittedFor;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Constraint\StrictValidAt;
use LogicException;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

/** Enforce installed JWT signature and time constraints. Application operations recheck current SQL authority.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class AccessJwt
{
    private Configuration $configuration;
    /** @var non-empty-string */
    private string $issuer;
    /** @var non-empty-string */
    private string $audience;
    /** @var array<array-key, non-empty-string> */
    private array $publicKeys;

    /** @param array<array-key, mixed> $publicKeys Trusted raw Ed25519 public keys keyed by opaque key ID */
    public function __construct(
        private ClockInterface $clock,
        string $issuer,
        string $audience,
        private string $currentKeyId,
        #[SensitiveParameter] string $signingKey,
        #[SensitiveParameter] array $publicKeys,
        private int $lifetimeSeconds = 600,
    ) {
        $this->publicKeys = $this->validateKeys($signingKey, $publicKeys);
        if ($lifetimeSeconds < 1 || $lifetimeSeconds > 600 || '' === $issuer || '' === $audience
            || \strlen($issuer) > 255
            || \strlen($audience) > 255
            || preg_match('/[\x00-\x20\x7f]/', $issuer . $audience)) {
            throw new InvalidInput(
                'jwt.invalid_policy',
                failureKind: FailureKind::Unavailable,
                failureCode: 'security.unavailable',
            );
        }
        $this->issuer = $issuer;
        $this->audience = $audience;
        $this->configuration = Configuration::forAsymmetricSigner(
            new Eddsa(),
            InMemory::plainText($signingKey),
            InMemory::plainText($this->publicKeys[$currentKeyId]),
        );
    }

    /**
     * @param array<array-key, mixed> $keys
     *
     * @return array<array-key, non-empty-string>
     *
     * @phpstan-assert non-empty-string $signingKey
     */
    private function validateKeys(#[SensitiveParameter] string $signingKey, array $keys): array
    {
        if (\SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== \strlen($signingKey) || [] === $keys || \count($keys) > 16) {
            throw new InvalidInput(
                'jwt.invalid_keys',
                failureKind: FailureKind::Unavailable,
                failureCode: 'security.unavailable',
            );
        }
        $normalized = [];
        foreach ($keys as $id => $key) {
            if (!preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', (string) $id) || !\is_string($key) || '' === $key
                || \SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== \strlen($key)) {
                throw new InvalidInput(
                    'jwt.invalid_keys',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'security.unavailable',
                );
            }
            $normalized[$id] = $key;
        }
        $this->requireCurrentKey($signingKey, $normalized);

        return $normalized;
    }

    /** @param array<array-key, non-empty-string> $keys */
    private function requireCurrentKey(#[SensitiveParameter] string $signingKey, array $keys): void
    {
        if ('' === $signingKey || !isset($keys[$this->currentKeyId])
            || !hash_equals(
                $keys[$this->currentKeyId],
                sodium_crypto_sign_publickey_from_secretkey($signingKey),
            )) {
            throw new InvalidInput(
                'jwt.invalid_keys',
                failureKind: FailureKind::Unavailable,
                failureCode: 'security.unavailable',
            );
        }
    }

    public function issue(AuthenticatedAccount $actor, DateTimeImmutable $notAfter): AccessToken
    {
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $expires = min($now->modify('+' . $this->lifetimeSeconds . ' seconds'), $notAfter);
        if ($expires <= $now) {
            throw new OperationFailed(
                'authentication.invalid',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
        [$purpose, $binding] = $this->binding($actor);
        $token = $this->configuration
            ->builder()->withHeader('typ', 'at+jwt')->withHeader('kid', $this->currentKeyId)
            ->issuedBy($this->issuer)->permittedFor($this->audience)->identifiedBy((string) Identity::create())
            ->relatedTo((string) $actor->id)->issuedAt($now)->canOnlyBeUsedAfter($now)->expiresAt($expires)
            ->withClaim('token_use', $purpose)->withClaim('security_version', $actor->securityVersion)
            ->withClaim($binding, (string) ($actor->clientCredential ?? $actor->sessionFamily))
            ->getToken($this->configuration->signer(), $this->configuration->signingKey());

        return new AccessToken($token->toString(), $expires);
    }

    /** @return array{non-empty-string, non-empty-string} */
    private function binding(AuthenticatedAccount $actor): array
    {
        if (null !== $actor->clientCredential) {
            return ['client_access', 'client_credential'];
        }
        if (null !== $actor->sessionFamily) {
            return ['human_access', 'session_family'];
        }

        throw new OperationFailed(
            'authentication.invalid',
            failureKind: FailureKind::Authentication,
            failureCode: 'authentication.invalid',
        );
    }

    public function decode(#[SensitiveParameter] string $wire): AuthenticatedAccount
    {
        try {
            if ('' === $wire || \strlen($wire) > 4096) {
                throw new OperationFailed(
                    'authentication.invalid',
                    failureKind: FailureKind::Authentication,
                    failureCode: 'authentication.invalid',
                );
            }
            $token = $this->validateToken($this->configuration->parser()->parse($wire));

            return $this->assertion($token);
        } catch (Exception) {
            // No chained parser/signature exception or raw input is exposed to delivery logs.
            throw new OperationFailed(
                'authentication.invalid',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
    }

    private function validateToken(Token $token): UnencryptedToken
    {
        $key = $this->verificationKey($token);
        $this->configuration->validator()->assert(
            $token,
            new SignedWith(new Eddsa(), InMemory::plainText($key)),
            new IssuedBy($this->issuer),
            new PermittedFor($this->audience),
            new StrictValidAt($this->clock),
        );
        $issued = $token->claims()->get('iat');
        $expires = $token->claims()->get('exp');
        if (!$issued instanceof DateTimeImmutable || !$expires instanceof DateTimeImmutable || $expires <= $issued
            || $expires > $issued
                ->setTimezone(new DateTimeZone('UTC'))->modify('+' . $this->lifetimeSeconds . ' seconds')) {
            throw new OperationFailed(
                'authentication.invalid',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return $token;
    }

    /**
     * @return non-empty-string
     *
     * @phpstan-assert UnencryptedToken $token
     */
    private function verificationKey(Token $token): string
    {
        $keyId = $token->headers()->get('kid');
        if (!$token instanceof UnencryptedToken || !\is_string($keyId) || !isset($this->publicKeys[$keyId])
            || 'at+jwt' !== $token
                ->headers()->get('typ')
            || [] !== array_diff(array_keys($token->headers()->all()), ['typ', 'alg', 'kid'])) {
            throw new OperationFailed(
                'authentication.invalid',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return $this->publicKeys[$keyId];
    }

    private function assertion(UnencryptedToken $token): AuthenticatedAccount
    {
        $subject = $token->claims()->get('sub');
        $revision = $token->claims()->get('security_version');
        $purpose = $token->claims()->get('token_use');
        $binding = match ($purpose) {
            'client_access' => 'client_credential',
            'human_access' => 'session_family',
            default => throw new OperationFailed(
                'authentication.invalid',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            ),
        };
        $reference = $token->claims()->get($binding);
        $opposite = 'client_access' === $purpose ? 'session_family' : 'client_credential';
        if (!\is_string($subject) || !\is_string($revision) || !\is_string($reference)
            || $token
                ->claims()->has($opposite)) {
            throw new OperationFailed(
                'authentication.invalid',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        $identity = Identity::fromString($reference);

        return new AuthenticatedAccount(
            Identity::fromString($subject), $revision,
            clientCredential: 'client_access' === $purpose ? $identity : null, sessionFamily: 'human_access'
        === $purpose ? $identity : null,
        );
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
