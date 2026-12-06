<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Value\Identity;

/** Independently readable collection identity and title only. */
final readonly class MainCollectionOption
{
    public function __construct(public Identity $id, public ?string $title, public ?string $titleLocale) {}
}
