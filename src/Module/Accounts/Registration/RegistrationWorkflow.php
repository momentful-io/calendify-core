<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Registration;

use Calendify\Core\Api\IdentityAccess\Dto\ConfirmationMessage;
use Calendify\Core\Api\IdentityAccess\Dto\RegistrationInput;
use Calendify\Core\Api\IdentityAccess\Value\Credential\ConfirmationToken;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Identity\AccountReservations;
use Calendify\Core\Module\Accounts\Persistence\AccountQueries;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Access\OperationAvailability;
use Calendify\Core\Shared\Persistence\Identity\StorageKeys;
use DateTimeImmutable;
use DateTimeZone;
use SensitiveParameter;

/** SQL remains inside Core. A failed/conflicting request never overwrites credentials.
 * @internal
 */
final readonly class RegistrationWorkflow
{
    private AccountReservations $reservations;
    private Transactions $transactions;

    public function __construct(
        private AccountQueries $accountQueries,
        private StorageKeys $storageKeys,
        private OperationAvailability $operationAvailability,
        private AccountReservations $accountReservations,
        private Transactions $transactionManager,
    ) {
        $this->reservations = $this->accountReservations;
        $this->transactions = $this->transactionManager;
    }

    public function assertAvailable(): void
    {
        $this->operationAvailability->require('account.registration');
    }

    /** @param array{username: string, email: string} $keys */
    public function request(
        #[SensitiveParameter] RegistrationInput $input,
        array $keys,
        #[SensitiveParameter] string $passwordHash,
        DateTimeImmutable $now,
    ): ?ConfirmationMessage {
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $identity = Identity::create();

        return $this->transactions->run(
            function () use ($input, $keys, $passwordHash, $now, $identity): ?ConfirmationMessage {
                $this->reservations->guardPolicy();
                $conflicts = $this->reservations->conflicts($keys['username'], $keys['email']);
                if (1 === \count($conflicts) && $this->reservations->isLocalReservation($conflicts[0])
                    && $conflicts[0]['pending_until'] > $now->format('Y-m-d H:i:s.u')
                    && $conflicts[0]['email_key'] === $keys['email']) {
                    return $this->issue(
                        (string) $conflicts[0]['id'],
                        (string) $conflicts[0]['email'],
                        (string) $conflicts[0]['pending_until'],
                        $now,
                        (string) $conflicts[0]['security_version'],
                    );
                }
                foreach ($conflicts as $account) {
                    if (!$this->reservations->isLocalReservation($account)
                        || $account['pending_until'] > $now->format(
                            'Y-m-d H:i:s.u',
                        )) {
                        return null;
                    }
                }
                // Check every conflict before removing any: username and email may belong to two reservations.
                foreach ($conflicts as $account) {
                    $this->accountQueries->removeExpiredReservation($account);
                }
                $expires = $now->modify('+24 hours')->format('Y-m-d H:i:s.u');
                $this->accountQueries->insertPendingAccount($identity, $input, $keys, $passwordHash, $expires, $now);

                return $this->issue($this->storageKeys->inserted(), $input->email, $expires, $now);
            },
        );
    }

    private function issue(
        string $account,
        #[SensitiveParameter] string $email,
        string $expires,
        DateTimeImmutable $now,
        string $securityVersion = '1',
    ): ConfirmationMessage {
        $this->accountQueries->revokePendingConfirmations($now, $account);
        $token = ConfirmationToken::issue();
        $this->accountQueries->insertConfirmationAction($token, $account, $expires, $securityVersion);

        return new ConfirmationMessage($email, $token, new DateTimeImmutable($expires, new DateTimeZone('UTC')));
    }

    public function resend(#[SensitiveParameter] string $emailKey, DateTimeImmutable $now): ?ConfirmationMessage
    {
        $now = $now->setTimezone(new DateTimeZone('UTC'));

        return $this->transactions->run(function () use ($emailKey, $now): ?ConfirmationMessage {
            $this->reservations->guardPolicy();
            $account = $this->accountQueries->reservationByEmail($emailKey);
            if (false === $account || !$this->reservations->isLocalReservation($account)
                || $account['pending_until'] <= $now->format('Y-m-d H:i:s.u')) {
                return null;
            }

            return $this->issue(
                (string) $account['id'],
                (string) $account['email'],
                (string) $account['pending_until'],
                $now,
                (string) $account['security_version'],
            );
        });
    }
}
