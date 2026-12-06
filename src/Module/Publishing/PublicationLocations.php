<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Publishing\Value\Text\PublicationWebsite;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Publishing\Persistence\LocationQueries;
use LogicException;

/** Read, use and write policy for assigned locations and canonical rooms within the caller's publication transaction.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal resolves only under the caller's current publication/create transaction
 */
final readonly class PublicationLocations
{
    public function __construct(
        private Persistence\ScheduleRoomQueries $scheduleRoomQueries,
        private Persistence\PublicationQueries $publicationQueries,
        private PublicationAccess $publicationAccess,
        private ActionAccess $actionAccess,
        private LocationQueries $locationQueries,
    ) {}

    /** Current canonical streams only; child access never implies parent access.
     * @param list<array<string,mixed>> $contents Already admitted content rows, at most one page
     *
     * @return array<string,string>
     */
    public function liveStreams(array $contents, ?AccountAuthority $account): array
    {
        if (\count($contents) > 100) {
            throw new LogicException('reader.invalid_location_scope');
        }
        $queries = $this->scheduleRoomQueries;
        $parents = $queries->parentsForContents(
            array_map(static fn(array $row): string => (string) $row['id'], $contents),
        );
        if ([] === $parents) {
            return [];
        }
        $metadata = $this->publicationQueries->readMetadata($parents, false, null !== $account);
        $readable = $this->publicationAccess->readableBatch($metadata, $account);
        $streams = $queries->streamsForContents($contents, $readable);
        foreach ($streams as $url) {
            new PublicationWebsite($url);
        }

        return $streams;
    }

    public function resolve(
        AccountAuthority $account,
        string $publisher,
        TypeDefinition $type,
        ?LocationDetails $details,
        ?Identity $reference,
        ?string $publication = null,
    ): ?string {
        $this->requireField($account, $publisher, $type, $publication);
        $actions = $this->actionAccess;
        if (null !== $details && null !== $reference) {
            throw new InvalidInput('location.ambiguous_input');
        }
        $queries = $this->locationQueries;
        if (null !== $reference) {
            $actions->require($account, CoreAction::LocationUse->value, $publisher);
            $row = $queries->metadata($reference)
                ?: throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            if ((string) $row['publisher_id'] !== $publisher) {
                throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            }
            // Validate persisted data before admitting this reference, after current use authority.
            $queries->inserted((string) $row['id']);

            return (string) $row['id'];
        }

        return null === $details ? null : $queries->insert($publisher, $details);
    }

    public function requireField(
        AccountAuthority $account,
        string $publisher,
        TypeDefinition $type,
        ?string $publication = null,
    ): void {
        if (PublicationKind::Entry !== $type->kind || null === $type->locationAction) {
            throw new OperationFailed('publication.location_not_supported');
        }
        $this->actionAccess->require($account, $type->locationAction, $publisher, $publication);
    }
}
