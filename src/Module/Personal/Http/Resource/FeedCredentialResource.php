<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Post;
use Calendify\Core\Api\PersonalUse\Dto\FeedCredential;
use Calendify\Core\Module\Personal\Http\State\FeedCredentialsState;
use Calendify\Core\Module\Publishing\Http\Resource\PublicationContextResource;
use SensitiveParameter;

#[ApiResource(operations: [
    new Post(
        uriTemplate: '/account/feed-credentials',
        input: FeedCredentialInput::class,
        read: false,
        name: 'calendify_feed_issue',
        processor: FeedCredentialsState::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'description' => 'export.feedCredentials.description']],
    ),
    new Post(
        uriTemplate: '/account/feed-credentials/{id}/rotation',
        input: false,
        read: false,
        deserialize: false,
        name: 'calendify_feed_rotate',
        processor: FeedCredentialsState::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'description' => 'export.feedCredentials.description']],
    ),
    new Delete(
        uriTemplate: '/account/feed-credentials/{id}',
        input: false,
        read: false,
        name: 'calendify_feed_revoke',
        processor: FeedCredentialsState::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'description' => 'export.feedCredentials.description']],
    ),
], normalizationContext: ['skip_null_values' => false], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class FeedCredentialResource
{
    /** @param array{id:string,kind:string,type:string,title:?string,titleLocale:?string}|null $source */
    public function __construct(
        public string $id,
        public string $kind,
        public ?string $target,
        public bool $favoritesOnly,
        public ?string $context,
        public string $timezone,
        public string $locale,
        public string $createdAt,
        public ?string $expiresAt,
        public ?string $revokedAt,
        public bool $active,
        #[SensitiveParameter] public ?string $credential = null,
        public ?array $source = null,
        public ?string $anchorDate = null,
    ) {}

    public static function from(FeedCredential $value, #[SensitiveParameter] ?string $credential = null): self
    {
        return new self(
            (string) $value->id,
            $value->scope->kind,
            null === $value->scope->target ? null : (string) $value->scope->target,
            $value->scope->favoritesOnly,
            null === $value->scope->context ? null : (string) $value->scope->context,
            $value->scope->timezone,
            $value->scope->locale,
            $value->createdAt->format('Y-m-d\TH:i:s.u\Z'),
            $value->expiresAt?->format('Y-m-d\TH:i:s.u\Z'),
            $value->revokedAt?->format('Y-m-d\TH:i:s.u\Z'),
            $value->active,
            $credential,
            null === $value->source ? null : PublicationContextResource::link($value->source),
            $value->anchorDate,
        );
    }
}
