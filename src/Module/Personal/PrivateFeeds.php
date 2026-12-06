<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal;

use Calendify\Core\Api\Exception\AuthenticationFailed as AuthenticationDenied;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Dto\FeedCredential;
use Calendify\Core\Api\PersonalUse\Dto\FeedCredentialPage;
use Calendify\Core\Api\PersonalUse\Dto\IssuedFeedCredential;
use Calendify\Core\Api\PersonalUse\PrivateFeedsInterface;
use Calendify\Core\Api\PersonalUse\Value\FeedScope;
use Calendify\Core\Api\PersonalUse\Value\FeedSecret;
use Calendify\Core\Api\Publishing\Dto\PublicationLink;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Export\FormattedPublication;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Calendar\Export\PublicationExports;
use Calendify\Core\Module\Personal\Persistence\FeedCredentialQueries;
use Calendify\Core\Module\Personal\Persistence\ProgrammeRunQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationContextReader;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

/** One own-credential lifecycle and scoped export operation, not another authentication channel.
 * Current account/resource policy, DTOs and shared formatters remain explicit here.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class PrivateFeeds implements PrivateFeedsInterface
{
    public function __construct(
        private ClockInterface $clock,
        private PublicationExports $exports,
        private Transactions $transactionManager,
        private FeedCredentialQueries $feedCredentialQueries,
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
        private PublicationAccess $publicationAccess,
        private ProgrammeRunQueries $programmeRunQueries,
        private PublicationQueries $publicationQueries,
        private OperationLog $operationLog,
        private RoleGrants $roleGrants,
    ) {}

    public function issue(
        AuthenticatedAccount $actor,
        FeedScope $scope,
        ?DateTimeImmutable $expiresAt = null,
    ): IssuedFeedCredential {
        return $this->transactionManager->run(function () use ($actor, $scope, $expiresAt): IssuedFeedCredential {
            $current = $this->account($actor, true);

            return $this->create($current, $scope, $expiresAt, 'feed.issue');
        });
    }

    /**
     * @return array<string,mixed>
     */
    private function account(AuthenticatedAccount $actor, bool $write = false): array
    {
        $this->installationGuard->check();
        $current = $write ? ($this->currentAccount)->lock($actor) : ($this->currentAccount)->read($actor);
        if ('user' !== $current['kind'] || null !== $current['authority']->client) {
            throw new AuthenticationDenied('feed.unavailable');
        }

        return $current;
    }

    public function read(
        #[SensitiveParameter] string $credential,
        string $format,
        ?OccurrenceQuery $query = null,
    ): FormattedPublication {
        $secret = FeedSecret::parse($credential);
        try {
            [$row, $actor, $defaults] = $this->transactionManager->read(function () use ($secret, $query): array {
                $queries = $this->feedCredentialQueries;
                $row = $queries->find($secret->selector);
                if (false === $row || !hash_equals((string) $row['token_hash'], $secret->digest())) {
                    throw new AuthenticationDenied('feed.unavailable');
                }
                $actor = new AuthenticatedAccount(
                    Identity::fromBytes((string) $row['account_uuid']),
                    (string) $row['security_version'],
                );
                $current = $this->account($actor);
                $scope = $this->scope($row);
                $this->admit($current, $scope);
                $row = $this->verify($secret, $row, $current);
                $defaults = null !== $query ? null : $this->defaultExportQuery($current, $scope);

                return [$row, $actor, $defaults];
            });
            $scope = $this->scope($row);
            $query ??= $defaults ?? throw new LogicException('feed.missing_query');
            if ($scope->favoritesOnly) {
                $query = $query->withFilters($query->filters->withFavorites());
            }
            $exports = $this->exports->guarded(function () use ($secret, $row, $actor, $scope): void {
                $current = $this->account($actor);
                $this->verify($secret, $row, $current);
                $this->admit($current, $scope);
            });

            return match ($scope->kind) {
                'collection' => $exports->exportCollection(
                    $actor,
                    $scope->target ?? throw new LogicException('feed.invalid_scope'),
                    $query,
                    $format,
                ),
                'content' => $exports->exportEntry(
                    $actor,
                    $scope->target ?? throw new LogicException('feed.invalid_scope'),
                    $query,
                    $format,
                ),
                'programme_run' => $exports->exportProgrammeRun(
                    $actor,
                    $scope->target ?? throw new LogicException('feed.invalid_scope'),
                    $query,
                    $format,
                ),
                'agenda' => $exports->exportFavoriteSessions($actor, $query, $format, $scope->context),
                default => throw new LogicException('feed.invalid_scope'),
            };
        } catch (AuthenticationDenied|AuthorizationDenied) {
            throw new AuthenticationDenied('feed.unavailable');
        }
    }

    /**
     * @param array<string,mixed> $row
     */
    private function scope(array $row): FeedScope
    {
        $target = 'programme_run' === $row['scope_kind'] ? $row['run_uuid'] : $row['publication_uuid'];

        return new FeedScope(
            (string) $row['scope_kind'],
            null === $target ? null : Identity::fromBytes((string) $target),
            (bool) $row['favorites_only'],
            null === $row['context_uuid'] ? null : Identity::fromBytes((string) $row['context_uuid']),
            (string) $row['timezone'],
            (string) $row['locale'],
        );
    }

    /**
     * @param array<string,mixed> $current
     *
     * @return array{?string,?string,?string}
     */
    private function admit(array $current, FeedScope $scope): array
    {
        $publication = $run = $context = null;
        if ('programme_run' === $scope->kind) {
            $row = $this->activeProgrammeRun(
                $current,
                $scope->target ?? throw new LogicException('feed.invalid_scope'),
            );
            $run = (string) $row['id'];
            $this->readablePublication($current, Identity::fromBytes((string) $row['collection_uuid']), 'collection');
        } elseif (null !== $scope->target) {
            $publication = (string) $this->readablePublication($current, $scope->target, $scope->kind)['id'];
        }
        if (null !== $scope->context) {
            $context = (string) $this->readablePublication($current, $scope->context, 'collection')['id'];
        }

        return [$publication, $run, $context];
    }

    /**
     * @param array<string,mixed> $current
     *
     * @return array<string,mixed>
     */
    private function activeProgrammeRun(array $current, Identity $id): array
    {
        $row = $this->programmeRunQueries->owned((string) $current['id'], $id);
        if (false === $row || 'active' !== $row['state']) {
            throw new AuthenticationDenied('feed.unavailable');
        }

        return $row;
    }

    /**
     * @param array<string,mixed> $current
     *
     * @return array<string,mixed>
     */
    private function readablePublication(array $current, Identity $id, string $kind): array
    {
        $access = $this->publicationAccess;
        $row = $access->metadata($id);
        $scope = new PublicationReadScope(account: $current['authority'], roleGrants: $this->roleGrants);
        if (false === $row || $kind !== $row['kind'] || !$access->readable($row, $current['authority'], $scope)) {
            throw new AuthenticationDenied('feed.unavailable');
        }

        return $row;
    }

    /**
     * @param array<string,mixed> $expected
     * @param array<string,mixed> $current
     *
     * @return array<string,mixed>
     */
    private function verify(FeedSecret $secret, array $expected, array $current): array
    {
        $row = $this->feedCredentialQueries->find($secret->selector, true, (string) $current['id']);
        if (false === $row || !$this->active($row, $current)
            || !hash_equals(
                (string) $row['token_hash'],
                $secret->digest(),
            )
            || [
                $row['scope_kind'],
                $row['publication_uuid'],
                $row['run_uuid'],
                $row['context_uuid'],
                $row['favorites_only'],
                $row['timezone'],
                $row['locale'],
            ] !== [
                $expected['scope_kind'],
                $expected['publication_uuid'],
                $expected['run_uuid'],
                $expected['context_uuid'],
                $expected['favorites_only'],
                $expected['timezone'],
                $expected['locale'],
            ]) {
            throw new AuthenticationDenied('feed.unavailable');
        }

        return $row;
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $current
     */
    private function active(array $row, array $current): bool
    {
        return null === $row['revoked_at']
            && (string) $row['security_version'] === (string) $current['security_version']
            && (null === $row['expires_at'] || $this->date($row['expires_at']) > $this->clock->now());
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        return null === $value ? null : new DateTimeImmutable((string) $value, new DateTimeZone('UTC'));
    }

    /** @param array<string,mixed> $current */
    private function defaultExportQuery(array $current, FeedScope $scope): OccurrenceQuery
    {
        if ('programme_run' !== $scope->kind) {
            return OccurrenceQuery::forExport($this->clock->now(), $scope->timezone, $scope->locale);
        }
        $run = $this->activeProgrammeRun($current, $scope->target ?? throw new LogicException('feed.invalid_scope'));

        return OccurrenceQuery::forSourceExport($this->clock->now(), (string) $run['timezone'], $scope->locale);
    }

    /**
     * @param array<string,mixed> $current
     */
    private function create(
        array $current,
        FeedScope $scope,
        ?DateTimeImmutable $expiresAt,
        string $action,
    ): IssuedFeedCredential {
        $now = $this->clock->now();
        if (null !== $expiresAt && $expiresAt <= $now) {
            throw new InvalidInput('feed.invalid_expiry');
        }
        [$publication, $run, $context] = $this->admit($current, $scope);
        $secret = FeedSecret::issue();
        $queries = $this->feedCredentialQueries;
        $queries->insert(
            $secret,
            $scope,
            $current,
            $publication,
            $run,
            $context,
            $this->stamp($now),
            null === $expiresAt ? null : $this->stamp($expiresAt),
        );
        $this->operationLog->record($action, 'success', $now, $current['authority'], $secret->selector);
        $row = $queries->find($secret->selector, true, (string) $current['id'])
            ?: throw new LogicException(
                'feed.issuance_missing',
            );

        return new IssuedFeedCredential($this->view($row, $current), $secret);
    }

    private function stamp(DateTimeImmutable $value): string
    {
        return $value->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $current
     */
    private function view(array $row, array $current): FeedCredential
    {
        return new FeedCredential(
            Identity::fromBytes((string) $row['public_uuid']),
            $this->scope($row),
            $this->date($row['created_at']) ?? throw new LogicException('feed.invalid_date'),
            $this->date($row['expires_at']),
            $this->date($row['revoked_at']),
            $this->active($row, $current),
        );
    }

    public function rotate(AuthenticatedAccount $actor, Identity $id): IssuedFeedCredential
    {
        return $this->transactionManager->run(function () use ($actor, $id): IssuedFeedCredential {
            $current = $this->account($actor, true);
            $queries = $this->feedCredentialQueries;
            $row = $queries->find($id, false, (string) $current['id']);
            if (false === $row || !$this->active($row, $current)) {
                throw new AuthorizationDenied($current['authority'], 'feed.manage', $id, 'resource.not_found');
            }
            $this->admit($current, $this->scope($row));
            $row = $queries->find($id, true, (string) $current['id'], true)
                ?: throw new AuthenticationDenied(
                    'feed.unavailable',
                );
            $issued = $this->create($current, $this->scope($row), $this->date($row['expires_at']), 'feed.rotate');
            $queries->revoke((string) $current['id'], $id, $this->stamp($this->clock->now()));

            return $issued;
        });
    }

    public function revoke(AuthenticatedAccount $actor, Identity $id): void
    {
        $this->transactionManager->run(function () use ($actor, $id): void {
            $current = $this->account($actor, true);
            $queries = $this->feedCredentialQueries;
            $row = $queries->find($id, true, (string) $current['id'], true);
            if (false !== $row && null === $row['revoked_at']) {
                $queries->revoke((string) $current['id'], $id, $this->stamp($this->clock->now()));
                $this->operationLog->record('feed.revoke', 'success', $this->clock->now(), $current['authority'], $id);
            }
        });
    }

    public function page(
        AuthenticatedAccount $actor,
        ?Identity $after = null,
        int $limit = 25,
        string $locale = 'en',
    ): FeedCredentialPage {
        if ($limit < 1 || $limit > 100 || !preg_match('/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/', $locale)
            || \strlen(
                $locale,
            ) > 35) {
            throw new InvalidInput('feed.invalid_page');
        }

        return $this->transactionManager->read(function () use ($actor, $after, $limit, $locale): FeedCredentialPage {
            $current = $this->account($actor);
            $rows = $this->feedCredentialQueries->page((string) $current['id'], $after, $limit);
            $more = \count($rows) > $limit;
            $selected = \array_slice($rows, 0, $limit);
            $captions = $this->captions($selected, $current, $locale);
            $items = [];
            foreach ($selected as $row) {
                $view = $this->view($row, $current);
                $item = new FeedCredential(
                    $view->id, $view->scope, $view->createdAt, $view->expiresAt, $view->revokedAt, $view->active,
                    $captions[bin2hex((string) ($row['source_uuid'] ?? ''))] ?? null, $row['anchor_date'] ?? null,
                );
                $items[] = $item;
            }
            $last = end($items);

            return new FeedCredentialPage($items, $more && false !== $last ? $last->id : null);
        });
    }

    /** Current policy precedes title hydration; one batch, never UI per-credential reads.
     * @param list<array<string,mixed>> $rows
     * @param array<string,mixed> $current
     *
     * @return array<string,PublicationLink>
     */
    private function captions(array $rows, array $current, string $locale): array
    {
        $uuids = [];
        foreach ($rows as $row) {
            if (null !== ($row['source_uuid'] ?? null)) {
                $uuids[bin2hex((string) $row['source_uuid'])] = (string) $row['source_uuid'];
            }
        }
        if ([] === $uuids) {
            return [];
        }
        $metadata = $this->publicationQueries->readMetadata(array_values($uuids), false, true);
        $admitted = $this->publicationAccess->readableBatch($metadata, $current['authority']);
        $captions = [];
        foreach (
            PublicationContextReader::links(
                rows: $admitted,
                locale: $locale,
                publicationQueries: $this->publicationQueries,
            ) as $link
        ) {
            $captions[bin2hex($link->id->bytes())] = $link;
        }

        return $captions;
    }
}
