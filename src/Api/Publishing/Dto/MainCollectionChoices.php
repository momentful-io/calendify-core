<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Value\Identity;

/** Management does not imply preview. An unavailable preview never means an empty selection. */
final readonly class MainCollectionChoices
{
    /** @param list<MainCollectionOption> $choices */
    public function __construct(
        public Identity $id,
        public string $version,
        public bool $previewAvailable,
        public ?MainCollectionOption $current,
        public array $choices,
        public ?string $next,
        public PublicationKind $kind = PublicationKind::Entry,
    ) {}
}
