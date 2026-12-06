<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use Calendify\Core\Module\Personal\Http\State\PersonalMarkProcessor;
use Calendify\Core\Module\Personal\Http\State\PersonalMarkProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/account/personal-marks',
        name: 'calendify_own_personal_mark',
        provider: PersonalMarkProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
        openapi: new Operation(
            description: 'Own current human saved state only. Omit series/originalKey/run/path for a whole-publication mark; supply the exact occurrence or personal tuple otherwise. Unreadable publications return false without private source details. No account selector. Private/no-store.',
            parameters: [
                new Parameter('publication', 'query', 'Publication UUID; no other account can be queried.', true, schema: ['type' => 'string', 'format' => 'uuid']),
                new Parameter('kind', 'query', 'Session like actions use the existing agenda semantics.', true, schema: ['type' => 'string', 'enum' => ['follow', 'like', 'agenda', 'ignore', 'share']]),
                new Parameter('series', 'query', 'Series UUID, required together with originalKey for an cache_occurrence.', false, schema: ['type' => 'string', 'format' => 'uuid']),
                new Parameter('originalKey', 'query', 'Stable original occurrence key, retained after a move.', false, schema: ['type' => 'string', 'minLength' => 1, 'maxLength' => 160]),
                new Parameter('run', 'query', 'Own run UUID, required together with path for a personal placement.', false, schema: ['type' => 'string', 'format' => 'uuid']),
                new Parameter('path', 'query', 'Current placement UUID chain, at most eight slash-separated segments.', false, schema: ['type' => 'string', 'maxLength' => 295]),
            ],
        ),
    ),
    new Put(
        uriTemplate: '/account/personal-marks',
        status: 200,
        input: PersonalMarkInput::class,
        read: false,
        processor: PersonalMarkProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
        openapi: new Operation(
            description: 'Set or clear an own human mark idempotently. Current publication read, original identity and own active run/path are rechecked when enabling. Whole-publication marks remain distinct. No account selector, supplied digest, inferred anchor, entity condition headers or query fields. Private/no-store.',
        ),
    ),
], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class PersonalMarkResource
{
    public function __construct(public bool $enabled) {}
}
