<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Personal\Persistence\PersonalSubscriptionStore;
use Calendify\Core\Module\Publishing\PublicationAccess;
use DateTimeImmutable;

/** Own selections; admitted source keys and canonical hash are never request fields.
 * @internal
 */
final readonly class PersonalMarkWorkflow
{
    public function __construct(
        private PersonalSubscriptionStore $personalSubscriptionStore,
        private Persistence\PersonalSourceQueries $personalSourceQueries,
        private PublicationAccess $publicationAccess,
    ) {}

    public function followCreatedCollection(AccountAuthority $account, Identity $id, DateTimeImmutable $now): void
    {
        if ('user' !== $this->personalSourceQueries->creatorAccountKind($account)) {
            return;
        }
        $access = $this->publicationAccess;
        $row = $access->metadata($id);
        if (false !== $row && $access->readable($row, $account)) {
            $this->set($account->id, $row, 'follow', true, $now);
        }
    }

    /** @param array<string, mixed> $publication */
    public function set(
        string $account,
        array $publication,
        string $kind,
        bool $enabled,
        DateTimeImmutable $now,
        ?SelectionTarget $selection = null,
        ?string $series = null,
        ?string $run = null,
    ): void {
        if ('follow' === $kind) {
            $this->personalSubscriptionStore->follow($account, (string) $publication['id'], $enabled, $now);

            return;
        }
        $target = $selection ?? SelectionTarget::publication(Identity::fromBytes((string) $publication['public_uuid']));
        if (!$enabled) {
            if ($this->has($account, $publication, $kind, $target)) {
                $this->personalSourceQueries->removeSelection($account, $kind, $publication, $target);
            }

            return;
        }
        if (!$this->has($account, $publication, $kind, $target)) {
            $this->personalSourceQueries->insertSelection($account, $kind, $publication, $target, $series, $run, $now);
        }
    }

    /** @param array<string, mixed> $publication */
    public function has(string $account, array $publication, string $kind, ?SelectionTarget $target = null): bool
    {
        if ('follow' === $kind) {
            return $this->personalSubscriptionStore->follows($account, (string) $publication['id']);
        }
        $row = $this->personalSourceQueries->selection(
            $account,
            $kind,
            $publication,
            $target ?? SelectionTarget::publication(Identity::fromBytes((string) $publication['public_uuid'])),
        );
        if (false === $row) {
            return false;
        }
        self::requireTarget(
            $row,
            $target ?? SelectionTarget::publication(Identity::fromBytes((string) $publication['public_uuid'])),
        );

        return true;
    }

    /** @param array<string,mixed> $row Current own saved row; never a caller-supplied identity verdict */
    public static function requireTarget(array $row, SelectionTarget $target): void
    {
        if ([
            $target->series?->bytes(),
            $target->originalKey,
            $target->run?->bytes(),
            null === $target->path ? null : (string) $target->path,
        ]
            !== [$row['series_uuid'], $row['original_key'], $row['run_uuid'], $row['placement_path']]) {
            throw new OperationFailed('selection.target_identity_conflict');
        }
    }
}
