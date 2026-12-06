<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Publishing\Dto\AuthoredItem as PublicationView;
use Calendify\Core\Api\Publishing\Dto\Collection;
use Calendify\Core\Api\Publishing\Dto\CollectionPeriod;
use Calendify\Core\Api\Publishing\Dto\Entry as Content;
use Calendify\Core\Api\Publishing\Dto\PublicationLink;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\RecurrenceRuleProvider;
use Calendify\Core\Extension\Builtin\Time\RelativeRuleProvider;
use Calendify\Core\Extension\Contract\Time\RuleInput;
use Calendify\Core\Shared\Json\PayloadValidator;
use Calendify\Core\Shared\Text\PublicationTexts;
use DomainException;
use InvalidArgumentException;
use JsonException;

/** Hydrate an already authorized publication or its title from scalar rows. @internal
 * The read mapper uses explicit authorization, type, title and rule collaborators to build typed public views.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class PublicationViewMapper
{
    public function __construct(
        private Persistence\PublicationQueries $publicationQueries,
        private Persistence\LocationQueries $locationQueries,
        private Persistence\ContentPersonQueries $contentPersonQueries,
        private Persistence\PublicationCategoryQueries $publicationCategoryQueries,
        private Persistence\ScheduleRoomQueries $scheduleRoomQueries,
        private Time\CollectionPeriods $collectionPeriods,
    ) {}

    /** @param array<string, mixed> $row
     * @param array<string,list<PublicationLink>> $relations
     *
     * Optional typed projections reject revoked protected payloads before hydration
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     */
    public function view(
        array $row,
        string $locale,
        bool $typeAvailable,
        bool $personallyStartable = false,
        ?string $liveStreamUrl = null,
        array $relations = [],
    ): PublicationView {
        $chain = (new PublicationTexts())->chain($locale, (string) $row['default_locale']);
        $texts = [];
        foreach ($this->publicationQueries->detailTexts($row, $chain) as $text) {
            $texts[strtolower((string) $text['locale'])] = $text;
        }
        [$selected, $locales] = (new PublicationTexts())->select($texts, $locale, (string) $row['default_locale']);
        $payload = $this->publicationQueries->typedPayload($row);
        if (false === $payload) {
            throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        }
        $entity = 'content' === $row['kind'] ? Content::class : Collection::class;
        $identity = Identity::fromBytes((string) $row['public_uuid']);

        return new $entity(
            $identity,
            PublicationKind::from((string) $row['kind']),
            (string) $row['type_key'],
            (string) $row['version'],
            $selected['title'] ?? '',
            $selected['summary'],
            $selected['body'],
            (string) $payload,
            $typeAvailable,
            'content' === $row['kind'] ? $this->rules((string) $row['id'], $identity, (string) $row['access_version'])
                : [],
            ...
            $this->details($row),
            textLocales: $locales,
            website: 'content' === $row['kind'] ? $row['website'] : null,
            location: 'content' === $row['kind'] ? $this->locationQueries->forContent(
                (string) $row['id'],
                (string) $row['access_version'],
            ) : null,
            people: 'content' === $row['kind'] ? $this->contentPersonQueries->forContent(
                (string) $row['id'],
                (string) $row['access_version'],
            ) : [],
            categories: $this->publicationCategoryQueries->forPublication(
                (string) $row['id'],
                (string) $row['access_version'],
            ),
            rooms: 'collection' === $row['kind'] ? $this->scheduleRoomQueries->forCollection(
                (string) $row['id'],
                (string) $row['access_version'],
            ) : [],
            personallyStartable: $personallyStartable,
            period: 'collection' === $row['kind'] ? $this->period((string) $row['id'], (string) $row['access_version'])
            : null,
            liveStreamUrl: $liveStreamUrl,
            relations: $relations,
            slug: (string) $row['slug'],
        );
    }

    /** @return list<array<string, string|null>> */
    private function rules(string $content, Identity $identity, string $accessVersion): array
    {
        $rows = $this->publicationQueries->detailRules($content, $accessVersion);
        if (\count($rows) > 1000) {
            throw new OperationFailed('publication.definition_too_large');
        }
        $result = [];
        foreach ($rows as $rule) {
            $value = [
                'id' => (string) Identity::fromBytes((string) $rule['public_uuid']),
                'provider' => (string) $rule['provider_key'],
                'version' => (string) $rule['version'],
                'shape' => (string) $rule['shape'],
            ];
            foreach (
                [
                    'startDate' => 'start_date',
                    'endDate' => 'end_date',
                    'localStart' => 'local_start',
                    'localEnd' => 'local_end',
                    'timezone' => 'timezone',
                    'startUtc' => 'start_utc',
                    'endUtc' => 'end_utc',
                    'durationMode' => 'duration_mode',
                    'startFold' => 'fold_policy',
                    'endFold' => 'end_fold_policy',
                ] as $public => $column
            ) {
                $value[$public] = null === $rule[$column] ? null : (string) $rule[$column];
            }
            if (RecurrenceRuleProvider::KEY === $rule['provider_key']) {
                $value += ['rrule' => $rule['rrule'], 'gapPolicy' => $rule['gap_policy']];
            }
            $result[] = $value + $this->relativeFields($rule, $identity);
        }

        return $result;
    }

    /** @param array<string,mixed> $row
     * @return array<string,string|null> only supported public relative fields, never opaque parameters
     */
    private function relativeFields(array $row, Identity $content): array
    {
        if (RelativeRuleProvider::KEY !== $row['provider_key']) {
            return [];
        }
        try {
            $provider = new RelativeRuleProvider();
            (new PayloadValidator($provider->schemas()))->validate(
                (string) $row['parameters'],
                'urn:calendify:payload:time-relative:1',
            );
            $columns = array_map(static fn(mixed $value): ?string => null === $value ? null : (string) $value,
                array_diff_key($row, array_flip(['public_uuid', 'provider_key', 'parameters'])));
            $definition = $provider->definition(
                new RuleInput(
                    $content,
                    Identity::fromBytes((string) $row['public_uuid']),
                    RelativeRuleProvider::KEY,
                    $columns,
                    (string) $row['parameters'],
                ),
            );
            $data = json_decode($definition->parameters(), true, flags: \JSON_THROW_ON_ERROR)['data'];

            return [
                'offsetDays' => (string) $row['offset_days'],
                'relativeShape' => $data['shape'],
                'clock' => $data['clock'] ?? null,
                'durationDays' => isset($data['durationDays']) ? (string) $data['durationDays'] : null,
                'durationSeconds' => null === $row['duration_seconds'] ? null : (string) $row['duration_seconds'],
                'gapPolicy' => (string) $row['gap_policy'],
            ];
        } catch (InvalidArgumentException|DomainException|JsonException) {
            return [];
        }
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{?string, ?string}
     */
    private function details(array $row): array
    {
        return [
            null === $row['event_status'] ? null : (string) $row['event_status'],
            null === $row['spoken_locale'] ? null : (string) $row['spoken_locale'],
        ];
    }

    private function period(string $collection, string $accessVersion): ?CollectionPeriod
    {
        return $this->collectionPeriods->view($collection, $accessVersion);
    }

    /** @param array<string, mixed> $row
     * @return array{?string, ?string} Authorized title only, without bodies, payloads or rule hydration
     */
    public function title(array $row, string $locale): array
    {
        $chain = (new PublicationTexts())->chain($locale, (string) $row['default_locale']);
        $texts = $this->publicationQueries->titleTexts($row, $chain);
        foreach ($chain as $language) {
            if (isset($texts[$language])) {
                return [(string) $texts[$language], $language];
            }
        }

        return [null, null];
    }
}
