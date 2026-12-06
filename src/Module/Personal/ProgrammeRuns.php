<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\PersonalUse\Dto\ProgrammeRun;
use Calendify\Core\Api\PersonalUse\Dto\ProgrammeRunPage;
use Calendify\Core\Api\PersonalUse\ProgrammeRunsInterface;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Accounts\Persistence\OwnershipQueries;
use Calendify\Core\Module\Calendar\Preparation\CandidateChangeCapture;
use Calendify\Core\Module\Personal\Persistence\ProgrammeRunQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Access\OperationAvailability;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Shared\Text\PublicationTexts;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use DateTimeZone;
use Psr\Clock\ClockInterface;

/**
 * One live run/own participation operation, reusing current account, graph and ownership rules.
 * DTO/value/SQL/policy dependencies remain explicit here rather than adding per-step services.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class ProgrammeRuns implements ProgrammeRunsInterface
{
    public function __construct(
        private ClockInterface $clock,
        private TypeRegistry $types,
        private Transactions $transactionManager,
        private ProgrammeRunQueries $programmeRunQueries,
        private OwnershipQueries $ownershipQueries,
        private CandidateChangeCapture $candidateChangeCapture,
        private PublicationAccess $publicationAccess,
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
        private PublicationQueries $publicationQueries,
        private OperationLog $operationLog,
        private OperationAvailability $operationAvailability,
        private ProgrammeProgress $programmeProgress,
        private RoleGrants $roleGrants,
    ) {}

    public function start(
        AuthenticatedAccount $actor,
        Identity $run,
        Identity $programme,
        string $anchorDate,
        string $timezone,
        string $locale = 'en',
    ): ProgrammeRun {
        $this->operationAvailability->require('programme.start');
        $date = (string) CivilDate::fromString($anchorDate);
        (new LocalTimeResolver())->timezone($timezone);
        $this->locale($locale);

        return $this->transactionManager->run(
            function () use ($actor, $run, $programme, $date, $timezone, $locale): ProgrammeRun {
                $account = $this->account($actor, true);
                $queries = $this->programmeRunQueries;
                $row = $queries->exists($run) ? $this->own($account, $run, true) : null;
                $programmeKey = $this->startable($programme, $account);
                if (null !== $row) {
                    if ($row['collection_uuid'] !== $programme->bytes() || $date !== $row['anchor_date']
                        || $timezone !== $row['timezone']) {
                        throw new OperationFailed('programme.run_conflict');
                    }

                    return $this->views([$row], $account, $locale)[0];
                }
                $now = $this->clock->now();
                $internal = $queries->insert(
                    $account->id,
                    $run,
                    $programmeKey,
                    $date,
                    $timezone,
                    $now
                        ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
                );
                $ownership = $this->ownershipQueries;
                $ownership->addOwner(
                    $ownership->createScope(new OwnershipTarget('run', $run), $internal, true),
                    $account->id,
                );
                $this->candidateChangeCapture->changed([$programmeKey]);
                $this->operationLog->record('programme.start', 'success', $now, $account, $run);

                return $this->views([$this->own($account, $run)], $account, $locale)[0];
            },
        );
    }

    private function locale(string $locale): void
    {
        if (\strlen($locale) > 35 || !preg_match('/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/', $locale)) {
            throw new InvalidInput('publication.invalid_locale');
        }
    }

    private function account(AuthenticatedAccount $actor, bool $write = false): AccountAuthority
    {
        $this->installationGuard->check();
        $current = $write ? ($this->currentAccount)->lock($actor) : ($this->currentAccount)->read($actor);
        $account = $current['authority'];
        if ('user' !== $current['kind'] || null !== $account->client) {
            throw new AuthorizationDenied(
                $account,
                'personal.interactive',
                publicCode: 'selection.interactive_owner_required',
            );
        }

        return $account;
    }

    /** @return array<string,mixed> */
    private function own(AccountAuthority $account, Identity $run, bool $write = false): array
    {
        return ($this->programmeRunQueries)->owned($account->id, $run, $write)
            ?: throw new AuthorizationDenied(
                $account, 'programme.read', $run, 'resource.not_found',
            );
    }

    private function startable(Identity $programme, AccountAuthority $account): string
    {
        $access = $this->publicationAccess;
        $root = $access->metadata($programme);
        if (false === $root || 'collection' !== $root['kind'] || !$access->readable($root, $account)) {
            throw new AuthorizationDenied($account, 'programme.start', $programme, 'resource.not_found');
        }
        if (!$this->types->definition((string) $root['type_key'])->personallyStartable) {
            throw new OperationFailed('programme.not_startable');
        }

        return (string) $root['id'];
    }

    /** @param list<array<string,mixed>> $rows Current own rows only
     * @return list<ProgrammeRun>
     */
    private function views(array $rows, AccountAuthority $account, string $locale, bool $withSpan = false): array
    {
        if ([] === $rows) {
            return [];
        }
        $metadata = $this->publicationQueries->readMetadata(
            array_values(array_unique(array_column($rows, 'collection_uuid'))),
            false,
            true,
        );
        $scope = new PublicationReadScope(account: $account, roleGrants: $this->roleGrants);
        $admitted = $this->publicationAccess->readableBatch($metadata, $account, $scope);
        $names = $this->names($admitted, $locale);
        $startable = array_values(array_filter($admitted, fn(array $root): bool => $this->types
            ->find((string) $root['type_key'])?->describe()->personallyStartable ?? false));
        $spans = $withSpan ? ($this->programmeProgress)->spans($rows, $startable, $account, $scope) : [];
        $now = $this->clock->now();
        $result = [];
        foreach ($rows as $row) {
            $name = $names[(string) $row['collection_id']] ?? null;
            $days = $spans[(string) Identity::fromBytes((string) $row['public_uuid'])] ?? null;
            $view = new ProgrammeRun(
                Identity::fromBytes((string) $row['public_uuid']),
                (string) $row['anchor_date'],
                (string) $row['timezone'],
                (string) $row['state'],
                null === $name ? null : Identity::fromBytes((string) $row['collection_uuid']),
                $name[0] ?? null,
                $name[1] ?? null,
                ...
                ProgrammeProgress::fields((string) $row['anchor_date'], (string) $row['timezone'], $now, $days),
            );
            $result[] = $view;
        }

        return $result;
    }

    /** @param list<array<string,mixed>> $admitted Independently readable metadata
     * @return array<string,array{?string,?string}>
     */
    private function names(array $admitted, string $locale): array
    {
        $chains = [];
        $languages = [];
        foreach ($admitted as $row) {
            $chain = (new PublicationTexts())->chain($locale, (string) $row['default_locale']);
            $chains[(string) $row['id']] = $chain;
            $languages = [...$languages, ...$chain];
        }
        $texts = [];
        foreach (
            ($this->programmeRunQueries)->titles(
                array_keys($chains),
                array_values(array_unique($languages)),
            ) as $row
        ) {
            $texts[(string) $row['publication_id']][strtolower((string) $row['locale'])] = (string) $row['title'];
        }
        $result = [];
        foreach ($chains as $id => $chain) {
            $result[$id] = [null, null];
            foreach ($chain as $language) {
                if (isset($texts[$id][$language])) {
                    $result[$id] = [$texts[$id][$language], $language];
                    break;
                }
            }
        }

        return $result;
    }

    public function get(AuthenticatedAccount $actor, Identity $run, string $locale = 'en'): ProgrammeRun
    {
        $this->locale($locale);

        return $this->transactionManager->read(function () use ($actor, $run, $locale): ProgrammeRun {
            $account = $this->account($actor);

            return $this->views([$this->own($account, $run)], $account, $locale, true)[0];
        });
    }

    public function page(
        AuthenticatedAccount $actor,
        string $locale = 'en',
        ?Identity $after = null,
        int $limit = 25,
        ?Identity $programme = null,
    ): ProgrammeRunPage {
        $this->locale($locale);
        if ($limit < 1 || $limit > 100) {
            throw new InvalidInput('programme.invalid_page_size');
        }

        return $this->transactionManager->read(
            function () use ($actor, $locale, $after, $limit, $programme): ProgrammeRunPage {
                $account = $this->account($actor);
                $collection = null === $programme ? null : $this->readableProgramme($programme, $account);
                $rows = $this->programmeRunQueries->page($account->id, $after, $limit, $collection);
                $more = \count($rows) > $limit;
                $rows = \array_slice($rows, 0, $limit);
                $items = $this->views($rows, $account, $locale, true);

                return new ProgrammeRunPage($items, $more ? $items[\count($items) - 1]->id : null);
            },
        );
    }

    private function readableProgramme(Identity $programme, AccountAuthority $account): string
    {
        $access = $this->publicationAccess;
        $root = $access->metadata($programme);
        if (false === $root || 'collection' !== $root['kind'] || !$access->readable($root, $account)) {
            throw new AuthorizationDenied($account, 'publication.read', $programme, 'resource.not_found');
        }

        return (string) $root['id'];
    }

    public function end(AuthenticatedAccount $actor, Identity $run, string $locale = 'en'): ProgrammeRun
    {
        $this->locale($locale);

        return $this->transactionManager->run(function () use ($actor, $run, $locale): ProgrammeRun {
            $account = $this->account($actor, true);
            $row = $this->own($account, $run, true);
            if ('ended' !== $row['state']) {
                $this->programmeRunQueries->end($account->id, (string) $row['id']);
                $this->operationLog->record('programme.end', 'success', $this->clock->now(), $account, $run);
                $row['state'] = 'ended';
            }

            return $this->views([$row], $account, $locale)[0];
        });
    }
}
