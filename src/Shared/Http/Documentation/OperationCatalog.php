<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Http\Documentation;

use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use ApiPlatform\OpenApi\Model\Response;
use ArrayObject;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Temporal\Dto\OccurrenceFilters;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Shared\Http\EntityTags;
use LogicException;

/**
 * Named OpenAPI building blocks that several Core operations share. A resource operation selects them through
 * extraProperties['openapi']; operation-specific text and parameters stay on the resource itself.
 *
 * @internal
 */
final readonly class OperationCatalog
{
    private const array PROBLEM_STATUSES = [400, 401, 403, 404, 405, 406, 409, 412, 413, 415, 422, 428, 429, 431, 500, 503];

    public function __construct(private OpenApiText $text) {}

    /** @return list<mixed> */
    public function security(string $profile): array
    {
        return match ($profile) {
            'bearer' => [['coreBearer' => []]],
            'optional' => [new ArrayObject(), ['coreBearer' => []]],
            'public' => [],
            'feed' => [['coreFeed' => []]],
            default => throw new LogicException('openapi.unknown_security_profile'),
        };
    }

    public function problems(Operation $operation): Operation
    {
        foreach (self::PROBLEM_STATUSES as $status) {
            $operation = $operation->withResponse(
                $status,
                new Response($this->text->get('transport.problem.response'), new ArrayObject([
                    'application/problem+json' => [
                        'schema' => [
                            'type' => 'object',
                            'required' => ['type', 'title', 'status', 'code', 'correlationId'],
                            'properties' => [
                                'type' => ['type' => 'string'],
                                'title' => ['type' => 'string'],
                                'status' => ['type' => 'integer'],
                                'code' => ['type' => 'string'],
                                'correlationId' => ['type' => 'string'],
                            ],
                        ],
                    ],
                ])),
            );
        }

        return $operation;
    }

    public function text(string $key): string
    {
        return $this->text->get($key);
    }

    /** @return list<Parameter> */
    public function parameters(string $set): array
    {
        return match ($set) {
            'calendar' => $this->calendar(),
            'calendar_history' => $this->history(),
            'export_publication' => $this->export(false),
            'export_programme_run' => $this->export(true),
            'catalogue' => $this->catalogue(),
            'catalogue_family' => $this->catalogue(['kind']),
            'catalogue_calendar' => $this->catalogueCalendar(),
            'event_relation_choices' => [
                ...$this->catalogue(['kind', 'type', 'context', 'schedules', 'similarTo']),
                new Parameter(
                    'type',
                    'query',
                    $this->text->get('publishing.eventRelations.parameters.type'),
                    schema: ['type' => 'string', 'enum' => [EventType::KEY]],
                ),
            ],
            'publication_context' => $this->publicationContext(),
            'publication_locale' => [
                new Parameter('locale', 'query', schema: [
                    'type' => 'string',
                    'maxLength' => OccurrenceQuery::MAX_LOCALE_LENGTH,
                    'default' => 'en',
                ]),
            ],
            'media_list' => $this->mediaList(),
            'editorial_paging' => [
                new Parameter('after', 'query', schema: ['type' => 'string', 'format' => 'uuid']),
                new Parameter('limit', 'query', schema: [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 100,
                    'default' => 30,
                ]),
            ],
            'editorial_locale' => [
                new Parameter('locale', 'query', schema: ['type' => 'string', 'maxLength' => 35, 'default' => 'en']),
            ],
            'editorial_type' => [
                new Parameter('type', 'query', 'Installed type key.', schema: ['type' => 'string', 'maxLength' => 96]),
            ],
            default => throw new LogicException('openapi.unknown_parameter_set'),
        };
    }

    public function response(string $name): Response
    {
        return match ($name) {
            'calendar_page' => $this->json('temporal.calendar.response', ['$ref' => '#/components/schemas/CalendifyCalendarPage']),
            'history_page' => $this->json(
                'temporal.history.response',
                ['$ref' => '#/components/schemas/CalendifyCalendarHistoryPage'],
            ),
            'personal_stream_page' => $this->json(
                'personal-use.personalStream.response',
                ['$ref' => '#/components/schemas/CalendifyPersonalStreamPage'],
            ),
            'catalogue_page' => $this->json('discovery.catalogue.response', ['$ref' => '#/components/schemas/CalendifyCataloguePage']),
            'catalogue_calendar_page' => $this->json(
                'discovery.catalogueCalendar.response',
                ['$ref' => '#/components/schemas/CalendifyCatalogueCalendarPage'],
            ),
            'export_ics' => $this->binaryText('export.publication.response', 'text/calendar'),
            'export_rss' => $this->binaryText('export.publication.response', 'application/rss+xml'),
            'export_atom' => $this->binaryText('export.publication.response', 'application/atom+xml'),
            'publication_context' => $this->json('publishing.publicationContext.response', $this->publicationContextSchema()),
            'context_collections' => $this->json('publishing.contextCollections.response', $this->contextCollectionsSchema()),
            'event_relation_choices' => $this->json('publishing.eventRelations.description', $this->eventRelationChoicesSchema()),
            'social_completion' => $this->json('identity-access.socialCompletion.response', $this->socialCompletionSchema()),
            'media_image' => new Response(
                $this->text->get('media.assetRead.response'),
                new ArrayObject(['image/png' => ['schema' => ['type' => 'string', 'format' => 'binary']]]),
            ),
            'media_original' => new Response(
                $this->text->get('media.assetRead.response'),
                new ArrayObject(['application/octet-stream' => ['schema' => ['type' => 'string', 'format' => 'binary']]]),
            ),
            default => throw new LogicException('openapi.unknown_response'),
        };
    }

    /** Required If-Match header for a conditional write of the given aggregate kind. */
    public function precondition(string $kind): Parameter
    {
        $catalogue = \in_array($kind, ['person', 'category', 'location'], true);
        if (!$catalogue && !\in_array($kind, ['publication', 'account', 'media'], true)) {
            throw new LogicException('openapi.unknown_precondition');
        }

        return new Parameter(
            'If-Match',
            'header',
            $this->text->get($catalogue ? 'transport.headers.IfMatch.catalogue' : 'transport.headers.IfMatch.aggregate'),
            true,
            schema: ['type' => 'string'],
            example: EntityTags::aggregateTag($kind, Identity::fromString('00000000-0000-4000-8000-000000000001'), '1'),
        );
    }

    /** Document the Location header of a 201 response. */
    public function location(Operation $operation, string $key): Operation
    {
        $created = $operation->getResponses()[201] ?? null;
        if (!$created instanceof Response) {
            throw new LogicException('openapi.location_without_created_response');
        }
        $headers = clone($created->getHeaders() ?? new ArrayObject());
        $headers['Location'] = [
            'description' => $this->text->get($key),
            'schema' => ['type' => 'string', 'format' => 'uri-reference'],
        ];

        return $operation->withResponse(201, $created->withHeaders($headers));
    }

    /** @return list<Parameter> */
    private function calendar(): array
    {
        $list = [];
        foreach (
            [
                ['dateFrom', ['type' => 'string', 'format' => 'date']],
                ['dateUntil', ['type' => 'string', 'format' => 'date']],
                ['timezone', ['type' => 'string', 'maxLength' => OccurrenceQuery::MAX_TIMEZONE_LENGTH, 'default' => 'UTC']],
                ['locale', ['type' => 'string', 'maxLength' => OccurrenceQuery::MAX_LOCALE_LENGTH, 'default' => 'en']],
                ['pageSize', ['type' => 'integer', 'minimum' => 1, 'maximum' => OccurrenceQuery::MAX_PAGE_SIZE, 'default' => 30]],
                ['after', ['type' => 'string', 'maxLength' => OccurrenceQuery::MAX_CURSOR_LENGTH]],
                ['q', ['type' => 'string', 'maxLength' => CatalogueQuery::MAX_TEXT_LENGTH]],
                ['sort', ['type' => 'string', 'enum' => ['date', 'relevance', 'popular'], 'default' => 'date']],
                ['track', $this->values(['type' => 'string', 'maxLength' => OccurrenceFilters::MAX_VALUE_LENGTH])],
                ['format', $this->values(['type' => 'string', 'maxLength' => OccurrenceFilters::MAX_VALUE_LENGTH])],
                ['room', $this->values(['type' => 'string', 'format' => 'uuid'])],
                ['category', $this->values(['type' => 'string', 'format' => 'uuid'])],
                ['location', $this->values(['type' => 'string', 'format' => 'uuid'])],
                ['language', $this->values(['type' => 'string', 'maxLength' => OccurrenceQuery::MAX_LOCALE_LENGTH])],
                ['favorites', ['type' => 'string', 'enum' => ['0', '1'], 'default' => '0']],
                ['filterOptions', ['type' => 'string', 'enum' => ['0', '1'], 'default' => '0']],
                ['representation', ['type' => 'string', 'enum' => ['full', 'summary', 'page'], 'default' => 'full']],
                ['dayCounts', ['type' => 'string', 'enum' => ['0', '1'], 'default' => '0']],
                ['temporal', ['type' => 'string', 'enum' => ['all', 'auto', 'not_past', 'past', 'live']]],
                ['dateMode', ['type' => 'string', 'enum' => ['overlap', 'starts'], 'default' => 'overlap']],
                ['collectionWindow', ['type' => 'string', 'enum' => ['0', '1'], 'default' => '0']],
            ] as [$name, $schema]
        ) {
            $array = 'array' === $schema['type'];
            $list[] = new Parameter(
                $array ? $name . '[]' : $name,
                'query',
                $this->text->get('temporal.calendar.parameters.' . $name),
                false,
                schema: $schema,
            );
        }

        return $list;
    }

    /** @param array<string,mixed> $items
     * @return array<string,mixed>
     */
    private function values(array $items): array
    {
        return ['type' => 'array', 'maxItems' => OccurrenceFilters::MAX_VALUES, 'items' => $items];
    }

    /** @return list<Parameter> */
    private function history(): array
    {
        $parameters = [];
        foreach ($this->calendar() as $parameter) {
            if (\in_array($parameter->getName(), ['dateFrom', 'dateUntil', 'q', 'sort', 'collectionWindow'], true)) {
                continue;
            }
            if ('temporal' === $parameter->getName()) {
                $parameter = $parameter
                    ->withSchema(['type' => 'string', 'enum' => ['all', 'past']])
                    ->withDescription($this->text->get('temporal.history.parameters.temporal'));
            }
            if ('filterOptions' === $parameter->getName()) {
                $parameter = $parameter->withDescription($this->text->get('temporal.history.parameters.filterOptions'));
            }
            $parameters[] = $parameter;
        }
        $parameters[] = new Parameter(
            'asOf',
            'query',
            $this->text->get('temporal.history.parameters.asOf'),
            false,
            schema: ['type' => 'string', 'format' => 'date-time'],
        );
        $parameters[] = new Parameter(
            'before',
            'query',
            $this->text->get('temporal.history.parameters.before'),
            false,
            schema: ['type' => 'string', 'maxLength' => OccurrenceQuery::MAX_CURSOR_LENGTH],
        );

        return $parameters;
    }

    /** @return list<Parameter> */
    private function export(bool $programmeRun): array
    {
        $allowed = [
            'dateFrom',
            'dateUntil',
            'dateMode',
            'timezone',
            'locale',
            'q',
            'sort',
            'track[]',
            'format[]',
            'room[]',
            'language[]',
            'category[]',
            'location[]',
            'favorites',
            'temporal',
        ];
        $parameters = [];
        foreach ($this->calendar() as $parameter) {
            if (!\in_array($parameter->getName(), $allowed, true)) {
                continue;
            }
            if (\in_array($parameter->getName(), ['dateFrom', 'dateUntil'], true)) {
                $parameter = $parameter->withDescription(
                    $this->text->get($programmeRun ? 'export.programmeRun.parameters.dates' : 'export.publication.parameters.dates'),
                );
            }
            if ('temporal' === $parameter->getName()) {
                $schema = (array) $parameter->getSchema();
                $schema['enum'] = ['all', 'not_past', 'past', 'live'];
                $parameter = $parameter->withSchema($schema);
            }
            $parameters[] = $parameter;
        }

        return $parameters;
    }

    /** @param list<string> $excluded
     * @return list<Parameter>
     */
    private function catalogue(array $excluded = []): array
    {
        $parameters = [];
        foreach (
            [
                'q' => ['type' => 'string', 'maxLength' => CatalogueQuery::MAX_TEXT_LENGTH],
                'kind' => ['type' => 'string', 'enum' => CatalogueQuery::KINDS, 'default' => 'all'],
                'seed' => [
                    'type' => 'string',
                    'minLength' => CatalogueQuery::SEED_MIN_LENGTH,
                    'maxLength' => CatalogueQuery::SEED_MAX_LENGTH,
                    'pattern' => '^' . CatalogueQuery::SEED_PATTERN . '$',
                ],
                'personal' => [
                    'type' => 'string',
                    'enum' => CatalogueQuery::PERSONAL_SCOPES,
                    'description' => $this->text->get('discovery.catalogue.parameters.personal'),
                ],
                'similarTo' => [
                    'type' => 'string',
                    'format' => 'uuid',
                    'description' => $this->text->get('discovery.catalogue.parameters.similarTo'),
                ],
                'sort' => ['type' => 'string', 'enum' => CatalogueQuery::SORTS, 'default' => 'relevance'],
                'locale' => ['type' => 'string', 'maxLength' => CatalogueQuery::MAX_LOCALE_LENGTH, 'default' => 'en'],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => CatalogueQuery::MAX_PAGE_SIZE,
                    'default' => 20,
                ],
                'page' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => CatalogueQuery::MAX_PAGE,
                    'description' => $this->text->get('discovery.catalogue.parameters.page'),
                ],
                'cursor' => ['type' => 'string', 'maxLength' => CatalogueQuery::MAX_CURSOR_LENGTH],
                'type' => ['type' => 'string', 'maxLength' => 128],
                'category' => ['type' => 'string', 'format' => 'uuid'],
                'location' => ['type' => 'string', 'format' => 'uuid'],
                'owner' => [
                    'type' => 'string',
                    'format' => 'uuid',
                    'description' => $this->text->get('discovery.catalogue.parameters.owner'),
                ],
                'context' => [
                    'type' => 'string',
                    'format' => 'uuid',
                    'description' => $this->text->get('discovery.catalogue.parameters.context'),
                ],
                'mainCollection' => [
                    'type' => 'string',
                    'format' => 'uuid',
                    'description' => $this->text->get('discovery.catalogue.parameters.mainCollection'),
                ],
                'publisher' => [
                    'type' => 'string',
                    'format' => 'uuid',
                    'description' => $this->text->get('discovery.catalogue.parameters.publisher'),
                ],
                'schedules' => [
                    'type' => 'string',
                    'maxLength' => 3699,
                    'description' => $this->text->get('discovery.catalogue.parameters.schedules'),
                ],
                'attributes' => [
                    'type' => 'string',
                    'maxLength' => CatalogueQuery::MAX_CURSOR_LENGTH,
                    'description' => $this->text->get('discovery.catalogue.parameters.attributes'),
                ],
                'country' => [
                    'type' => 'string',
                    'pattern' => '^[A-Za-z]{2}$',
                    'description' => $this->text->get('discovery.catalogue.parameters.country'),
                ],
                'postalCode' => [
                    'type' => 'string',
                    'minLength' => 1,
                    'maxLength' => 32,
                    'description' => $this->text->get('discovery.catalogue.parameters.postalCode'),
                ],
                'date' => ['type' => 'string', 'format' => 'date'],
                'dateFrom' => ['type' => 'string', 'format' => 'date'],
                'dateThrough' => ['type' => 'string', 'format' => 'date'],
                'dateBefore' => ['type' => 'string', 'format' => 'date'],
                'featured' => [
                    'type' => 'string',
                    'enum' => ['0', '1'],
                    'description' => $this->text->get('discovery.catalogue.parameters.featured'),
                ],
                'timeState' => [
                    'type' => 'string',
                    'enum' => CatalogueQuery::TIME_STATES,
                    'description' => $this->text->get('discovery.catalogue.parameters.timeState'),
                ],
                'dateMode' => ['type' => 'string', 'enum' => ['overlap', 'starts'], 'default' => 'overlap'],
                'timezone' => [
                    'type' => 'string',
                    'maxLength' => OccurrenceQuery::MAX_TIMEZONE_LENGTH,
                    'default' => 'UTC',
                ],
            ] as $name => $schema
        ) {
            if (!\in_array($name, $excluded, true)) {
                $parameters[] = new Parameter($name, 'query', required: false, schema: $schema);
            }
        }

        return $parameters;
    }

    /** Calendar window parameters renamed for event selection, combined with the catalogue identity predicates.
     * @return list<Parameter>
     */
    private function catalogueCalendar(): array
    {
        $renames = [
            'dateFrom' => 'windowFrom',
            'dateUntil' => 'windowUntil',
            'category[]' => 'eventCategory[]',
            'location[]' => 'eventLocation[]',
            'q' => 'eventQuery',
            'sort' => 'eventSort',
            'dateMode' => 'eventDateMode',
        ];
        $parameters = [];
        foreach ($this->calendar() as $parameter) {
            if ('collectionWindow' !== $parameter->getName()) {
                $parameters[] = $parameter->withName($renames[$parameter->getName()] ?? $parameter->getName());
            }
        }
        $combined = [];
        foreach ([...$parameters, ...$this->catalogue()] as $parameter) {
            if (\in_array($parameter->getName(), ['limit', 'cursor', 'page'], true)) {
                continue;
            }
            if ('temporal' === $parameter->getName()) {
                $schema = $parameter->getSchema();
                $schema['enum'] = ['all', 'not_past', 'past', 'live'];
                $parameter = $parameter->withSchema($schema);
            }
            $combined[$parameter->getName()] = $parameter;
        }

        return array_values($combined);
    }

    /** @return list<Parameter> */
    private function publicationContext(): array
    {
        $parameters = [];
        foreach (
            [
                'locale' => ['type' => 'string', 'maxLength' => OccurrenceQuery::MAX_LOCALE_LENGTH, 'default' => 'en'],
                'after' => ['type' => 'string', 'format' => 'uuid'],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => OccurrenceQuery::MAX_PAGE_SIZE,
                    'default' => 20,
                ],
            ] as $name => $schema
        ) {
            $parameters[] = new Parameter($name, 'query', required: false, schema: $schema);
        }

        return $parameters;
    }

    /** @return list<Parameter> */
    private function mediaList(): array
    {
        $parameters = [];
        foreach (['publisher', 'after'] as $field) {
            $parameters[] = new Parameter(
                $field,
                'query',
                $this->text->get('media.assetList.parameters.' . $field),
                false,
                schema: ['type' => 'string', 'format' => 'uuid'],
            );
        }
        $parameters[] = new Parameter(
            'limit',
            'query',
            $this->text->get('media.assetList.parameters.limit'),
            false,
            schema: ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 25],
        );

        return $parameters;
    }

    /** @param array<string,mixed> $schema */
    private function json(string $description, array $schema): Response
    {
        return new Response($this->text->get($description), new ArrayObject([
            'application/json' => ['schema' => $schema],
            'application/xml' => ['schema' => $schema],
        ]));
    }

    private function binaryText(string $description, string $mime): Response
    {
        return new Response($this->text->get($description), new ArrayObject([$mime => ['schema' => ['type' => 'string']]]));
    }

    /** @return array<string,mixed> */
    private function publicationLink(): array
    {
        $text = ['anyOf' => [['type' => 'string'], ['type' => 'null']]];

        return [
            'type' => 'object',
            'required' => ['id', 'kind', 'type', 'title', 'titleLocale'],
            'additionalProperties' => false,
            'properties' => [
                'id' => ['type' => 'string', 'format' => 'uuid'],
                'kind' => ['type' => 'string', 'enum' => ['content', 'collection']],
                'type' => ['type' => 'string'],
                'title' => $text,
                'titleLocale' => $text,
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function publicationContextSchema(): array
    {
        $identity = ['type' => 'string', 'format' => 'uuid'];
        $link = $this->publicationLink();
        $main = $link;
        $main['properties']['kind'] = ['const' => 'collection'];
        $publisher = [
            'type' => 'object',
            'required' => ['id', 'name', 'visibility', 'version'],
            'additionalProperties' => false,
            'properties' => [
                'id' => $identity,
                'name' => ['type' => 'string'],
                'visibility' => ['type' => 'string', 'enum' => ['public', 'registered', 'private']],
                'version' => ['type' => 'string'],
            ],
        ];

        return [
            'type' => 'object',
            'required' => [
                'id',
                'publisher',
                'parents',
                'collections',
                'nextAfter',
                'locale',
                'publiclyReadable',
                'contextTimezone',
                'mainCollection',
            ],
            'additionalProperties' => false,
            'properties' => [
                'id' => $identity,
                'publisher' => ['anyOf' => [$publisher, ['type' => 'null']]],
                'parents' => ['type' => 'array', 'maxItems' => 2, 'items' => $link],
                'collections' => ['type' => 'array', 'maxItems' => 100, 'items' => $link],
                'nextAfter' => ['anyOf' => [$identity, ['type' => 'null']]],
                'locale' => ['type' => 'string'],
                'publiclyReadable' => ['type' => 'boolean'],
                'contextTimezone' => [
                    'type' => ['string', 'null'],
                    'description' => $this->text->get('publishing.publicationContext.parameters.timezone'),
                ],
                'mainCollection' => [
                    'anyOf' => [$main, ['type' => 'null']],
                    'description' => $this->text->get('publishing.publicationContext.mainCollection.description'),
                ],
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function contextCollectionsSchema(): array
    {
        $identity = ['type' => 'string', 'format' => 'uuid'];
        $text = ['anyOf' => [['type' => 'string'], ['type' => 'null']]];
        $period = [
            'type' => 'object',
            'required' => ['complete', 'dateFrom', 'dateUntil', 'startUtc', 'endUtc'],
            'additionalProperties' => false,
            'properties' => [
                'complete' => ['type' => 'boolean'],
                'dateFrom' => $text,
                'dateUntil' => $text,
                'startUtc' => $text,
                'endUtc' => $text,
            ],
        ];
        $item = [
            'type' => 'object',
            'required' => ['collection', 'context', 'period'],
            'additionalProperties' => false,
            'properties' => [
                'collection' => $this->publicationLink(),
                'context' => $this->publicationLink(),
                'period' => ['anyOf' => [$period, ['type' => 'null']]],
            ],
        ];

        return [
            'type' => 'object',
            'required' => ['id', 'items', 'nextAfter', 'locale'],
            'additionalProperties' => false,
            'properties' => [
                'id' => $identity,
                'items' => ['type' => 'array', 'maxItems' => 100, 'items' => $item],
                'nextAfter' => ['anyOf' => [$identity, ['type' => 'null']]],
                'locale' => ['type' => 'string'],
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function eventRelationChoicesSchema(): array
    {
        $link = [
            'type' => 'object',
            'required' => ['id', 'title', 'titleLocale'],
            'additionalProperties' => false,
            'properties' => [
                'id' => ['type' => 'string', 'format' => 'uuid'],
                'title' => ['type' => ['string', 'null']],
                'titleLocale' => ['type' => ['string', 'null']],
            ],
        ];
        $targets = ['type' => 'array', 'maxItems' => 100, 'items' => $link];

        return [
            'type' => 'object',
            'required' => ['id', 'version', 'previewAvailable', 'current', 'choices'],
            'additionalProperties' => false,
            'properties' => [
                'id' => ['type' => 'string', 'format' => 'uuid'],
                'version' => ['type' => 'string'],
                'previewAvailable' => ['type' => 'boolean'],
                'current' => [
                    'type' => 'object',
                    'required' => ['follow-up', 'substitute'],
                    'additionalProperties' => false,
                    'properties' => ['follow-up' => $targets, 'substitute' => $targets],
                ],
                'choices' => ['$ref' => '#/components/schemas/CalendifyCataloguePage'],
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function socialCompletionSchema(): array
    {
        $session = [
            'type' => 'object',
            'required' => ['access_token', 'token_type', 'expires_at', 'refresh_token', 'refresh_expires_at'],
            'properties' => array_fill_keys(
                ['access_token', 'token_type', 'expires_at', 'refresh_token', 'refresh_expires_at'],
                ['type' => 'string'],
            ),
        ];
        $proof = [
            'type' => 'object',
            'required' => ['provider_proof', 'purpose', 'expires_at', 'account_version'],
            'properties' => array_fill_keys(['provider_proof', 'purpose', 'expires_at', 'account_version'], ['type' => 'string']),
        ];
        $linked = [
            'type' => 'object',
            'required' => ['provider_link', 'provider', 'changed'],
            'properties' => [
                'provider_link' => ['type' => 'string', 'format' => 'uuid'],
                'provider' => ['type' => 'string'],
                'changed' => ['type' => 'boolean'],
            ],
        ];

        return ['oneOf' => [$session, $proof, $linked]];
    }
}
