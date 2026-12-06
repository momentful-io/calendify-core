<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\ContentDetails;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Publishing\Value\Text\PublicationText;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Extension\Contract\Type\ContentTypeProvider;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;
use Calendify\Core\Extension\Contract\Type\ValidationContext;
use Calendify\Core\Extension\Contract\Type\Violation;
use Calendify\Core\Module\Publishing\Http\Resource\CollectionResource;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Publishing\TypedTextPatch;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class PublicationTextTest extends TestCase
{
    private PublicationScenario $scenario;
    private CoreFactory $factory;

    public function testLocalizedReplacementKeepsNullFallbackDistinctFromExplicitEmptyAndPreservesPayload(): void
    {
        $api = $this->factory->resources();
        $event = $this->scenario->event();
        $payload = '{"schema":"urn:invented:future-event:99", "data":{"retained":true}}';
        $this->scenario->connection->update(
            'content',
            ['attributes' => $payload],
            ['id' => $this->scenario->internal($event->id)],
        );
        $original = $this->scenario->connection->fetchOne('SELECT attributes FROM content');
        $api->entries->update(
            $this->scenario->owner,
            $event->id,
            '1',
            TypedTextPatch::entry(new PublicationText('en', 'English title', 'English summary', 'English description')),
        );
        $api->entries->update(
            $this->scenario->owner,
            $event->id,
            '2',
            TypedTextPatch::entry(new PublicationText('de', 'Deutscher Titel', null, '')),
        );
        $view = $api->find(null, $event->id, 'de-AT');
        self::assertNotNull($view);
        self::assertSame('Deutscher Titel', $view->title);
        self::assertSame('English summary', $view->summary);
        self::assertSame('', $view->body);
        self::assertSame(['title' => 'de', 'summary' => 'en', 'body' => 'de'], $view->textLocales);
        self::assertSame($original, $view->payload);
        self::assertSame('3', $view->version);
    }

    public function testStaleVersionAndUnrelatedReaderCannotReplaceText(): void
    {
        $api = $this->factory->resources();
        $event = $this->scenario->event();
        $text = new PublicationText('en', 'Replacement');
        $api->entries->update($this->scenario->owner, $event->id, '1', TypedTextPatch::entry($text));
        $this->reject(
            fn() => $api->entries->update(
                $this->scenario->owner,
                $event->id,
                '1',
                TypedTextPatch::entry(new PublicationText('en', 'Lost update')),
            ),
            'write.precondition_failed',
        );
        $stranger = $this->scenario->accounts->active('Stranger', 'stranger@example.invalid');
        $this->reject(fn() => $api->entries->update($stranger, $event->id, '2', TypedTextPatch::entry($text)),
            'access.denied');
        self::assertSame('Replacement', $api->find(null, $event->id)?->title);
    }

    private function reject(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Expected ' . $code);
        } catch (InvalidArgumentException|DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testCollectionIdentifierCommonSaveKeepsUuidAndDropsTheOldAddress(): void
    {
        $s = $this->scenario;
        $collections = $this->factory->resources()->collections;
        $calendar = $s->calendar('identifier-before');
        $patch = CollectionPatch::in('en')->withTitle('Renamed calendar')->withSlug('identifier-after');
        $saved = $collections->update($s->owner, $calendar->id, $calendar->version, $patch);
        self::assertSame((string) $calendar->id, (string) $saved->id);
        self::assertSame('2', $saved->version);
        $view = $collections->get(null, $calendar->id);
        self::assertNotNull($view);
        self::assertSame('Renamed calendar', $view->title);
        self::assertSame('identifier-after', $view->slug);
        self::assertSame('identifier-after', CollectionResource::from($view)->slug);
        self::assertNull($collections->resolve(null, $s->publisher, 'identifier-before'));
        self::assertSame(
            (string) $calendar->id,
            (string) $collections->resolve(null, $s->publisher, 'identifier-after')?->id,
        );
        self::assertSame('2', $collections->update($s->owner, $calendar->id, '2', $patch)->version);
        $this->reject(fn() => $collections->update($s->owner, $calendar->id, '1', $patch), 'write.precondition_failed');
    }

    public function testCollectionIdentifierConflictRollsBackTheWholeObjectAndPreservesRights(): void
    {
        $s = $this->scenario;
        $api = $this->factory->resources();
        $calendar = $s->calendar('identifier-original');
        $other = $s->calendar('identifier-taken');
        try {
            $api->collections->update(
                $s->owner,
                $calendar->id,
                '1',
                CollectionPatch::in('en')->withTitle('Must roll back')->withSlug('identifier-taken'),
            );
            self::fail('The publisher-scoped unique identifier must refuse the whole common save.');
        } catch (UniqueConstraintViolationException) {
            self::assertSame('1', $s->version($calendar->id));
        }
        $view = $api->collections->get(null, $calendar->id);
        self::assertNotNull($view);
        self::assertSame('Invented calendar', $view->title);
        self::assertSame('identifier-original', $view->slug);
        self::assertSame(
            (string) $other->id,
            (string) $api->collections->resolve(null, $s->publisher, 'identifier-taken')?->id,
        );
        $stranger = $s->accounts->active('IdentifierStranger', 'identifier-stranger@example.invalid');
        $this->reject(
            fn() => $api->collections->update(
                $stranger,
                $calendar->id,
                '1',
                CollectionPatch::in('en')->withSlug('identifier-hijack'),
            ),
            'access.denied',
        );
        $event = $s->event('entry-identifier');
        self::assertFalse((new ReflectionClass(EntryPatch::class))->hasMethod('withSlug'));
        self::assertSame('1', $s->version($event->id));
        foreach (['', 'Uppercase', 'under_score', '../path', str_repeat('a', 161)] as $invalid) {
            $this->reject(fn() => CollectionPatch::in('en')->withSlug($invalid), 'publication.invalid_patch');
        }
    }

    public function testBlindCollectionIdentifierWriteDoesNotRevealCurrentPrivateEquality(): void
    {
        $s = $this->scenario;
        $collections = $this->factory->resources()->collections;
        $calendar = $s->calendar('hidden-identifier', 'private');
        $manager = $s->editor('IdentifierManager', ['calendar.manage']);
        self::assertNull($collections->get($manager, $calendar->id));
        self::assertNull($this->factory->editorialWorkspace()->item($manager, $calendar->id)->preview);
        $same = $collections->update(
            $manager,
            $calendar->id,
            '1',
            CollectionPatch::in('en')->withSlug('hidden-identifier'),
        );
        self::assertSame('2', $same->version);
        $changed = $collections->update(
            $manager,
            $calendar->id,
            '2',
            CollectionPatch::in('en')->withSlug('hidden-replacement'),
        );
        self::assertSame('3', $changed->version);
        self::assertNull($collections->get($manager, $calendar->id));
        self::assertSame('hidden-replacement', $collections->get($s->owner, $calendar->id)?->slug);
    }

    public function testInstalledTypeRejectsInvalidEffectiveTextAndRollsBackWithoutVersionOrTextChange(): void
    {
        $api = $this->factory->resources();
        $event = $api->entries->create($this->scenario->owner, $this->draft());
        $before = $this->scenario->connection->fetchAllAssociative(
            'SELECT * FROM publication_text ORDER BY publication_id,locale',
        );
        $this->reject(
            fn() => $api->entries->update(
                $this->scenario->owner,
                $event->id,
                '1',
                TypedTextPatch::entry(new PublicationText('en', 'Valid title', body: 'Rejected description')),
            ),
            'publication.type_invalid',
        );
        $view = $api->find(null, $event->id);
        self::assertNotNull($view);
        self::assertSame('Approved description', $view->body);
        self::assertSame('1', $view->version);
        self::assertSame(
            $before,
            $this->scenario->connection->fetchAllAssociative(
                'SELECT * FROM publication_text ORDER BY publication_id,locale',
            ),
        );
        $this->reject(
            fn() => $api->entries->update(
                $this->scenario->owner,
                $event->id,
                '1',
                EntryPatch::in('de')->withTitle('Rejected title'),
            ),
            'publication.type_invalid',
        );
    }

    private function draft(
        string $state = 'published',
        string $body = 'Approved description',
        string $slug = 'validated',
    ): PublicationDraft {
        return new PublicationDraft(
            $this->scenario->publisher,
            'synthetic.editorial',
            'en',
            'Valid title',
            $slug,
            '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
            'public',
            $state,
            FixedTimeDefinition::date('2026-11-01'),
            body: $body,
        );
    }

    public function testAudienceAndStatusEditsValidateCurrentCombinedState(): void
    {
        $api = $this->factory->resources();
        $event = $api->entries->create($this->scenario->owner, $this->draft('draft', 'Unready description'));
        $this->reject(
            fn() => $api->entries->update(
                $this->scenario->owner,
                $event->id,
                '1',
                EntryPatch::in('en')->withVisibility('public')->withState('published'),
            ),
            'publication.type_invalid',
        );
        self::assertNull($api->find(null, $event->id));
        self::assertSame('1', $this->scenario->version($event->id));
        $event = $api->entries->create($this->scenario->owner, $this->draft(slug: 'second'));
        $this->reject(
            fn() => $api->entries->update(
                $this->scenario->owner,
                $event->id,
                '1',
                EntryPatch::in('en')->withContentDetails(new ContentDetails('cancelled')),
            ),
            'publication.type_invalid',
        );
        self::assertSame('scheduled', $api->find(null, $event->id)?->details?->eventStatus);
    }

    public function testBlindManagerCanWriteTextWithoutReceivingCurrentPrivateFields(): void
    {
        $api = $this->factory->resources();
        $event = $this->scenario->event(visibility: 'private');
        $manager = $this->scenario->editor('Manager', ['event.manage']);
        self::assertNull($api->find($manager, $event->id));
        self::assertNull($this->factory->editorialWorkspace()->item($manager, $event->id)->preview);
        $result = $api->entries->update(
            $manager,
            $event->id,
            '1',
            TypedTextPatch::entry(new PublicationText('en', 'Authorized replacement', body: 'Private replacement')),
        );
        self::assertSame('2', $result->version);
        self::assertNull($api->find($manager, $event->id));
        self::assertSame('Private replacement', $api->find($this->scenario->owner, $event->id)?->body);
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->scenario = new PublicationScenario();
        $this->factory = new CoreFactory(
            $this->scenario->connection, $this->scenario->accounts->clock,
            types: [new EventType(), new CalendarType(), new EditorialValidationType()],
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
    }
}

/** Independent installed provider checks combinations against the effective post-edit draft. */
final class EditorialValidationType implements ContentTypeProvider
{
    public function describe(): TypeDefinition
    {
        return new TypeDefinition(
            'synthetic.editorial',
            PublicationKind::Entry,
            'urn:calendify:payload:content-event:1',
            'event.create',
            'event.manage',
            'event.publish',
        );
    }

    public function schemas(): iterable
    {
        return [];
    }

    public function validate(PublicationDraft $draft, ValidationContext $context): array
    {
        return ('published' === $draft->state && 'Approved description' !== $draft->body)
        || !str_starts_with($draft->title, 'Valid')
        || 'cancelled' === $draft->details?->eventStatus
        || (null === $draft->time && !$context->hasAuthoredTime)
            ? [new Violation('synthetic.invalid', 'body', 'synthetic.invalid')] : [];
    }
}
