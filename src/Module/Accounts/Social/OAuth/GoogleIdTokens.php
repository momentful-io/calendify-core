<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social\OAuth;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderEmailEvidence;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderIdentity;
use DateInterval;
use DateTimeImmutable;
use GuzzleHttp\ClientInterface;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\LooseValidAt;
use Lcobucci\JWT\Validation\Constraint\PermittedFor;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

/** Verify Google signatures and explicit token constraints with the installed JWT library. Decoding alone grants no authority.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class GoogleIdTokens
{
    public function __construct(private ClientInterface $http, private ClockInterface $clock) {}

    public function subject(
        #[SensitiveParameter] string $wire,
        string $clientId,
        #[SensitiveParameter] string $nonce,
    ): string {
        return $this->identity($wire, $clientId, $nonce, 'google')->subject();
    }

    public function identity(
        #[SensitiveParameter] string $wire,
        string $clientId,
        #[SensitiveParameter] string $nonce,
        string $provider,
        bool $includeEmail = false,
    ): ProviderIdentity {
        $token = $this->validatedToken($wire, $clientId, $nonce);
        $subject = $token->claims()->get('sub');
        if (!\is_string($subject) || !preg_match('/\A[\x21-\x7e]{1,255}\z/', $subject)) {
            throw new OperationFailed(
                'social.invalid_identity',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return new ProviderIdentity($provider, $subject, $includeEmail ? $this->email($token) : null);
    }

    private function validatedToken(
        #[SensitiveParameter] string $wire,
        string $clientId,
        #[SensitiveParameter] string $nonce,
    ): UnencryptedToken {
        if ('' === $wire || '' === $clientId || \strlen($wire) > 8192
            || !preg_match(
                '/\A[A-Za-z0-9_-]{43}\z/',
                $nonce,
            )) {
            throw new OperationFailed(
                'social.invalid_identity',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
        $token = (new Parser(new JoseEncoder()))->parse($wire);
        if (!$token instanceof UnencryptedToken || 'RS256' !== $token->headers()->get('alg')) {
            throw new OperationFailed(
                'social.invalid_identity',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
        $key = $this->key($token->headers()->get('kid'));
        (new Validator())->assert(
            $token,
            new SignedWith(new Sha256(), InMemory::plainText($key)),
            new IssuedBy('https://accounts.google.com', 'accounts.google.com'),
            new PermittedFor($clientId),
            new LooseValidAt($this->clock, new DateInterval('PT30S')),
        );
        $this->claims($token, $clientId, $nonce);

        return $token;
    }

    /** @return non-empty-string */
    private function key(mixed $kid): string
    {
        if (!\is_string($kid) || !preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $kid)) {
            throw new OperationFailed(
                'social.invalid_identity',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
        $response = $this->http->request('GET', 'https://www.googleapis.com/oauth2/v1/certs');
        if (200 !== $response->getStatusCode()) {
            throw new OperationFailed(
                'social.invalid_identity',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
        $keys = json_decode((string) $response->getBody(), true, 8, \JSON_THROW_ON_ERROR);
        if (!\is_array($keys) || \count($keys) > 16) {
            throw new OperationFailed(
                'social.invalid_identity',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return $this->certificate($keys[$kid] ?? null);
    }

    /** @return non-empty-string */
    private function certificate(mixed $value): string
    {
        if (!\is_string($value) || '' === $value || \strlen($value) > 8192) {
            throw new OperationFailed(
                'social.invalid_identity',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return $value;
    }

    private function claims(UnencryptedToken $token, string $clientId, #[SensitiveParameter] string $nonce): void
    {
        $claims = $token->claims();
        $issued = $claims->get('iat');
        $expiry = $claims->get('exp');
        $provided = $claims->get('nonce');
        if (!$issued instanceof DateTimeImmutable || !$expiry instanceof DateTimeImmutable || $issued >= $expiry
            || !\is_string($provided)
            || !hash_equals($nonce, $provided)) {
            throw new OperationFailed(
                'social.invalid_identity',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
        $this->authorizedParty($claims->get('aud'), $claims->get('azp'), $clientId);
    }

    private function authorizedParty(mixed $audience, mixed $party, string $clientId): void
    {
        if (!\is_array($audience) || (\count($audience) > 1 && $party !== $clientId)
            || (null !== $party
                && $party !== $clientId)) {
            throw new OperationFailed(
                'social.invalid_identity',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
    }

    private function email(UnencryptedToken $token): ProviderEmailEvidence
    {
        $address = $token->claims()->get('email');
        $verified = $token->claims()->get('email_verified');

        return new ProviderEmailEvidence(
            \is_string($address) ? $address : null,
            \is_string($address) && \is_bool($verified) ? $verified : null, 'google_id_token',
        );
    }
}
