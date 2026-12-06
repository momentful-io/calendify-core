<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Personal;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Doctrine\DBAL\ParameterType;

/** Authored source fixtures only; no public programme/precise-mark writer is claimed. */
final readonly class PersonalSourceScenario
{
    public PublicationScenario $base;
    public AuthenticatedAccount $alice;
    public Identity $root;
    public Identity $event;
    public Identity $series;

    public function __construct()
    {
        $this->base = new PublicationScenario();
        $this->alice = $this->base->accounts->active('Alice', 'alice@example.invalid');
        $this->root = $this->base->calendar()->id;
        $this->event = $this->base->event()->id;
        $this->series = Identity::fromBytes(
            (string) $this->base->connection->fetchOne(
                'SELECT public_uuid FROM time_rule WHERE content_id=?',
                [$this->base->internal($this->event)],
            ),
        );
    }

    public function run(
        AuthenticatedAccount $participant,
        string $state = 'active',
        string $anchor = '2026-03-28',
        string $zone = 'Europe/Berlin',
    ): Identity {
        $id = Identity::create();
        $s = $this->base;
        $s->connection->insert('collection_run', [
            'public_uuid' => $id->bytes(),
            'collection_id' => $s->internal($this->root),
            'created_by' => $s->accounts->internal($s->owner),
            'anchor_date' => $anchor,
            'timezone' => $zone,
            'created_at' => '2026-10-25 12:00:00.000000',
        ], ['public_uuid' => ParameterType::BINARY]);
        $this->participate($id, $participant, $state);

        return $id;
    }

    public function participate(Identity $run, AuthenticatedAccount $participant, string $state = 'active'): void
    {
        $this->base->connection->insert('collection_subscription', [
            'run_id' => $this->runKey($run),
            'account_id' => $this->base->accounts->internal($participant),
            'state' => $state,
            'role_key' => 'attendee',
        ]);
    }

    public function runKey(Identity $run): string
    {
        return (string) $this->base->connection->fetchOne(
            'SELECT id FROM collection_run WHERE public_uuid=?',
            [$run->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function mark(AuthenticatedAccount $actor, string $kind, SelectionTarget $target): void
    {
        $s = $this->base;
        if ('follow' === $kind) {
            $s->connection->insert('collection_subscription', [
                'account_id' => $s->accounts->internal($actor),
                'collection_id' => $s->internal($target->publication),
                'state' => 'active',
                'created_at' => '2026-10-25 12:00:00.000000',
            ]);

            return;
        }
        $series = null === $target->series
            ? null
            : $s->connection->fetchOne(
                'SELECT id FROM time_rule WHERE public_uuid=?',
                [$target->series->bytes()],
                [ParameterType::BINARY],
            );
        $s->connection->insert('personal_selection', [
            'account_id' => $s->accounts->internal($actor),
            'kind' => $kind,
            'publication_id' => $s->internal($target->publication),
            'target_key' => $target->digest(),
            'series_id' => $series,
            'original_key' => $target->originalKey,
            'run_id' => null === $target->run ? null : $this->runKey($target->run),
            'placement_path' => null === $target->path ? null : (string) $target->path,
            'created_at' => '2026-10-25 12:00:00.000000',
        ], ['target_key' => ParameterType::BINARY]);
    }
}
