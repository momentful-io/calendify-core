<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Accounts;

use Calendify\Core\Api\IdentityAccess\Dto\RegistrationInput;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Authentication\Login;
use Calendify\Core\Module\Accounts\Authentication\LoginWorkflow;
use Calendify\Core\Module\Accounts\Registration\Registration;
use Calendify\Core\Module\Accounts\Registration\RegistrationConfirmation;
use Calendify\Core\Module\Accounts\Registration\RegistrationPolicy;
use Calendify\Core\Module\Accounts\Registration\RegistrationWorkflow;
use Calendify\Core\Shared\Persistence\Identity\IdentityTable;
use Calendify\Core\Shared\Persistence\Identity\StorageKeys;
use Calendify\Core\Shared\Security\SecurityLimits;
use Calendify\Core\Tests\Fixtures\Access\SyntheticRoleRules;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use LogicException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/** Entirely invented accounts, actual Core registration/confirmation/password operations. */
final class TestAccounts
{
    public const PASSWORD = 'invented uncommon password 29';
    public readonly PasswordHasherInterface $hasher;
    public readonly SecurityLimits $limits;
    public readonly MockClock $clock;
    public readonly Login $login;
    public readonly Registration $registration;
    public readonly RecordingConfirmations $mail;
    public readonly ClientAddress $address;
    public readonly string $securityDirectory;
    private readonly ContainerBuilder $injectedServices;

    public function __construct(private readonly Connection $connection, int $passwordCost = 4)
    {
        // Real Symfony hashing with a cheap work factor in synthetic fixtures only.
        // Serving-process tests independently verify the unmodified production policy.
        $this->hasher = (new PasswordHasherFactory(['local' => ['algorithm' => 'auto', 'cost' => $passwordCost]],
        ))->getPasswordHasher('local');
        $this->clock = new MockClock('2026-10-25T12:00:00+00:00');
        FixturePolicies::configure($connection, ['clock' => $this->clock]);
        $this->injectedServices = InjectedServices::forConnection($connection);
        $this->securityDirectory = sys_get_temp_dir() . '/calendify-auth-security-' . bin2hex(random_bytes(12));
        $this->limits = new SecurityLimits($this->securityDirectory, str_repeat('synthetic-only-key', 3));
        $this->address = new ClientAddress('192.0.2.21');
        $this->login = new Login(InjectedServices::make(LoginWorkflow::class, [$connection], $this->injectedServices),
            $this->hasher,
            $this->limits,
            $this->clock,
            $this->hasher->hash('public non-account dummy value'));
        $this->mail = new RecordingConfirmations($connection);
        $this->registration = new Registration(
            InjectedServices::make(RegistrationWorkflow::class, [$connection], $this->injectedServices),
            InjectedServices::make(RegistrationConfirmation::class, [$connection], $this->injectedServices),
            $this->hasher,
            $this->clock,
            new RegistrationPolicy(['password123', '12345678']),
            $this->mail,
            $this->limits,
        );
    }

    public function active(string $username, string $email): AuthenticatedAccount
    {
        $this->registration->request(new RegistrationInput($username, $email, self::PASSWORD), $this->address);
        $message = $this->mail->messages[\count($this->mail->messages) - 1];
        $this->registration->confirm($message->token->reveal(), $this->address);

        return $this->login->password($username, self::PASSWORD, $this->address);
    }

    /** @param list<string> $permissions */
    public function role(array $permissions, ?string $key = null): string
    {
        if (null !== $key) {
            $existing = $this->connection->fetchOne('SELECT id FROM role WHERE role_key=?', [$key]);
            if (false !== $existing) {
                $installed = FixturePolicies::roles($this->connection)->permissions($key);
                if ([] !== array_diff($permissions, $installed)) {
                    throw new LogicException('test.installed_role_mismatch');
                }

                return (string) $existing;
            }
        }
        $key ??= 'example.test.' . Identity::create();
        $rules = FixturePolicies::roles($this->connection);
        if (!$rules instanceof SyntheticRoleRules) {
            throw new LogicException('test.synthetic_role_configuration_required');
        }
        $rules->define($key, $permissions);
        $this->connection->insert('role', [
            'public_uuid' => Identity::create()->bytes(),
            'role_key' => $key,
            'label' => 'Invented test role',
        ], ['public_uuid' => ParameterType::BINARY]);
        $role = (new StorageKeys($this->connection))->inserted();

        return $role;
    }

    public function roleVersion(Identity $id): string
    {
        return self::roleVersionFor($this->connection, $id);
    }

    /** Read the current configured consent revision for a stable synthetic catalogue identity. */
    public static function roleVersionFor(Connection $connection, Identity $id): string
    {
        $key = $connection->fetchOne(
            'SELECT role_key FROM role WHERE public_uuid=?',
            [$id->bytes()],
            [ParameterType::BINARY],
        );

        return FixturePolicies::roles($connection)->version((string) $key);
    }

    public function grant(AuthenticatedAccount $actor, string $role, ?Identity $publisher = null): void
    {
        $publisherId = null === $publisher
            ? null
            : (new StorageKeys($this->connection))->find(
                IdentityTable::Account,
                $publisher,
            );
        $this->connection->insert(
            'role_assignment',
            [
                'public_uuid' => Identity::create()->bytes(),
                'account_id' => $this->internal($actor),
                'role_id' => $role,
                'publisher_id' => $publisherId,
                'scope_key' => null === $publisherId ? 'global' : 'publisher:' . $publisherId,
            ],
            ['public_uuid' => ParameterType::BINARY],
        );
    }

    public function internal(AuthenticatedAccount $actor): string
    {
        return (string) (new StorageKeys($this->connection))->find(IdentityTable::Account, $actor->id);
    }
}
