<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Api\IdentityAccess\Dto\RegistrationInput;
use Calendify\Core\Module\Accounts\Http\State\RegistrationProcessor;

#[ApiResource(operations: [
    new Post(
        uriTemplate: '/registrations',
        status: 202,
        input: RegistrationInput::class,
        output: false,
        read: false,
        processor: RegistrationProcessor::class,
        extraProperties: ['documentation' => ['security' => 'public']],
    ),
    new Post(
        uriTemplate: '/registrations/confirm',
        status: 204,
        input: EmailConfirmationInput::class,
        output: false,
        read: false,
        processor: RegistrationProcessor::class,
        extraProperties: ['documentation' => ['security' => 'public']],
    ),
    new Post(
        uriTemplate: '/registrations/confirmation-requests',
        status: 202,
        openapi: new Operation(
            summary: 'Request another pending-registration confirmation',
            description: 'Generic accepted response for every allowed email. Only a live eligible local registration receives a new proof. Preserves its identity, credentials and original expiry; active, expired, protected and unknown targets are unchanged. Uses the existing registration rate, CAPTCHA and enablement policy.',
        ),
        input: ConfirmationResendInput::class,
        output: false,
        read: false,
        processor: RegistrationProcessor::class,
        extraProperties: ['documentation' => ['security' => 'public']],
    ),
], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class RegistrationActionsResource {}
