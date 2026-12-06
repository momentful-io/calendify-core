<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Publishing\Dto\ContentDetails;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Value\Civil\FoldPolicy;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Persistence\Identity\IdentityTable;
use Calendify\Core\Shared\Persistence\Identity\StorageKeys;
use Calendify\Core\Shared\Text\PublicationTexts;

/** Effective persisted post-edit state, not a patch-only validation or a private-read capability.
 * Current row/text/payload/time values form one provider input under the caller's authority locks.
 * The explicit domain DTO, locale/time and SQL types keep that reconstruction inspectable.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class PublicationValidation
{
    public function __construct(
        private TypeRegistry $types,
        private PublicationQueries $publicationQueries,
        private StorageKeys $storageKeys,
        private Persistence\LocationQueries $locationQueries,
        private PublicationPeople $publicationPeople,
        private PublicationCategories $publicationCategories,
    ) {}

    public function current(Identity $id, string $actorInternal, ?string $locale = null): void
    {
        $queries = $this->publicationQueries;
        $row = $queries->metadata($id)
            ?: throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        $locale ??= (string) $row['default_locale'];
        $texts = [];
        $selection = new PublicationTexts();
        foreach ($queries->detailTexts($row, $selection->chain($locale, (string) $row['default_locale'])) as $text) {
            $texts[strtolower((string) $text['locale'])] = $text;
        }
        [$text] = $selection->select($texts, $locale, (string) $row['default_locale']);
        $keys = $this->storageKeys;
        $publisher = $keys->uuid(IdentityTable::Account, (string) $row['publisher_id']) ?? throw new OperationFailed(
            'resource.not_found', failureKind: FailureKind::NotFound, failureCode: 'resource.not_found',
        );
        $actor = $keys->uuid(IdentityTable::Account, $actorInternal) ?? throw new OperationFailed(
            'authentication.no_longer_valid',
            failureKind: FailureKind::Authentication,
            failureCode: 'authentication.invalid',
        );
        $time = 'content' === $row['kind'] ? $queries->validationTime((string) $row['id']) : false;
        $draft = new PublicationDraft(
            $publisher,
            (string) $row['type_key'],
            $locale,
            (string) $text['title'],
            (string) $row['slug'],
            (string) $queries->typedPayload($row),
            (string) $row['visibility'],
            (string) $row['state'],
            $this->fixed($time),
            $text['summary'],
            $text['body'],
            'content' === $row['kind'] ? new ContentDetails((string) $row['event_status'], $row['spoken_locale'])
                : null,
            'content' === $row['kind'] ? $row['website'] : null,
            location: 'content' === $row['kind'] ? ($this->locationQueries)->forContent(
                (string) $row['id'],
                (string) $row['access_version'],
            )?->details : null,
            people: 'content' === $row['kind'] ? ($this->publicationPeople)->selection((string) $row['id']) : null,
            categories: ($this->publicationCategories)->selection((string) $row['id']),
        );
        // Schema admission belongs to writers that replace payloads. Other edits preserve opaque
        // envelopes byte-for-byte; every writer still validates the effective combined type state.
        $this->types->validate($draft, $actor, false !== $time);
    }

    /** @param array<string,mixed>|false $row */
    private function fixed(array|false $row): ?FixedTimeDefinition
    {
        if (false === $row || FixedRuleProvider::KEY !== $row['provider_key']) {
            return null;
        }

        return 'zoned' === $row['shape']
            ? FixedTimeDefinition::zoned(
                str_replace(' ', 'T', (string) $row['local_start']),
                null === $row['local_end'] ? null : str_replace(' ', 'T', (string) $row['local_end']),
                (string) $row['timezone'],
                FoldPolicy::from((string) $row['fold_policy']),
                FoldPolicy::from((string) $row['end_fold_policy']),
                (string) $row['duration_mode'],
            )
            : FixedTimeDefinition::date(
                (string) $row['start_date'],
                null === $row['end_date'] ? null : (string) $row['end_date'],
                'unknown' === $row['shape'],
            );
    }
}
