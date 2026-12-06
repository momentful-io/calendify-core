<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Publishing\Value\Text\PublicationText;
use Calendify\Core\Api\Publishing\Value\Text\PublicationWebsite;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Json\StrictJson;
use Calendify\Core\Shared\Security\AuthorizationDenied;

/** Authored text, type data, links and assignments within the caller's locked publication. @internal
 * These related scalar and assignment edits share one locked publication and preserve field authorization order.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class PublicationFields
{
    public function __construct(
        private TypeRegistry $types,
        private PublicationCategories $publicationCategories,
        private PublicationPeople $publicationPeople,
        private ActionAccess $actionAccess,
        private Persistence\PublicationQueries $publicationQueries,
        private PublicationChangeMaintenance $classificationMaintenance,
        private Persistence\SearchDocumentQueries $searchDocumentQueries,
        private PublicationLocations $publicationLocations,
        private Persistence\LocationQueries $locationQueries,
    ) {}

    /** @param array<string,mixed> $row Current write-locked publication
     * @param array<string,mixed> $changes
     */
    public function apply(array $row, AccountAuthority $account, array $changes, string $locale): bool
    {
        $text = array_intersect_key($changes, array_flip(['title', 'summary', 'body']));

        return in_array(
            true,
            [
                $this->patchText($row, $text, $locale),
                $this->patchSlug($row, $changes),
                $this->patchTypeData($row, $changes),
                $this->fieldChange(
                    $changes,
                    ['website', 'location', 'locationId'],
                    fn() => $this->patchLinks($row, $account, $changes),
                ),
                $this->patchAssignments($row, $account, $changes),
            ],
            true,
        );
    }

    /** @param array<string,mixed> $row
     * @param array<string,?string> $changes
     */
    private function patchText(array $row, array $changes, string $locale): bool
    {
        if ([] === $changes) {
            return false;
        }
        $queries = $this->publicationQueries;
        // Merge the stored translation, never text rendered through a fallback locale.
        $stored = $queries->defaultText((string) $row['id'], $locale);
        $merged = $changes + (false === $stored ? ['title' => '', 'summary' => null, 'body' => null] : $stored);
        $text = new PublicationText($locale, (string) $merged['title'], $merged['summary'], $merged['body']);
        if (false !== $stored && $text->title === $stored['title'] && $text->summary === $stored['summary']
            && $text->body === $stored['body']) {
            return false;
        }
        $queries->text((string) $row['id'], $text);
        $this->searchDocumentQueries->refresh((string) $row['id']);

        return true;
    }

    /** @param array<string,mixed> $row Current managed and write-locked publication
     * @param array<string,mixed> $changes
     */
    private function patchSlug(array $row, array $changes): bool
    {
        if (!isset($changes['slug'])) {
            return false;
        }
        if ('collection' !== $row['kind']) {
            throw new InvalidInput('publication.collection_required');
        }
        if ($changes['slug'] === $row['slug']) {
            return false;
        }
        $this->publicationQueries->slug((string) $row['id'], $changes['slug']);

        return true;
    }

    /** @param array<string,mixed> $row
     * @param array<string,mixed> $changes
     */
    private function patchTypeData(array $row, array $changes): bool
    {
        $queries = $this->publicationQueries;
        $changed = false;
        if (array_key_exists('payload', $changes)) {
            $stored = (string) $queries->typedPayload($row);
            $this->types->validatePayload((string) $row['type_key'], $stored);
            $this->types->validatePayload((string) $row['type_key'], $changes['payload']);
            if (!(new StrictJson())->equivalent($stored, $changes['payload'])) {
                $queries->typeData($row, $changes['payload']);
                $changed = true;
            }
        }
        if (isset($changes['details'])) {
            if ('content' !== $row['kind']) {
                throw new InvalidInput('publication.content_required');
            }
            if ($changes['details']->columns() !== [
                'event_status' => $row['event_status'],
                'spoken_locale' => $row['spoken_locale'],
            ]) {
                $queries->contentDetails((string) $row['id'], $changes['details']);
                $changed = true;
            }
        }
        if ($changed) {
            $this->classificationMaintenance->invalidate([(string) $row['id']]);
        }

        return $changed;
    }

    /** @template T
     * @param array<string,mixed> $changes
     * @param list<string> $fields
     * @param callable():T $operation
     *
     * @return T
     */
    private function fieldChange(array $changes, array $fields, callable $operation): mixed
    {
        try {
            return $operation();
        } catch (AuthorizationDenied $failure) {
            throw $failure->forFields(array_values(array_intersect($fields, array_keys($changes))));
        }
    }

    /** @param array<string,mixed> $row
     * @param array<string,mixed> $changes
     */
    private function patchLinks(array $row, AccountAuthority $account, array $changes): bool
    {
        $changed = array_key_exists('website', $changes) && $this->website($row, $account, $changes['website']);
        if (array_key_exists('location', $changes) || array_key_exists('locationId', $changes)) {
            $changed = $this->patchLocation(
                $row,
                $account,
                $changes['location'] ?? null,
                $changes['locationId'] ?? null,
            )
                || $changed;
        }

        return $changed;
    }

    /** @param array<string,mixed> $row Current write-locked resource metadata. */
    private function website(array $row, AccountAuthority $account, ?string $website): bool
    {
        if (null !== $website) {
            new PublicationWebsite($website);
        }
        $type = $this->types->definition((string) $row['type_key']);
        if ('content' !== $row['kind'] || null === $type->linkAction) {
            throw new OperationFailed('publication.website_not_supported');
        }
        $this->actionAccess->require($account, $type->linkAction, (string) $row['publisher_id'], (string) $row['id']);
        if ($row['website'] === $website) {
            return false;
        }
        $this->publicationQueries->website((string) $row['id'], $website);

        return true;
    }

    /** @param array<string,mixed> $row */
    private function patchLocation(
        array $row,
        AccountAuthority $account,
        ?LocationDetails $details,
        ?Identity $reference,
    ): bool {
        $workflow = $this->publicationLocations;
        $type = $this->types->definition((string) $row['type_key']);
        $workflow->requireField($account, (string) $row['publisher_id'], $type, (string) $row['id']);
        $queries = $this->locationQueries;
        $stored = $queries->forContent((string) $row['id'], (string) $row['access_version']);
        if (null === $reference && $stored?->details == $details) {
            return false;
        }
        $resolved = $workflow->resolve(
            $account,
            (string) $row['publisher_id'],
            $type,
            $details,
            $reference,
            (string) $row['id'],
        );
        if (($row['location_id'] ?? null) === $resolved) {
            return false;
        }
        $queries->attach((string) $row['id'], $resolved);

        return true;
    }

    /** @param array<string,mixed> $row
     * @param array<string,mixed> $changes
     */
    private function patchAssignments(array $row, AccountAuthority $account, array $changes): bool
    {
        $changed = false;
        $type = $this->types->definition((string) $row['type_key']);
        foreach (
            [
                'categories' => $this->publicationCategories,
                'people' => $this->publicationPeople,
            ] as $field => $assignments
        ) {
            if (!array_key_exists($field, $changes)) {
                continue;
            }
            try {
                $assignments->requireField($account, (string) $row['publisher_id'], $type, (string) $row['id']);
                if ([] !== $changes[$field]->entries) {
                    $this->actionAccess->require(
                        $account,
                        'categories' === $field ? CoreAction::CategoryUse->value : CoreAction::PersonUse->value,
                        (string) $row['publisher_id'],
                    );
                }
                if ($assignments->selection((string) $row['id']) == $changes[$field]) {
                    continue;
                }
                $assignments->replace(
                    $account,
                    (string) $row['publisher_id'],
                    $type,
                    (string) $row['id'],
                    $changes[$field],
                );
                $changed = true;
            } catch (AuthorizationDenied $failure) {
                throw $failure->forFields([$field]);
            }
        }

        return $changed;
    }
}
