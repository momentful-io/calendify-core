<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Module\Accounts\Http\State\CaptchaProcessor;
use Calendify\Core\Module\Accounts\Http\State\CaptchaProvider;

#[ApiResource(operations: [
    new Post(
        uriTemplate: '/challenges',
        status: 200,
        input: CaptchaIssueInput::class,
        read: false,
        processor: CaptchaProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
    new Get(
        uriTemplate: '/challenges/{id}/image',
        formats: ['png' => ['image/png']],
        output: false,
        name: 'calendify_captcha_image',
        provider: CaptchaProvider::class,
        extraProperties: ['documentation' => ['security' => 'public']],
        openapi: new Operation(
            description: 'Image of an issued CAPTCHA challenge for the client that requested it. No account is required.',
        ),
    ),
], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class CaptchaResource
{
    public function __construct(
        public string $id,
        public string $purpose,
        public string $expiresAt,
        public string $locale,
        public string $image,
    ) {}
}
