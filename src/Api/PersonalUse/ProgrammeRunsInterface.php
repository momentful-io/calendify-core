<?php

declare(strict_types=1);

namespace Calendify\Core\Api\PersonalUse;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Dto\ProgrammeRun;
use Calendify\Core\Api\PersonalUse\Dto\ProgrammeRunPage;
use Calendify\Core\Api\Value\Identity;

/** Current human account only; clients/editors/creators cannot select another participant. */
interface ProgrammeRunsInterface
{
    /** Current programme/graph admission applies on retries too; an ended start is never rejoined.
     * @phpstan-impure
     */
    public function start(
        AuthenticatedAccount $actor,
        Identity $run,
        Identity $programme,
        string $anchorDate,
        string $timezone,
        string $locale = 'en',
    ): ProgrammeRun;

    /** @phpstan-impure */
    public function get(AuthenticatedAccount $actor, Identity $run, string $locale = 'en'): ProgrammeRun;

    /** Own active starts only, in UUID order. No hidden total or another person's preferences.
     * @phpstan-impure
     */
    public function page(
        AuthenticatedAccount $actor,
        string $locale = 'en',
        ?Identity $after = null,
        int $limit = 25,
        ?Identity $programme = null,
    ): ProgrammeRunPage;

    /** End only the caller's participation; keep run identity/anchor and other participants intact.
     * @phpstan-impure
     */
    public function end(AuthenticatedAccount $actor, Identity $run, string $locale = 'en'): ProgrammeRun;
}
