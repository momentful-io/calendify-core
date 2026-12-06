<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Console;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\ClientCredentialsInterface;
use Calendify\Core\Api\IdentityAccess\Dto\ClientCredential;
use Calendify\Core\Api\IdentityAccess\ServiceAccountsInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Operations\InstallationInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Console\OperatorErrors;
use DateTimeImmutable;
use DateTimeZone;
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

/** Trusted local credential delivery; Core alone owns account/grant/scope/lifetime authority.
 * Console, installation, account, credential, identity and logging contracts are explicit here.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[AsCommand(name: 'calendify:clients', description: 'Create integration accounts; inspect, issue or revoke scoped API credentials through Core')]
final class ClientCredentialCommand extends Command
{
    private const OPTIONS = ['after', 'limit', 'scope', 'scope-id', 'actions', 'expires'];

    public function __construct(
        private readonly InstallationInterface $installation,
        private readonly ServiceAccountsInterface $accounts,
        private readonly ClientCredentialsInterface $credentials,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('operation', InputArgument::OPTIONAL, 'create-account, list, show, issue or revoke', 'list');
        $this->addArgument(
            'id',
            InputArgument::OPTIONAL,
            'Account name for create-account; account UUID for issue/list; credential UUID for show/revoke',
        );
        $this->addOption(
            'administrator',
            null,
            InputOption::VALUE_REQUIRED,
            'Verified current administrator UUID; local operator only',
        );
        foreach (
            [
                'after' => 'List continuation UUID',
                'limit' => 'List page size, 1..50 (default 25)',
                'scope' => 'publisher or publication',
                'scope-id' => 'Existing scope public UUID',
                'actions' => 'Explicit JSON array of delegated action keys',
                'expires' => 'Explicit UTC expiry, YYYY-MM-DDTHH:MM:SSZ',
            ] as $name => $description
        ) {
            $this->addOption($name, null, InputOption::VALUE_REQUIRED, $description);
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $operation = $this->text($input->getArgument('operation'));
            $this->options($input, $operation);
            $actor = $this->installation->existingAdministrator(
                Identity::fromString($this->text($input->getOption('administrator'))),
            );
            $id = $input->getArgument('id');
            $value = match ($operation) {
                'create-account' => [
                    'status' => 'integration_created',
                    'account' => (string) $this->accounts->create($actor, $this->text($id)),
                ],
                'list' => $this->page($actor, $input),
                'show' => $this->row($this->credentials->credential($actor, Identity::fromString($this->text($id)))),
                'issue' => $this->issue($actor, $input),
                'revoke' => $this->revoke($actor, Identity::fromString($this->text($id))),
                default => throw new InvalidInput('credential.invalid_operation'),
            };
            $output->writeln(
                json_encode($value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
                OutputInterface::OUTPUT_RAW,
            );

            return self::SUCCESS;
        } catch (InvalidArgumentException|JsonException) {
            $output->writeln('{"code":"credential.invalid_input"}');

            return self::INVALID;
        } catch (DomainException $failure) {
            $output->writeln(
                json_encode(['code' => OperatorErrors::code($failure, 'credential.operation_refused')],
                    \JSON_THROW_ON_ERROR),
            );

            return self::FAILURE;
        } catch (Throwable $failure) {
            $this->logger->warning('credential.administration_failed', ['failure_class' => $failure::class]);
            $output->writeln('{"code":"credential.operation_refused"}');

            return self::FAILURE;
        }
    }

    private function text(mixed $value): string
    {
        if (!\is_string($value) || '' === $value) {
            throw new InvalidInput('credential.invalid_input');
        }

        return $value;
    }

    private function options(InputInterface $input, string $operation): void
    {
        $allowed = match ($operation) {
            'list' => ['after', 'limit'],
            'issue' => ['scope', 'scope-id', 'actions', 'expires'],
            'create-account', 'show', 'revoke' => [],
            default => throw new InvalidInput('credential.invalid_operation'),
        };
        foreach (array_diff(self::OPTIONS, $allowed) as $key) {
            if (null !== $input->getOption($key)) {
                throw new InvalidInput('credential.invalid_options');
            }
        }
    }

    /** @return array<string,mixed> */
    private function page(AuthenticatedAccount $actor, InputInterface $input): array
    {
        $limit = null === $input->getOption('limit') ? '25' : $this->text($input->getOption('limit'));
        if (!preg_match('/\A(?:[1-9]|[1-4][0-9]|50)\z/', $limit)) {
            throw new InvalidInput('credential.invalid_page');
        }
        $id = $input->getArgument('id');
        $after = $input->getOption('after');
        $page = $this->credentials->credentials(
            $actor,
            null === $id ? null : Identity::fromString($this->text($id)),
            null === $after ? null : Identity::fromString($this->text($after)),
            (int) $limit,
        );

        return [
            'items' => array_map($this->row(...), $page->items),
            'next' => null === $page->next ? null : (string) $page->next,
        ];
    }

    /** @return array<string,mixed> */
    private function row(ClientCredential $credential): array
    {
        return [
            'id' => (string) $credential->id,
            'account' => (string) $credential->account,
            'scope' => ['kind' => $credential->scope->kind, 'id' => (string) $credential->scope->id],
            'actions' => $credential->actions,
            'createdAt' => $credential->createdAt->format('Y-m-d\TH:i:s.u\Z'),
            'expiresAt' => $credential->expiresAt->format('Y-m-d\TH:i:s.u\Z'),
            'revokedAt' => $credential->revokedAt?->format('Y-m-d\TH:i:s.u\Z'),
        ];
    }

    /** @return array<string,mixed> Explicit one-time local output; never copied to logger context. */
    private function issue(AuthenticatedAccount $actor, InputInterface $input): array
    {
        $scopeId = Identity::fromString($this->text($input->getOption('scope-id')));
        $scope = match ($input->getOption('scope')) {
            'publisher' => RoleScope::publisher($scopeId),
            'publication' => RoleScope::publication($scopeId),
            default => throw new InvalidInput('credential.invalid_scope'),
        };
        $text = $this->text($input->getOption('actions'));
        if (\strlen($text) > 8192) {
            throw new InvalidInput('credential.invalid_actions');
        }
        $actions = json_decode($text, true, 8, \JSON_THROW_ON_ERROR);
        if (!\is_array($actions) || !array_is_list($actions)) {
            throw new InvalidInput('credential.invalid_actions');
        }
        $expiry = $this->text($input->getOption('expires'));
        $expires = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $expiry, new DateTimeZone('UTC'));
        if (false === $expires || $expires->format('Y-m-d\TH:i:s\Z') !== $expiry) {
            throw new InvalidInput('credential.invalid_expiry');
        }
        $result = $this->credentials->issue(
            $actor,
            Identity::fromString($this->text($input->getArgument('id'))),
            $scope,
            $actions,
            $expires,
        );

        return [
            'status' => 'issued',
            'id' => (string) $result->secret->selector,
            'secret' => $result->secret->reveal(),
            'expiresAt' => $result->expiresAt->format('Y-m-d\TH:i:s.u\Z'),
        ];
    }

    /** @return array<string,string> */
    private function revoke(AuthenticatedAccount $actor, Identity $id): array
    {
        $this->credentials->revoke($actor, $id);

        return ['status' => 'revoked', 'id' => (string) $id];
    }
}
