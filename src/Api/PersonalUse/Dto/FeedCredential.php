<?php

declare(strict_types=1);

namespace Calendify\Core\Api\PersonalUse\Dto;

use Calendify\Core\Api\PersonalUse\Value\FeedScope;
use Calendify\Core\Api\Publishing\Dto\PublicationLink;
use Calendify\Core\Api\Value\Identity;
use DateTimeImmutable;

/** Current owner-only metadata, never a secret/digest or a reusable account assertion. */
final readonly class FeedCredential
{
    public function __construct(
        public Identity $id,
        public FeedScope $scope,
        public DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $expiresAt,
        public ?DateTimeImmutable $revokedAt,
        public bool $active,
        public ?PublicationLink $source = null,
        public ?string $anchorDate = null,
    ) {}
}
