<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\Exception\AccessDenied;
use Calendify\Core\Api\Exception\Failure;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Module\Publishing\EditorialWorkspace;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Closure;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;
use Throwable;

/** Committed visibility changes and independent read/write authority, using invented data only. */
final class ReleasePrivacyReadTest extends TestCase
{
    private PublicationScenario $s;

    public function testOwnershipDisplaysRemainNonlockingWhileWritesRetainTheirGuards(): void
    {
        $s = $this->s;
        $ownership = (new CoreServices($s->connection, $s->accounts->clock))->ownership();
        $recipient = $s->accounts->active('OfferReader', 'offer-reader@example.invalid');
        $target = new OwnershipTarget('publisher', $s->publisher);
        $state = $ownership->state($s->owner, $target);
        $offer = $ownership->propose($s->owner, $target, $state->version, $state->resourceVersion, $recipient->id);
        $recording = new QueryRecording();
        $reader = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $api = (new CoreServices($reader, $s->accounts->clock))->ownership();
            $s->connection->beginTransaction();
            $s->connection->fetchAllAssociative('SELECT id FROM account FOR UPDATE');
            $s->connection->fetchAllAssociative('SELECT id FROM ownership_scope FOR UPDATE');
            $s->connection->fetchAllAssociative('SELECT id FROM ownership_offer FOR UPDATE');
            self::assertEquals($state, $api->state($s->owner, $target));
            self::assertNotEmpty($api->roles($s->owner, $target)->items);
            self::assertSame((string) $offer->id, (string) $api->offers($s->owner)->items[0]->id);
            self::assertSame((string) $offer->id, (string) $api->offer($s->owner, $offer->id)->id);
            self::assertFalse($reader->isTransactionActive());
            self::assertTrue($s->connection->isTransactionActive());
            self::assertDoesNotMatchRegularExpression(
                '/FOR UPDATE|LOCK IN SHARE MODE|START TRANSACTION|BEGIN\b/i',
                implode("\n", $recording->statements),
            );
        } finally {
            $s->connection->rollBack();
            $reader->close();
        }
        self::assertSame('withdrawn', $ownership->close($s->owner, $offer->id, $offer->version, 'withdrawn')->state);
    }

    public function testEditorialEffectiveAudienceMatchesOrdinaryDetailAndFilteredPaging(): void
    {
        $s = $this->s;
        $parent = $s->calendar('private-main', 'private');
        $child = $s->event('stale-audience');
        $s->connection->insert(
            'collection_item',
            [
                'public_uuid' => Identity::create()->bytes(),
                'collection_id' => $s->internal($parent->id),
                'child_id' => $s->internal($child->id),
                'position' => 0,
            ],
            ['public_uuid' => ParameterType::BINARY],
        );
        $s->connection->executeStatement(
            "UPDATE publication SET main_collection_id=?,visibility_inheritance='follow_main' WHERE id=?",
            [$s->internal($parent->id), $s->internal($child->id)],
        );
        $editor = $s->editor('AudienceEditor', ['event.manage']);
        $api = (new CoreServices($s->connection, $s->accounts->clock))->resources();
        self::assertNull($api->find($editor, $child->id));
        $context = $api->editorial->item($editor, $child->id);
        self::assertNull($context->preview);
        self::assertNull($context->type);
        self::assertSame('1', $context->version);
        self::assertCount(1, $api->editorial->publications($editor, $s->publisher)->items);
        self::assertSame([],
            $api->editorial->publications($editor, $s->publisher, type: 'calendify.event', limit: 1)->items);
        self::assertNull(
            $api->editorial->publications($editor, $s->publisher, type: 'calendify.event', limit: 1)->nextAfter,
        );
        self::assertNotNull($api->editorial->item($s->owner, $child->id)->preview);
        $s->connection->executeStatement(
            "UPDATE publication SET visibility_inheritance='locked' WHERE id=?",
            [$s->internal($child->id)],
        );
        self::assertNotNull($api->find($editor, $child->id));
        self::assertNotNull($api->editorial->item($editor, $child->id)->preview);
        self::assertCount(1, $api->editorial->publications($editor, $s->publisher, type: 'calendify.event')->items);
    }

    public function testPrivateParentPolicyCannotShapeReadableChildHints(): void
    {
        $s = $this->s;
        $child = $s->event();
        $parent = $s->calendar('private-context', 'private');
        $s->connection->insert(
            'collection_item',
            [
                'public_uuid' => Identity::create()->bytes(),
                'collection_id' => $s->internal($parent->id),
                'child_id' => $s->internal($child->id),
                'position' => 0,
            ],
            ['public_uuid' => ParameterType::BINARY],
        );
        $editor = $s->editor('HintReader', ['event.manage']);
        $types = new TypeRegistry([new EventType(), new CalendarType()],
            recurrenceByType: ['calendify.event' => ['DAILY', 'WEEKLY'], 'calendify.calendar' => ['WEEKLY']]);
        $workspace = InjectedServices::make(EditorialWorkspace::class, [$s->connection, $types]);
        self::assertSame([], $workspace->item($editor, $child->id)->recurrenceFrequencies);
        self::assertSame(['WEEKLY'], $workspace->item($s->owner, $child->id)->recurrenceFrequencies);
        $s->connection->executeStatement(
            "UPDATE publication SET visibility='public' WHERE id=?",
            [$s->internal($parent->id)],
        );
        self::assertSame(['WEEKLY'], $workspace->item($editor, $child->id)->recurrenceFrequencies);
    }

    public function testPublisherListAndDetailCannotHydrateAConcurrentPrivateRename(): void
    {
        $s = $this->s;
        $editor = $s->editor('PublisherObserver', ['event.create']);
        $accounts = (new CoreServices($s->connection, $s->accounts->clock))->resources()->accounts;
        $version = $accounts->currentVersion($s->owner, $s->publisher)->version;
        foreach (['detail', 'list'] as $mode) {
            $version = $accounts->update(
                $s->owner,
                $s->publisher,
                $version,
                AccountPatch::empty()->withDisplayName('Public before commit')->withProfileVisibility('public'),
            )->version;
            $committed = false;
            $nextVersion = $version;
            $gate = new InstallationQueryGate(
                function () use ($accounts, $s, $version, &$committed, &$nextVersion): void {
                    $nextVersion = $accounts->update(
                        $s->owner,
                        $s->publisher,
                        $version,
                        AccountPatch::empty()->withDisplayName('Private after commit')->withProfileVisibility('private'),
                    )->version;
                    $committed = true;
                }, 'SELECT display_name FROM account WHERE id=',
            );
            $reader = SyntheticDatabase::connect(queryGate: $gate);
            FixturePolicies::configure($reader, ['roleRules' => FixturePolicies::roles($s->connection)]);
            try {
                $workspace = InjectedServices::make(EditorialWorkspace::class, [$reader, $s->types]);
                $context = 'detail' === $mode
                    ? $workspace->publisher($editor, $s->publisher)
                    : $workspace->publishers(
                        $editor,
                    )->items[0];
                self::assertTrue($committed);
                self::assertNull($context->name);
                self::assertFalse($reader->isTransactionActive());
            } finally {
                $reader->close();
            }
            $version = $nextVersion;
        }
    }

    public function testDeletionDenialsMatchMissingTargetsAndAuthorizedBlindDeleteStillWorks(): void
    {
        $s = $this->s;
        $hidden = $s->event('hidden-delete', 'private');
        $visible = $s->event('visible-delete');
        $visitor = $s->accounts->active('DeleteVisitor', 'delete-visitor@example.invalid');
        $api = (new CoreServices($s->connection, $s->accounts->clock))->resources()->deletions;
        foreach ([false, true] as $bulk) {
            $delete = fn(Identity $id) => $bulk
                ? $api->deleteMany($visitor, [(string) $id => '1'])
                : $api->deleteOne(
                    $visitor,
                    $id,
                    '1',
                );
            self::assertSame($this->failure(fn() => $delete(Identity::create())),
                $this->failure(fn() => $delete($hidden->id)));
            self::assertSame('access.denied', $this->failure(fn() => $delete($visible->id))[1]);
        }
        $deleter = $s->editor('BlindDeleter', ['publication.delete']);
        self::assertNull($s->publications->get($deleter, $hidden->id));
        $api->deleteOne($deleter, $hidden->id, '1');
        self::assertNull($s->publications->get($s->owner, $hidden->id));
    }

    /** @return array{FailureKind,string,list<string>} */
    private function failure(Closure $operation): array
    {
        try {
            $operation();
            self::fail('Expected a controlled refusal.');
        } catch (Throwable $failure) {
            self::assertInstanceOf(Failure::class, $failure);

            return [$failure->kind(), $failure->publicCode(), $failure instanceof AccessDenied ? $failure->fields : []];
        }
    }

    public function testUnavailableStoredTypesDoNotDiscloseUnreadableTargets(): void
    {
        $s = $this->s;
        $hidden = $s->event('hidden-provider', 'private');
        $visible = $s->event('visible-provider');
        $visitor = $s->accounts->active('ProviderVisitor', 'provider-visitor@example.invalid');
        $types = new TypeRegistry([]);
        $workspace = InjectedServices::make(EditorialWorkspace::class, [$s->connection, $types]);
        $edits = InjectedServices::make(PublicationEdits::class, [$s->connection, $types]);
        foreach (
            [
                fn(Identity $id) => $workspace->item($visitor, $id),
                fn(Identity $id) => $edits->currentVersion($visitor, $id),
                fn(Identity $id) => $edits->update($visitor, $id, '1', EntryPatch::in('en')->withTitle('Refused')),
            ] as $operation
        ) {
            self::assertSame($this->failure(fn() => $operation(Identity::create())),
                $this->failure(fn() => $operation($hidden->id)));
            self::assertSame('capability.unavailable', $this->failure(fn() => $operation($visible->id))[1]);
        }
    }

    public function testReadableForeignHumanProfileDenialsRemainForbidden(): void
    {
        $s = $this->s;
        $reader = $s->accounts->active('HumanObserver', 'human-observer@example.invalid');
        $accounts = (new CoreServices($s->connection, $s->accounts->clock))->resources()->accounts;
        $version = $accounts->settings($s->owner)->version;
        foreach (
            [
                'private' => 'resource.not_found',
                'public' => 'access.denied',
                'registered' => 'access.denied',
            ] as $visibility => $expected
        ) {
            $version = $accounts->update(
                $s->owner,
                $s->owner->id,
                $version,
                AccountPatch::empty()->withProfileVisibility($visibility),
            )->version;
            self::assertSame($expected, $this->failure(fn() => $accounts->currentVersion($reader, $s->owner->id))[1]);
            self::assertSame(
                $expected,
                $this->failure(
                    fn() => $accounts->update(
                        $reader,
                        $s->owner->id,
                        $version,
                        AccountPatch::empty()->withDisplayName('Refused'),
                    ),
                )[1],
            );
        }
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->s = new PublicationScenario();
    }

    protected function tearDown(): void
    {
        if (isset($this->s)) {
            if ($this->s->connection->isTransactionActive()) {
                $this->s->connection->rollBack();
            }
            $this->s->connection->close();
        }
    }
}
