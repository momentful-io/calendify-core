<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Value\Publication;

/** Editorial release state of a publication, independent of its visibility and of moderation. */
enum PublishingState: string
{
    /** Not released; only accounts with a grant to read private publications see it. */
    case Draft = 'draft';

    /** Released to the audience that its visibility selects. */
    case Published = 'published';

    /** Withdrawn from its audience; only accounts with a grant to read private publications see it. */
    case Archived = 'archived';
}
