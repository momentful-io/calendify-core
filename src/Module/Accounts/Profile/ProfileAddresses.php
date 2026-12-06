<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Profile;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Dto\ProfileAddress;
use Calendify\Core\Api\IdentityAccess\ProfileAddressesInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Accounts\Persistence\AccountStore;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Installation\InstallationGuard;

/** One read path for the fixed address column on human and managed accounts. @internal */
final readonly class ProfileAddresses implements ProfileAddressesInterface
{
    public function __construct(
        private Transactions $transactionManager,
        private InstallationGuard $installationGuard,
        private AccountStore $accountStore,
        private CurrentAccount $currentAccount,
        private AccountProfiles $accountProfiles,
    ) {}

    public function resolve(?AuthenticatedAccount $actor, string $slug): ?ProfileAddress
    {
        $slug = self::normalize($slug);

        return $this->transactionManager->read(function () use ($actor, $slug): ?ProfileAddress {
            $this->installationGuard->check();

            return $this->admit($actor, $this->accountStore->profileBySlug($slug));
        });
    }

    /** Normalize the initial fixed address, independently of the changeable login username. */
    public static function normalize(string $slug): string
    {
        if (!preg_match('/\A[a-z0-9][a-z0-9_-]{0,179}\z/i', $slug)) {
            throw new InvalidInput('profile.invalid_slug');
        }

        return strtolower($slug);
    }

    /** Admit metadata before returning even a public address.
     * @param array<string,mixed>|false $row
     */
    private function admit(?AuthenticatedAccount $actor, array|false $row): ?ProfileAddress
    {
        $account = null === $actor ? null : ($this->currentAccount)->read($actor);
        if (!$this->accountProfiles->visible($row, $account, $actor)) {
            return null;
        }

        return new ProfileAddress(
            Identity::fromBytes((string) $row['public_uuid']),
            null === $row['public_slug'] ? null : (string) $row['public_slug'],
        );
    }

    public function get(?AuthenticatedAccount $actor, Identity $id): ?ProfileAddress
    {
        return $this->transactionManager->read(function () use ($actor, $id): ?ProfileAddress {
            $this->installationGuard->check();

            return $this->admit($actor, $this->accountStore->profileMetadata($id));
        });
    }
}
