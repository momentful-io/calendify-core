<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Console;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\AccountAdministrationInterface;
use Calendify\Core\Api\IdentityAccess\Dto\ManagedAccount;
use Calendify\Core\Api\Operations\InstallationInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Console\OperatorErrors;
use DomainException;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** Trusted local operator adapter; existingAdministrator never grants authority.
 * Concrete Core DTO/operation and Console types make this boundary explicit.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[AsCommand(name: 'calendify:account', description: 'List/show accounts or explicitly enable/block a verified account through Core')]
final class AccountAdministrationCommand extends Command
{
    public function __construct(
        private readonly InstallationInterface $installation,
        private readonly AccountAdministrationInterface $accounts,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('operation', InputArgument::OPTIONAL, 'list, show, enable or block', 'list');
        $this->addArgument('id', InputArgument::OPTIONAL, 'Target public account UUID');
        $this->addOption(
            'administrator',
            null,
            InputOption::VALUE_REQUIRED,
            'Current administrator UUID; trusted local operator only',
        );
        $this->addOption(
            'expected-version',
            null,
            InputOption::VALUE_REQUIRED,
            'Current target version required for enable/block',
        );
        $this->addOption(
            'reason',
            null,
            InputOption::VALUE_REQUIRED,
            'Restricted audit reason required for enable/block',
        );
        $this->addOption('after', null, InputOption::VALUE_REQUIRED, 'List continuation UUID');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'List page size, 1..50', '25');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $actor = $this->installation->existingAdministrator(
                Identity::fromString($this->text($input->getOption('administrator'))),
            );
            $operation = $input->getArgument('operation');
            if ('list' === $operation && null === $input->getArgument('id')) {
                $after = $input->getOption('after');
                $page = $this->accounts->accounts(
                    $actor,
                    null === $after ? null : Identity::fromString($this->text($after)),
                    $this->limit($input),
                );
                $value = [
                    'items' => array_map($this->row(...), $page->items),
                    'next' => null === $page->next ? null : (string) $page->next,
                ];
            } else {
                $id = Identity::fromString($this->text($input->getArgument('id')));
                $account = match ($operation) {
                    'show' => $this->accounts->account($actor, $id),
                    'enable', 'block' => $this->accounts->state(
                        $actor,
                        $id,
                        $this->text($input->getOption('expected-version')),
                        'enable' === $operation,
                        $this->text($input->getOption('reason')),
                    ),
                    default => throw new InvalidInput('account.invalid_operation'),
                };
                $value = $this->row($account);
            }
            $output->writeln(
                json_encode($value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
                OutputInterface::OUTPUT_RAW,
            );

            return self::SUCCESS;
        } catch (InvalidArgumentException) {
            $output->writeln('{"code":"account.invalid_input"}');

            return self::INVALID;
        } catch (DomainException $failure) {
            $output->writeln(
                json_encode(['code' => OperatorErrors::code($failure, 'account.operation_refused')],
                    \JSON_THROW_ON_ERROR),
            );

            return self::FAILURE;
        } catch (Throwable $failure) {
            $this->logger->warning('account.administration_failed', ['failure_class' => $failure::class]);
            $output->writeln('{"code":"account.operation_refused"}');

            return self::FAILURE;
        }
    }

    private function text(mixed $value): string
    {
        return \is_string($value) ? $value : throw new InvalidInput('account.invalid_input');
    }

    private function limit(InputInterface $input): int
    {
        $value = $this->text($input->getOption('limit'));
        if (!preg_match('/\A[1-9][0-9]?\z/', $value)) {
            throw new InvalidInput('request.invalid_limit');
        }

        return (int) $value;
    }

    /** @return array<string,string> */
    private function row(ManagedAccount $account): array
    {
        return [
            'id' => (string) $account->id,
            'username' => $account->username,
            'kind' => $account->kind,
            'state' => $account->state,
            'version' => $account->version,
        ];
    }
}
