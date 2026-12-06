<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Module\Privacy\Http\State\ErasureConfirmationProcessor;

#[ApiResource(operations: [
    new Post(
        uriTemplate: '/account/erasure',
        status: 200,
        openapi: new Operation(
            summary: 'Confirm current account erasure',
            description: 'Fresh password or linked-provider proof confirms one atomic database erasure. Solely owned resources are removed, shared content/media and other participants survive, private state and subscriptions are removed, and last-administrator protection remains. The success log is appended only after commit. cleanupPending reports outstanding external file/host cleanup; logRecorded=true confirms a retained entry, false reports a failed post-commit append, and null identifies the configured zero-retention policy. The database erasure still stands. No restore detection, replay or public continuation receipt.',
        ),
        input: ErasureConfirmationInput::class,
        read: false,
        processor: ErasureConfirmationProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
], normalizationContext: ['skip_null_values' => false], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class ErasureResultResource
{
    public function __construct(public bool $cleanupPending, public ?bool $logRecorded) {}
}
