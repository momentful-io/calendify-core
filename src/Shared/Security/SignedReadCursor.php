<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Security;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Shared\Paging\OccurrenceContinuation;
use Calendify\Core\Shared\Paging\OccurrenceOrderKey;
use DateTimeImmutable;
use Exception;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Token;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\HasClaimWithValue;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\PermittedFor;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Constraint\StrictValidAt;
use LogicException;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

/**
 * Dedicated short-lived cursor profile using the installed JWT library, without access claims.
 * Explicit library/token/constraint types keep this one signing policy reviewable.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class SignedReadCursor
{
    private const string ISSUER = 'urn:calendify:cursor';
    private const string AUDIENCE = 'calendify.calendar-page/1';
    private Configuration $configuration;

    public function __construct(
        private ClockInterface $clock,
        #[SensitiveParameter] string $key,
        private int $lifetimeSeconds = 900,
    ) {
        if (\strlen($key) < 32 || \strlen($key) > 128 || $lifetimeSeconds < 1 || $lifetimeSeconds > 900) {
            throw new InvalidInput('cursor.invalid_policy');
        }
        $this->configuration = Configuration::forSymmetricSigner(new Sha256(), InMemory::plainText($key));
    }

    public function issue(string $context, OccurrenceOrderKey $after): string
    {
        return $this->issuePosition($context, $after->position(), 'calendar_page');
    }

    /** @param array<string,mixed>|list<int|string> $after */
    private function issuePosition(string $context, array $after, string $profile): string
    {
        if (!preg_match('/\A[0-9a-f]{64}\z/', $context)) {
            throw new InvalidInput('cursor.invalid_context');
        }
        $now = $this->clock->now();

        return $this->configuration
            ->builder()->withHeader('typ', 'calendify.cursor+jwt')->issuedBy(self::ISSUER)->permittedFor(self::AUDIENCE)
            ->issuedAt($now)->canOnlyBeUsedAfter($now)->expiresAt(
                $now->modify('+' . $this->lifetimeSeconds . ' seconds'),
            )
            ->withClaim('token_use', $profile)->withClaim('version', 2)->withClaim('context', $context)->withClaim(
                'position',
                $after,
            )
            ->getToken($this->configuration->signer(), $this->configuration->signingKey())->toString();
    }

    /** @param list<int|string> $after Core-normalized logical outline order, never an instant. */
    public function issueProgramme(string $context, array $after): string
    {
        return $this->issuePosition($context, $after, 'programme_outline');
    }

    /** @param list<int|string> $after Current identity ranking tuple, never an cache_occurrence. */
    public function issueCatalogue(string $context, array $after): string
    {
        return $this->issuePosition($context, $after, 'catalogue_page');
    }

    public function decode(#[SensitiveParameter] string $wire): OccurrenceContinuation
    {
        [$context, $position] = $this->decodePosition($wire, 'calendar_page');
        try {
            return new OccurrenceContinuation($context, OccurrenceOrderKey::fromPosition($position));
        } catch (Exception) {
            throw new OperationFailed(
                'cursor.invalid',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'request.invalid',
            );
        }
    }

    /** @return array{string,array<mixed>} */
    private function decodePosition(#[SensitiveParameter] string $wire, string $profile): array
    {
        try {
            if ('' === $wire || \strlen($wire) > 4096) {
                throw new OperationFailed(
                    'cursor.invalid',
                    failureKind: FailureKind::InvalidInput,
                    failureCode: 'request.invalid',
                );
            }
            $token = $this->configuration->parser()->parse($wire);
            $this->validate($token, $profile);
            $context = $token->claims()->get('context');
            $position = $token->claims()->get('position');
            if (!\is_string($context) || !preg_match('/\A[0-9a-f]{64}\z/', $context) || !\is_array($position)) {
                throw new OperationFailed(
                    'cursor.invalid',
                    failureKind: FailureKind::InvalidInput,
                    failureCode: 'request.invalid',
                );
            }

            return [$context, $position];
        } catch (Exception) {
            throw new OperationFailed(
                'cursor.invalid',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'request.invalid',
            );
        }
    }

    /** @phpstan-assert UnencryptedToken $token */
    private function validate(Token $token, string $profile): void
    {
        if (!$token instanceof UnencryptedToken || 'calendify.cursor+jwt' !== $token->headers()->get('typ')
            || [] !== array_diff(array_keys($token->headers()->all()), ['typ', 'alg'])) {
            throw new OperationFailed(
                'cursor.invalid',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'request.invalid',
            );
        }
        $this->configuration
            ->validator()->assert(
                $token,
                new SignedWith(new Sha256(), $this->configuration->verificationKey()),
                new IssuedBy(self::ISSUER),
                new PermittedFor(self::AUDIENCE),
                new StrictValidAt($this->clock),
                new HasClaimWithValue('token_use', $profile),
                new HasClaimWithValue('version', 2),
            );
        $issued = $token->claims()->get('iat');
        $expires = $token->claims()->get('exp');
        if (!$issued instanceof DateTimeImmutable || !$expires instanceof DateTimeImmutable || $expires <= $issued
            || $expires > $issued->modify('+' . $this->lifetimeSeconds . ' seconds')) {
            throw new OperationFailed(
                'cursor.invalid',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'request.invalid',
            );
        }
    }

    /** @return array{string,array<mixed>} Caller validates the closed logical position tuple. */
    public function decodeProgramme(#[SensitiveParameter] string $wire): array
    {
        return $this->decodePosition($wire, 'programme_outline');
    }

    /** @return array{string,array<mixed>} Catalogue reader validates the closed ranking tuple. */
    public function decodeCatalogue(#[SensitiveParameter] string $wire): array
    {
        return $this->decodePosition($wire, 'catalogue_page');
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
