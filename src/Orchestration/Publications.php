<?php

declare(strict_types=1);

namespace Calendify\Core\Orchestration;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Configuration\InheritanceScope;
use Calendify\Core\Api\Publishing\Dto\AuthoredItem as PublicationView;
use Calendify\Core\Api\Publishing\Dto\ContextCollectionPage;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationContext;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationReference;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Publishing\Dto\PublicationState;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Access\PublisherAccess;
use Calendify\Core\Module\Accounts\Persistence\PublisherQueries;
use Calendify\Core\Module\Calendar\Read\CollectionDiscovery;
use Calendify\Core\Module\Publishing\EventRelationWorkflow;
use Calendify\Core\Module\Publishing\Membership\MembershipWorkflow;
use Calendify\Core\Module\Publishing\Persistence\CollectionTimeQueries;
use Calendify\Core\Module\Publishing\Persistence\MainCollectionQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Module\Publishing\Persistence\TopologyLock;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationContextReader;
use Calendify\Core\Module\Publishing\PublicationLocations;
use Calendify\Core\Module\Publishing\PublicationViewMapper;
use Calendify\Core\Module\Publishing\Time\CollectionPeriods;
use Calendify\Core\Module\Publishing\Time\CollectionTimeContext;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/** Apply checked publication writes and inheritance maintenance atomically.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class Publications
{
    public function __construct(
        private CreatePublication $createPublication,
        private Connection $connection,
        private ClockInterface $clock,
        private TypeRegistry $types,
        private Transactions $transactionManager,
        private PublicationAccess $publicationAccess,
        private ActionAccess $actionAccess,
        private PublicationQueries $publicationQueries,
        private PublicationViewMapper $publicationWorkflow,
        private PublicationLocations $publicationLocations,
        private MembershipWorkflow $membershipWorkflow,
        private CollectionTimeQueries $collectionTimeQueries,
        private CollectionDiscovery $collectionDiscoveryForAnchored,
        private MainCollectionQueries $mainCollectionQueries,
        private PublisherQueries $publisherQueries,
        private PublisherAccess $publisherAccess,
        private RoleGrants $roleGrants,
        private CollectionPeriods $collectionPeriods,
        private CollectionTimeContext $collectionTimeContext,
        private EventRelationWorkflow $eventRelationWorkflow,
        private int $maxCollectionsPerPublisher = 1000,
        private InheritanceScope $inheritanceScope = InheritanceScope::SamePublisher,
        private int $maxMembers = 100000,
        private int $topologyTimeoutSeconds = 1,
        private ?PublicationKind $expectedKind = null,
    ) {
        if ($maxCollectionsPerPublisher < 1 || $maxMembers < 1 || $topologyTimeoutSeconds < 0
            || $topologyTimeoutSeconds > 5) {
            throw new OperationFailed(
                'limits.invalid',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'request.invalid',
            );
        }
    }

    public function create(
        AuthenticatedAccount $actor,
        PublicationDraft $draft,
        ?Identity $id = null,
    ): PublicationRevision {
        $type = $this->types->definition($draft->type);
        if (null !== $this->expectedKind && $type->kind !== $this->expectedKind) {
            throw new InvalidInput('resource.kind_mismatch');
        }
        $this->types->validatePayload($draft->type, $draft->payload);
        $operation = fn(): PublicationRevision => $this->transactionManager->run(
            fn(): PublicationRevision => $this->createLocked($actor, $draft, $type, $id),
        );
        if (null === $type->contextType && null === $draft->context) {
            return $operation();
        }
        // Reject unauthorized actors before waiting for the installation topology lock.
        // Repeat current authority, parent version and quota checks inside that lock.
        $this->transactionManager->run(function () use ($actor, $draft, $type): void {
            $context = $this->publicationAccess->creationContext($actor, $draft, $type, $this->types);
            $this->publicationAccess->createScope($actor, $draft, $type, $context);
        });

        return (new TopologyLock($this->connection, $this->topologyTimeoutSeconds))->run($operation);
    }

    private function createLocked(
        AuthenticatedAccount $actor,
        PublicationDraft $draft,
        TypeDefinition $type,
        ?Identity $id,
    ): PublicationRevision {
        $context = $this->publicationAccess->creationContext($actor, $draft, $type, $this->types);
        [$account, $publisher] = $this->publicationAccess->createScope($actor, $draft, $type, $context);
        $draft = $this->collectionTimeContext->resolve($draft, $context, $account);
        if (null !== $draft->website) {
            if (PublicationKind::Entry !== $type->kind || null === $type->linkAction) {
                throw new OperationFailed('publication.website_not_supported');
            }
            $this->actionAccess->require($account, $type->linkAction, $publisher);
        }
        $this->types->validate($draft, $actor->id);
        if (PublicationKind::Collection === $type->kind
            && $this->publicationQueries->collectionCount($publisher) >= $this->maxCollectionsPerPublisher) {
            throw new OperationFailed('limits.collections_exhausted');
        }
        $id ??= Identity::create();
        $this->createPublication->create(
            $id,
            $publisher,
            $draft,
            $type,
            $this->clock->now(),
            $account,
            context: null === $context ? null : (string) $context['id'],
        );
        if (null !== $context) {
            if ('collection' === $context['kind']) {
                $this->membershipWorkflow->attach(
                    $actor,
                    Identity::create(),
                    new MembershipDraft(Identity::fromBytes((string) $context['public_uuid']), $id),
                    (string) $context['version'],
                    $this->maxMembers,
                );
            } else {
                $this->publicationQueries->advance((string) $context['id'], $this->clock->now());
            }
        }

        return new PublicationRevision($id, '1');
    }

    public function resolve(?AuthenticatedAccount $actor, Identity $publisher, string $slug): ?PublicationReference
    {
        if (!preg_match('/\A[a-z0-9][a-z0-9-]{0,159}\z/', $slug)) {
            throw new InvalidInput('publication.invalid_slug');
        }

        return $this->transactionManager->read(function () use ($actor, $publisher, $slug): ?PublicationReference {
            $access = $this->publicationAccess;
            $account = $access->actor($actor);
            $id = $this->publicationQueries->bySlug($publisher, $slug);
            if (null === $id) {
                return null;
            }
            $row = $access->visibleTarget(
                $access->metadata(
                    $id,
                    mainConsistency: InheritanceScope::SamePublisher === $this->inheritanceScope,
                    registered: null !== $account,
                ),
                $account,
                $id,
            );
            if (false === $row || null !== $this->expectedKind && $row['kind'] !== $this->expectedKind->value) {
                return null;
            }
            $type = $this->types->find((string) $row['type_key']);

            return new PublicationReference(
                $id,
                PublicationKind::from((string) $row['kind']),
                (string) $row['type_key'],
                null !== $type,
                $type?->describe()->personallyStartable ?? false,
            );
        });
    }

    public function get(?AuthenticatedAccount $actor, Identity $id, string $locale = 'en'): ?PublicationView
    {
        return $this->transactionManager->read(function () use ($actor, $id, $locale): ?PublicationView {
            $access = $this->publicationAccess;
            $account = $access->actor($actor);
            $row = $access->visibleTarget(
                $access->metadata(
                    $id,
                    mainConsistency: InheritanceScope::SamePublisher === $this->inheritanceScope,
                    registered: null !== $account,
                ),
                $account,
                $id,
            );
            if (false === $row || null !== $this->expectedKind && $row['kind'] !== $this->expectedKind->value) {
                return null;
            }
            $type = $this->types->find((string) $row['type_key']);
            $streams = 'content' === $row['kind'] && null !== $row['canonical_schedule_id']
            && null !== $row['location_id'] ? $this->publicationLocations->liveStreams([$row], $account) : [];
            $relations = EventType::KEY === $row['type_key'] ? $this->eventRelationWorkflow->view(
                $row,
                $account,
                $locale,
            )[0] : [];

            return $this->publicationWorkflow->view(
                $row,
                $locale,
                null !== $type,
                $type?->describe()->personallyStartable ?? false,
                $streams[(string) $row['id']] ?? null,
                $relations,
            );
        });
    }

    public function publicationState(?AuthenticatedAccount $actor, Identity $id): ?PublicationState
    {
        return $this->transactionManager->read(function () use ($actor, $id): ?PublicationState {
            $access = $this->publicationAccess;
            $account = $access->actor($actor);
            $row = $access->visibleTarget(
                $access->metadata(
                    $id,
                    mainConsistency: InheritanceScope::SamePublisher === $this->inheritanceScope,
                    registered: null !== $account,
                ),
                $account,
                $id,
            );
            if (false === $row) {
                return null;
            }

            return new PublicationState(
                $id,
                (string) $row['version'],
                (string) $row['visibility'],
                (string) $row['state'],
            );
        });
    }

    public function context(
        ?AuthenticatedAccount $actor,
        Identity $id,
        string $locale = 'en',
        ?Identity $after = null,
        int $limit = 20,
    ): PublicationContext {
        return (new PublicationContextReader(
            inheritanceScope: $this->inheritanceScope,
            transactionManager: $this->transactionManager,
            publicationAccess: $this->publicationAccess,
            collectionDiscoveryForAnchored: $this->collectionDiscoveryForAnchored,
            publicationQueries: $this->publicationQueries,
            collectionTimeQueries: $this->collectionTimeQueries,
            mainCollectionQueries: $this->mainCollectionQueries,
            publisherQueries: $this->publisherQueries,
            publisherAccess: $this->publisherAccess,
            roleGrants: $this->roleGrants,
            collectionPeriods: $this->collectionPeriods,
            expectedKind: $this->expectedKind,
        ))->read($actor, $id, $locale, $after, $limit);
    }

    public function contextCollections(
        ?AuthenticatedAccount $actor,
        Identity $id,
        string $locale = 'en',
        ?Identity $after = null,
        int $limit = 20,
    ): ContextCollectionPage {
        return (new PublicationContextReader(
            inheritanceScope: $this->inheritanceScope,
            transactionManager: $this->transactionManager,
            publicationAccess: $this->publicationAccess,
            collectionDiscoveryForAnchored: $this->collectionDiscoveryForAnchored,
            publicationQueries: $this->publicationQueries,
            collectionTimeQueries: $this->collectionTimeQueries,
            mainCollectionQueries: $this->mainCollectionQueries,
            publisherQueries: $this->publisherQueries,
            publisherAccess: $this->publisherAccess,
            roleGrants: $this->roleGrants,
            collectionPeriods: $this->collectionPeriods,
            expectedKind: $this->expectedKind,
        ))->contextCollections($actor, $id, $locale, $after, $limit);
    }
}
