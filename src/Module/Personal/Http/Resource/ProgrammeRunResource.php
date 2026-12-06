<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Api\PersonalUse\Dto\ProgrammeRun;
use Calendify\Core\Module\Personal\Http\State\ProgrammeRunProcessor;
use Calendify\Core\Module\Personal\Http\State\ProgrammeRunProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/account/programme-runs/{id}',
        name: 'calendify_own_programme_run',
        provider: ProgrammeRunProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
        openapi: new Operation(
            description: 'One of the current human account\'s own programme starts. Requires a bearer token.',
        ),
    ),
    new Post(
        uriTemplate: '/account/programme-runs',
        input: ProgrammeStartInput::class,
        read: false,
        processor: ProgrammeRunProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
    new Delete(
        uriTemplate: '/account/programme-runs/{id}',
        status: 200,
        input: false,
        output: ProgrammeRunResource::class,
        read: false,
        processor: ProgrammeRunProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
        openapi: new Operation(
            description: 'End this current human account\'s programme run idempotently, returning its ended representation. An already ended own run remains ended; another account\'s run is inaccessible. No body, query fields or entity condition headers.',
        ),
    ),
], normalizationContext: ['skip_null_values' => false], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class ProgrammeRunResource
{
    public function __construct(
        public string $id,
        public string $anchorDate,
        public string $timezone,
        public string $state,
        public ?string $programme,
        public ?string $title,
        public ?string $titleLocale,
        public ?int $currentDay = null,
        public ?int $spanDays = null,
        public ?string $endDate = null,
    ) {}

    public static function from(ProgrammeRun $run): self
    {
        return new self(
            (string) $run->id,
            $run->anchorDate,
            $run->timezone,
            $run->state,
            null === $run->programme ? null : (string) $run->programme,
            $run->title,
            $run->titleLocale,
            $run->currentDay,
            $run->spanDays,
            $run->endDate,
        );
    }
}
