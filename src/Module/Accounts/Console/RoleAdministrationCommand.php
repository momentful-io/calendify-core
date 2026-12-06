<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Console;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Dto\RoleDefinition;
use Calendify\Core\Api\IdentityAccess\RoleAssignmentsInterface;
use Calendify\Core\Api\IdentityAccess\RoleDefinitionsInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Operations\InstallationInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\KnownActions;
use Calendify\Core\Shared\Console\OperatorErrors;
use DomainException;
use InvalidArgumentException;
use JsonException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** Trusted operator transport over current Core role operations, never direct SQL.
 * Concrete API/Console/value types describe this composition boundary.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[AsCommand(
    name: 'calendify:roles',
    description: 'Inspect configured role definitions, assign/revoke current scoped grants, or list all known actions',
)]
final class RoleAdministrationCommand extends Command
{
    public function __construct(
        private readonly InstallationInterface $installation,
        private readonly RoleDefinitionsInterface $roles,
        private readonly RoleAssignmentsInterface $assignments,
        private readonly LoggerInterface $logger,
        private readonly KnownActions $knownActions,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('operation', InputArgument::OPTIONAL, 'list, show, assign, revoke or actions', 'list');
        $this->addArgument('id', InputArgument::OPTIONAL, 'Role UUID; assign: target account; revoke: assignment UUID');
        $this->addOption(
            'administrator',
            null,
            InputOption::VALUE_REQUIRED,
            'Current administrator UUID; trusted local operator only',
        );
        $this->addOption('expected-version', null, InputOption::VALUE_REQUIRED, 'Assign: current role revision');
        $this->addOption('role', null, InputOption::VALUE_REQUIRED, 'Assign: public role UUID');
        $this->addOption(
            'scope',
            null,
            InputOption::VALUE_REQUIRED,
            'Assign: global, publisher or publication',
            'global',
        );
        $this->addOption('scope-id', null, InputOption::VALUE_REQUIRED, 'Assign: publisher/publication UUID');
        $this->addOption('after', null, InputOption::VALUE_REQUIRED, 'List continuation UUID');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'List page size, 1..50', '25');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ('actions' === $input->getArgument('operation')) {
            // Static installation metadata; no administrator is necessary.
            $output->writeln(
                json_encode(['actions' => $this->knownActions->list()], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
                OutputInterface::OUTPUT_RAW,
            );

            return self::SUCCESS;
        }
        try {
            $actor = $this->installation->existingAdministrator(
                Identity::fromString($this->text($input->getOption('administrator'))),
            );
            $value = $this->perform($actor, $input);
            $output->writeln(
                json_encode($value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
                OutputInterface::OUTPUT_RAW,
            );

            return self::SUCCESS;
        } catch (InvalidArgumentException|JsonException) {
            $output->writeln('{"code":"roles.invalid_input"}');

            return self::INVALID;
        } catch (DomainException $failure) {
            $output->writeln(
                json_encode(['code' => OperatorErrors::code($failure, 'roles.operation_refused')], \JSON_THROW_ON_ERROR),
            );

            return self::FAILURE;
        } catch (Throwable $failure) {
            $this->logger->warning('roles.administration_failed', ['failure_class' => $failure::class]);
            $output->writeln('{"code":"roles.operation_refused"}');

            return self::FAILURE;
        }
    }

    private function text(mixed $value): string
    {
        return \is_string($value) ? $value : throw new InvalidInput('roles.invalid_input');
    }

    /** @return array<string,mixed> */
    private function perform(AuthenticatedAccount $actor, InputInterface $input): array
    {
        $operation = $input->getArgument('operation');
        if ('list' === $operation && null === $input->getArgument('id')) {
            $after = $input->getOption('after');
            $page = $this->roles->page(
                $actor,
                null === $after ? null : Identity::fromString($this->text($after)),
                $this->limit($input),
            );

            return [
                'items' => array_map($this->row(...), $page['items']),
                'next' => null === $page['next'] ? null : (string) $page['next'],
            ];
        }
        $value = $this->text($input->getArgument('id'));
        if ('assign' === $operation) {
            $id = $this->assignments->assign(
                $actor,
                Identity::fromString($value),
                Identity::fromString($this->text($input->getOption('role'))),
                $this->text($input->getOption('expected-version')),
                $this->scope($input),
            );

            return ['assignment' => (string) $id];
        }
        if ('revoke' === $operation) {
            $this->assignments->revoke($actor, Identity::fromString($value));

            return ['status' => 'revoked'];
        }
        $role = match ($operation) {
            'show' => $this->roles->get($actor, Identity::fromString($value)),
            default => throw new InvalidInput('roles.invalid_input'),
        };

        return $this->row($role);
    }

    private function limit(InputInterface $input): int
    {
        $value = $this->text($input->getOption('limit'));
        if (!preg_match('/\A[1-9][0-9]?\z/', $value)) {
            throw new InvalidInput('request.invalid_limit');
        }

        return (int) $value;
    }

    private function scope(InputInterface $input): RoleScope
    {
        $id = $input->getOption('scope-id');

        return match ($input->getOption('scope')) {
            'global' => null === $id ? RoleScope::global() : throw new InvalidInput('roles.invalid_scope'),
            'publisher' => RoleScope::publisher(Identity::fromString($this->text($id))),
            'publication' => RoleScope::publication(Identity::fromString($this->text($id))),
            default => throw new InvalidInput('roles.invalid_scope'),
        };
    }

    /** @return array<string,mixed> */
    private function row(RoleDefinition $role): array
    {
        return [
            'id' => (string) $role->id,
            'key' => $role->key,
            'label' => $role->label,
            'version' => $role->version,
            'permissions' => $role->permissions,
        ];
    }
}
