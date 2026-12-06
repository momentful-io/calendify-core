<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social\OAuth;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderAuthorization;
use KnpU\OAuth2ClientBundle\Client\OAuth2Client;
use KnpU\OAuth2ClientBundle\Client\OAuth2PKCEClient;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/** Transport context in the existing protected session. No provider token or account policy. @internal */
final readonly class BrowserProviderState
{
    private const KEY = 'calendify.social.provider_flow';

    public function __construct(
        private SessionInterface $session,
        private ClockInterface $clock,
        private int $lifetimeSeconds,
        private string $binding,
    ) {
        if ($lifetimeSeconds < 30 || $lifetimeSeconds > 900 || !preg_match('/\A[a-f0-9]{64}\z/', $binding)) {
            throw new InvalidInput(
                'social.invalid_configuration',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
    }

    public function remember(string $provider, #[SensitiveParameter] ProviderAuthorization $authorization): void
    {
        $now = $this->clock->now()->getTimestamp();
        $this->session->set(self::KEY, [
            'schema' => 4,
            'binding' => $this->binding,
            'provider' => $provider,
            'url' => $authorization->url(),
            'nonce' => $authorization->nonce(),
            'verifierHash' => hash('sha256', $authorization->verifier()),
            'reauthentication' => $authorization->reauthentication(),
            'signupAdmitted' => $authorization->signupAdmitted(),
            'accountIntent' => $authorization->accountIntent(),
            'issued' => $now,
            'expires' => $now + $this->lifetimeSeconds,
        ]);
    }

    /** Foreign callbacks cannot consume a valid owner's verifier. A valid attempt is consumed before I/O. */
    public function consume(
        string $provider,
        #[SensitiveParameter] ProviderAuthorization $authorization,
        Request $request,
        #[SensitiveParameter] string $code,
    ): void {
        $pending = $this->pending($provider);
        parse_str((string) parse_url($pending->url(), \PHP_URL_QUERY), $parameters);
        $expected = $parameters['state'] ?? null;
        $callback = $this->parameters($request);
        $actual = $callback['state'] ?? null;
        if (!\is_string($expected) || !\is_string($actual) || !hash_equals($expected, $actual)
            || $this->session->get(OAuth2Client::OAUTH2_SESSION_STATE_KEY) !== $expected
            || ($callback['code'] ?? '') !== $code) {
            throw new OperationFailed(
                'social.invalid_state',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
        $this->sameContext($pending, $authorization);
        $this->session->remove(self::KEY);
    }

    public function pending(string $provider): ProviderAuthorization
    {
        $entry = $this->entry($provider);
        $now = $this->clock->now()->getTimestamp();
        if ($now < $entry['issued'] || $now >= $entry['expires']
            || $entry['expires'] - $entry['issued'] > $this->lifetimeSeconds) {
            $this->discard();
            throw new OperationFailed(
                'social.invalid_state',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
        $verifier = $this->session->get(OAuth2PKCEClient::VERIFIER_KEY);
        if (!\is_string($verifier) || !preg_match('/\A[A-Za-z0-9._~-]{43,128}\z/', $verifier)
            || !hash_equals($entry['verifierHash'], hash('sha256', $verifier))) {
            throw new OperationFailed(
                'social.invalid_state',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return new ProviderAuthorization(
            $entry['url'],
            $verifier,
            $entry['nonce'],
            $entry['reauthentication'],
            $entry['signupAdmitted'],
            $entry['accountIntent'],
        );
    }

    /** @return array{schema: 4, provider: string, url: string, nonce: string, verifierHash: string, reauthentication: bool, signupAdmitted: bool, accountIntent: string, issued: int, expires: int} */
    private function entry(string $provider): array
    {
        $entry = $this->session->get(self::KEY);
        if (!\is_array($entry)) {
            throw new OperationFailed(
                'social.invalid_state',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
        $reauthentication = $this->context($entry, $provider);
        if (!\is_int($entry['issued'] ?? null) || !\is_int($entry['expires'] ?? null)
            || $entry['expires'] <= $entry['issued']
            || !\is_bool($entry['signupAdmitted'] ?? null)) {
            throw new OperationFailed(
                'social.invalid_state',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return [
            'schema' => 4,
            'provider' => $this->text($entry, 'provider'),
            'url' => $this->text($entry, 'url'),
            'nonce' => $this->text($entry, 'nonce'),
            'verifierHash' => $this->text($entry, 'verifierHash'),
            'reauthentication' => $reauthentication,
            'signupAdmitted' => $entry['signupAdmitted'],
            'accountIntent' => $this->intent($entry, $reauthentication),
            'issued' => $entry['issued'],
            'expires' => $entry['expires'],
        ];
    }

    /** Validate bound transport context and return its reauthentication intent.
     * @param array<array-key, mixed> $entry
     */
    private function context(array $entry, string $provider): bool
    {
        if (4 !== ($entry['schema'] ?? null) || ($entry['provider'] ?? null) !== $provider
            || !\is_string($entry['binding'] ?? null)
            || !hash_equals($this->binding, $entry['binding'])
            || !\is_bool($entry['reauthentication'] ?? null)) {
            throw new OperationFailed(
                'social.invalid_state',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return $entry['reauthentication'];
    }

    /** @param array<array-key, mixed> $entry */
    private function text(array $entry, string $field): string
    {
        $value = $entry[$field] ?? null;
        if (!\is_string($value) || \strlen($value) > 8192) {
            throw new OperationFailed(
                'social.invalid_state',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return $value;
    }

    /** @param array<array-key, mixed> $entry */
    private function intent(array $entry, bool $reauthentication): string
    {
        $intent = $this->text($entry, 'accountIntent');
        if (\strlen($intent) > 128 || ('' !== $intent && !$reauthentication)) {
            throw new OperationFailed(
                'social.invalid_state',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return $intent;
    }

    public function discard(): void
    {
        $this->session->remove(self::KEY);
        $this->session->remove(OAuth2Client::OAUTH2_SESSION_STATE_KEY);
        $this->session->remove(OAuth2PKCEClient::VERIFIER_KEY);
    }

    /** One validated transport source, matching KnpU's query/form lookup without ambiguity.
     * @return array<array-key, mixed>
     */
    private function parameters(Request $request): array
    {
        if ($request->isMethod('POST') && [] === $request->query->all()) {
            return $request->request->all();
        }
        if ($request->isMethod('GET') && [] === $request->request->all()) {
            return $request->query->all();
        }

        throw new OperationFailed(
            'social.invalid_state',
            failureKind: FailureKind::Authentication,
            failureCode: 'authentication.invalid',
        );
    }

    private function sameContext(
        #[SensitiveParameter] ProviderAuthorization $pending,
        #[SensitiveParameter] ProviderAuthorization $provided,
    ): void {
        if (!hash_equals($pending->url(), $provided->url()) || !hash_equals($pending->verifier(), $provided->verifier())
            || !hash_equals($pending->nonce(), $provided->nonce())
            || $pending->reauthentication() !== $provided->reauthentication()
            || $pending->signupAdmitted() !== $provided->signupAdmitted()
            || !hash_equals($pending->accountIntent(), $provided->accountIntent())) {
            throw new OperationFailed(
                'social.invalid_state',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
    }
}
