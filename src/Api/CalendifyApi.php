<?php

declare(strict_types=1);

namespace Calendify\Core\Api;

use Calendify\Core\Api\IdentityAccess\AccountApiInterface;
use Calendify\Core\Api\PersonalUse\PersonalStreamReaderInterface;
use Calendify\Core\Api\Publishing\CollectionApiInterface;
use Calendify\Core\Api\Publishing\EditorialWorkspaceInterface;
use Calendify\Core\Api\Publishing\PublicationStateApiInterface;
use Calendify\Core\Api\Temporal\CollectionOccurrencesInterface;
use Calendify\Core\Api\Temporal\SeriesOccurrencesInterface;

/** Typed application capabilities with separate authentication and operator audiences. Host adapters inject Api/Host lifecycle operations separately and implement Integration ports. Optional facets are nullable. @SuppressWarnings("PHPMD.CouplingBetweenObjects") */
final readonly class CalendifyApi
{
    public function __construct(
        public PublicationStateApiInterface $publications,
        public CollectionApiInterface $collections,
        public Publishing\EntryApiInterface $entries,
        public Publishing\DeletionApiInterface $deletions,
        public AccountApiInterface $accounts,
        public EditorialWorkspaceInterface $editorial,
        public SeriesOccurrencesInterface $series,
        public ?CollectionOccurrencesInterface $occurrences = null,
        public ?PersonalStreamReaderInterface $personalStream = null,
        public ?Media\MediaApiInterface $media = null,
        public ?IdentityAccess\OwnershipInterface $ownership = null,
        public ?Publishing\CatalogueReaderInterface $catalogue = null,
        public ?Publishing\DiscoveryReaderInterface $discovery = null,
        public ?Publishing\ProgrammeReaderInterface $programmes = null,
        public ?Publishing\CrawlerReaderInterface $crawler = null,
        public ?Publishing\CategoryApiInterface $categories = null,
        public ?Publishing\PeopleApiInterface $people = null,
        public ?Publishing\LocationApiInterface $locations = null,
        public ?IdentityAccess\ProfileAddressesInterface $profileAddresses = null,
        public ?PersonalUse\PersonalMarksInterface $personalMarks = null,
        public ?PersonalUse\ProgrammeRunsInterface $programmeRuns = null,
        public ?PersonalUse\ForegroundNotificationsInterface $foregroundNotifications = null,
        public ?PersonalUse\PrivateFeedsInterface $privateFeeds = null,
        public ?Temporal\RunOccurrencesInterface $runOccurrences = null,
        public ?Temporal\PublicationExportsInterface $exports = null,
        public Authentication $authentication = new Authentication(),
        public Operations $operations = new Operations(),
    ) {}

    /** Read an authored UUID whose family is not yet known. Both probes use ordinary current admission.
     * @phpstan-impure
     */
    public function find(
        ?IdentityAccess\Value\Authority\AuthenticatedAccount $actor,
        Value\Identity $id,
        string $locale = 'en',
    ): ?Publishing\Dto\AuthoredItem {
        return $this->entries->get($actor, $id, $locale) ?? $this->collections->get($actor, $id, $locale);
    }

    /** Resolve one publisher-local authored address without exposing an unreadable resource.
     * @phpstan-impure
     */
    public function resolve(
        ?IdentityAccess\Value\Authority\AuthenticatedAccount $actor,
        Value\Identity $publisher,
        string $slug,
    ): ?Publishing\Dto\PublicationReference {
        return $this->collections->resolve($actor, $publisher, $slug) ?? $this->entries->resolve(
            $actor,
            $publisher,
            $slug,
        );
    }

    /** Select a known type-definition family without looking up data or conferring authority. */
    public function forKind(Publishing\Value\Publication\PublicationKind $kind): Publishing\EntryApiInterface
    |CollectionApiInterface
    {
        return match ($kind) {
            Publishing\Value\Publication\PublicationKind::Entry => $this->entries,
            Publishing\Value\Publication\PublicationKind::Collection => $this->collections,
        };
    }
}
