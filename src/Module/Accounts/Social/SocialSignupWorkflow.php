<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Social\SocialEmailPolicy;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderIdentity;
use Calendify\Core\Module\Accounts\Configuration\SocialSignupConfiguration;
use Calendify\Core\Module\Accounts\Persistence\AccountQueries;
use Calendify\Core\Module\Accounts\Persistence\SocialIdentityQueries;
use Calendify\Core\Module\Accounts\Registration\RegistrationDefaultRoles;
use Calendify\Core\Module\Accounts\Registration\RegistrationIdentityPolicy;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Access\OperationAvailability;
use Calendify\Core\Shared\Log\OperationLog;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** One Core transaction creates identity/link/default roles; provider evidence never selects an existing account.
 * The concrete typed policy, transaction, persistence and result collaborators belong to this workflow.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class SocialSignupWorkflow
{
    public function __construct(
        private SocialSignupConfiguration $configuration,
        private RegistrationIdentityPolicy $identities,
        private TransactionManager $transactionManager,
        private SocialLoginWorkflow $socialLoginWorkflow,
        private AccountQueries $accountQueries,
        private SocialIdentityQueries $socialIdentityQueries,
        private RegistrationDefaultRoles $registrationDefaultRoles,
        private OperationLog $operationLog,
        private OperationAvailability $operationAvailability,
    ) {}

    /** A trusted verified provider result is required; this method is never an HTTP subject-input endpoint. */
    public function create(ProviderIdentity $provider, DateTimeImmutable $now): AuthenticatedAccount
    {
        if (!$this->configuration->enabled || !$this->registrationAvailable()) {
            throw new OperationFailed('registration.disabled');
        }
        $now = $now->setTimezone(new DateTimeZone('UTC'));

        return $this->transactionManager->run(function () use ($provider, $now): AuthenticatedAccount {
            $login = $this->socialLoginWorkflow;
            $login->assertReady();
            $current = $login->candidate($provider);
            if (null !== $current) {
                return $login->completeLocked($provider, $current, $now);
            }
            [$email, $emailKey] = $this->contact($provider);
            $accounts = $this->accountQueries;
            if (null !== $emailKey && $accounts->verifiedContactTaken($emailKey)) {
                throw new OperationFailed(
                    'authentication.link_required',
                    failureKind: FailureKind::Authentication,
                    failureCode: 'authentication.invalid',
                );
            }
            $id = Identity::create();
            [$handle, $handleKey] = $this->handle($id);
            $internal = $accounts->insertActiveSocialAccount($id, $handle, $handleKey, $email, $emailKey, $now);
            $this->socialIdentityQueries->insert(Identity::create(), $internal, $provider);
            $this->registrationDefaultRoles->assign($internal, $now, $id);
            $audit = $this->operationLog;
            $audit->record('registration.social', 'success', $now, $id, $id);
            $audit->record('authentication.login', 'success', $now, $id, $id);

            return new AuthenticatedAccount($id, '1');
        });
    }

    public function registrationAvailable(): bool
    {
        return $this->operationAvailability->allows('account.registration');
    }

    /** @return array{?string, ?string} */
    private function contact(ProviderIdentity $identity): array
    {
        $evidence = $identity->emailEvidence();
        if (true !== $evidence?->verified()) {
            if (SocialEmailPolicy::RequireVerified === $this->configuration->emailPolicyFor($identity->provider)
                || $this->identities->requiresVerifiedContact()) {
                throw new OperationFailed(
                    'authentication.verified_contact_required',
                    failureKind: FailureKind::Authentication,
                    failureCode: 'authentication.invalid',
                );
            }

            return [null, null];
        }
        $email = $evidence->address();
        if (null === $email) {
            throw new OperationFailed(
                'authentication.invalid',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return [$email, $this->identities->emailKey($email)];
    }

    /** Never derive a public handle from private email or provider subject.
     * @return array{string, string}
     */
    private function handle(Identity $id): array
    {
        for ($attempt = 0; $attempt < 8; ++$attempt) {
            $hex = str_replace('-', '', (string) (0 === $attempt ? $id : Identity::create()));
            $handle = 0 === $attempt ? 'User' . substr($hex, 0, 12) : substr($hex, 0, 16);
            try {
                return [$handle, $this->identities->usernameKey($handle)];
            } catch (InvalidArgumentException) {
                // A configured blocked fragment may cover the friendly prefix; try an opaque handle.
            }
        }
        throw new OperationFailed('registration.handle_unavailable');
    }
}
