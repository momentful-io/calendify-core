<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Value\Catalogue;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Value\Identity;

/** Authored catalogue reference and declared participant role; ordering belongs to the selection. */
final readonly class PersonAssignment
{
    public function __construct(public Identity $person, public string $role = 'speaker')
    {
        if (!preg_match('/\A[a-z][a-z0-9_.-]{0,95}\z/', $role)) {
            throw new InvalidInput('person.invalid_role');
        }
    }
}
