<?php

declare(strict_types=1);

namespace Calendify\Core\Api\PersonalUse;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Dto\FeedCredentialPage;
use Calendify\Core\Api\PersonalUse\Dto\IssuedFeedCredential;
use Calendify\Core\Api\PersonalUse\Value\FeedScope;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Export\FormattedPublication;
use DateTimeImmutable;
use SensitiveParameter;

/** Issue, inspect and revoke the current human owner's scoped read-only feed credentials. */
interface PrivateFeedsInterface
{
    public function issue(
        AuthenticatedAccount $actor,
        FeedScope $scope,
        ?DateTimeImmutable $expiresAt = null,
    ): IssuedFeedCredential;

    public function rotate(AuthenticatedAccount $actor, Identity $id): IssuedFeedCredential;

    public function revoke(AuthenticatedAccount $actor, Identity $id): void;

    public function page(
        AuthenticatedAccount $actor,
        ?Identity $after = null,
        int $limit = 25,
        string $locale = 'en',
    ): FeedCredentialPage;

    /** The credential can only invoke its scoped formatter; it never yields a login/account assertion. */
    public function read(
        #[SensitiveParameter] string $credential,
        string $format,
        ?OccurrenceQuery $query = null,
    ): FormattedPublication;
}
