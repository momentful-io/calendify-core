<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use Calendify\Core\Api\Media\Dto\MediaText;
use Calendify\Core\Extension\Contract\Import\ExternalKey;
use Calendify\Core\Extension\Contract\Import\ImportGraph;
use Calendify\Core\Extension\Contract\Import\ImportPublication;

/** Each caller-declared complete publication unit commits or rolls back as a whole. */
final readonly class BulkImportInput
{
    public const int MAX_UNITS = 100;
    public const int MAX_GRAPHS = 1000;
    public const string UNIT_KEY_PATTERN = '[A-Za-z0-9_.:-]{1,96}';

    private const array EXTERNAL_KEY = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['entity', 'externalId'],
        'properties' => [
            'entity' => ['type' => 'string', 'pattern' => '^' . ExternalKey::ENTITY_PATTERN . '$'],
            'externalId' => ['type' => 'string', 'minLength' => 1, 'maxLength' => ExternalKey::MAX_IDENTIFIER_LENGTH],
            'scope' => [
                'type' => 'array',
                'maxItems' => ExternalKey::MAX_SCOPE_PARTS,
                'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => ExternalKey::MAX_SCOPE_PART_LENGTH],
            ],
        ],
    ];

    private const array MEDIA = [
        'type' => 'array',
        'maxItems' => ImportGraph::MAX_MEDIA,
        'items' => [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['slot', 'locale'],
            'description' => 'Place an existing current usable original using asset and assetVersion; omit both to remove exactly this slot/locale. Removal has no alt/caption/crop. Omitted slots are preserved.',
            'properties' => [
                'slot' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_.-]{0,95}$'],
                'locale' => ['type' => 'string', 'maxLength' => MediaText::MAX_LOCALE_LENGTH],
                'asset' => ['type' => ['string', 'null'], 'format' => 'uuid'],
                'assetVersion' => ['type' => ['string', 'null'], 'pattern' => '^[1-9][0-9]{0,19}$'],
                'alt' => ['type' => ['string', 'null'], 'maxLength' => MediaText::MAX_ALT_LENGTH],
                'caption' => ['type' => ['string', 'null'], 'maxLength' => MediaText::MAX_CAPTION_LENGTH],
                'crop' => [
                    'type' => ['object', 'null'],
                    'additionalProperties' => false,
                    'required' => ['x', 'y', 'width', 'height'],
                    'properties' => [
                        'x' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9999],
                        'y' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9999],
                        'width' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10000],
                        'height' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10000],
                    ],
                ],
            ],
        ],
    ];

    /** @param array<array-key,mixed> $units */
    public function __construct(
        #[ApiProperty(openapiContext: ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$'])]
        public string $sourceVersion,
        #[ApiProperty(openapiContext: [
            'type' => 'array',
            'minItems' => 1,
            'maxItems' => self::MAX_UNITS,
            'items' => [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['id', 'graphs'],
                'properties' => [
                    'id' => ['type' => 'string', 'pattern' => '^' . self::UNIT_KEY_PATTERN . '$'],
                    'graphs' => [
                        'type' => 'array',
                        'minItems' => 1,
                        'maxItems' => self::MAX_GRAPHS,
                        'items' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'required' => ['entity', 'externalId', 'publication'],
                            'properties' => [
                                'entity' => ['type' => 'string', 'pattern' => '^' . ExternalKey::ENTITY_PATTERN . '$'],
                                'externalId' => [
                                    'type' => 'string',
                                    'minLength' => 1,
                                    'maxLength' => ExternalKey::MAX_IDENTIFIER_LENGTH,
                                ],
                                'scope' => [
                                    'type' => 'array',
                                    'maxItems' => ExternalKey::MAX_SCOPE_PARTS,
                                    'items' => [
                                        'type' => 'string',
                                        'minLength' => 1,
                                        'maxLength' => ExternalKey::MAX_SCOPE_PART_LENGTH,
                                    ],
                                ],
                                'publication' => ['$ref' => '#/components/schemas/Entry.CreatePublicationInput'],
                                'feedUid' => [
                                    'type' => ['string', 'null'],
                                    'maxLength' => ImportPublication::MAX_FEED_UID_LENGTH,
                                ],
                                'parents' => [
                                    'type' => 'array',
                                    'maxItems' => ImportGraph::MAX_PARENTS,
                                    'items' => [
                                        'type' => 'object',
                                        'additionalProperties' => false,
                                        'required' => ['collection'],
                                        'properties' => [
                                            'collection' => self::EXTERNAL_KEY,
                                            'position' => [
                                                'type' => 'integer',
                                                'minimum' => -2147483648,
                                                'maximum' => 2147483647,
                                            ],
                                        ],
                                    ],
                                ],
                                'main' => ['oneOf' => [self::EXTERNAL_KEY, ['type' => 'null']]],
                                'aliases' => [
                                    'type' => 'array',
                                    'maxItems' => ImportGraph::MAX_ALIASES,
                                    'items' => self::EXTERNAL_KEY,
                                ],
                                'context' => [
                                    'oneOf' => [self::EXTERNAL_KEY, ['type' => 'null']],
                                    'description' => 'Required source-owned canonical parent for types whose descriptor requires a context; definitions use normalized times.',
                                ],
                                'media' => self::MEDIA,
                            ],
                        ],
                    ],
                ],
            ],
        ])]
        public array $units,
    ) {}
}
