<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Operations\Console;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\RoleAssignmentsInterface as RoleAssignments;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Operations\InstallationInterface as Installation;
use Calendify\Core\Api\Value\Identity;
use DomainException;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Privileged local composition of Core setup/assignment boundaries; never an HTTP endpoint.
 * Console, identity, role and logging collaborators are explicit adapter types.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[AsCommand(name: 'calendify:setup', description: 'Privileged local Core installation, first-administrator claim and explicit Provider grant')]
final class SetupCommand extends Command
{
    public function __construct(
        private readonly Installation $installer,
        private readonly RoleAssignments $roles,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument(
            'operation',
            InputArgument::OPTIONAL,
            'install, claim-administrator or grant-provider',
            'install',
        );
        $this->addArgument(
            'account',
            InputArgument::OPTIONAL,
            'Verified account to claim, or current administrator for grant-provider',
        );
        $this->addArgument('target', InputArgument::OPTIONAL, 'Explicit target account for grant-provider');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $result = $this->perform(
                $input->getArgument('operation'),
                $input->getArgument('account'),
                $input->getArgument('target'),
            );
            $output->writeln(json_encode($result, \JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (InvalidArgumentException) {
            $output->writeln('{"code":"setup.invalid_input"}');

            return self::INVALID;
        } catch (DomainException) {
            $this->logger->warning('setup.denied');
            $output->writeln('{"code":"setup.denied"}');

            return self::FAILURE;
        } catch (Throwable $failure) {
            $this->logger->error('setup.unavailable', ['failure_class' => $failure::class]);
            $output->writeln('{"code":"setup.unavailable"}');

            return self::FAILURE;
        }
    }

    /** @return array<string, string> */
    private function perform(mixed $operation, mixed $account, mixed $target): array
    {
        if ('install' === $operation && null === $account && null === $target) {
            return ['status' => 'installed', 'namespace' => (string) $this->installer->install()];
        }
        if (!\is_string($account)) {
            throw new InvalidInput('setup.invalid_input');
        }
        $identity = Identity::fromString($account);
        if ('claim-administrator' === $operation && null === $target) {
            $actor = $this->installer->claimFirstAdministrator($identity);

            return ['status' => 'administrator_claimed', 'account' => (string) $actor->id];
        }
        if ('grant-provider' === $operation && \is_string($target)) {
            $actor = $this->installer->existingAdministrator($identity);
            $role = $this->roles->named($actor, 'calendify.provider');
            $assignment = $this->roles->assign(
                $actor,
                Identity::fromString($target),
                $role['id'],
                $role['version'],
                RoleScope::global(),
            );

            return ['status' => 'provider_granted', 'assignment' => (string) $assignment];
        }

        throw new InvalidInput('setup.invalid_input');
    }
}
