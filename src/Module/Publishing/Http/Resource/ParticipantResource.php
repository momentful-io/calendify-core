<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use Calendify\Core\Api\Publishing\Dto\Participant;

final readonly class ParticipantResource
{
    public function __construct(public PersonResource $person, public string $role, public int $position) {}

    public static function from(Participant $participant): self
    {
        return new self(PersonResource::from($participant->person), $participant->role, $participant->position);
    }
}
