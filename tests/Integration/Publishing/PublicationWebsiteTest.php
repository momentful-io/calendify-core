<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class PublicationWebsiteTest extends TestCase
{
    private PublicationScenario $scenario;
    private CoreFactory $factory;

    public function testWebsiteCreationReplacementAndExplicitClearPreserveOtherFields(): void
    {
        $api = $this->factory->resources()->entries;
        $event = $api->create(
            $this->scenario->owner,
            new PublicationDraft(
                $this->scenario->publisher,
                'calendify.event',
                'en',
                'Website event',
                'website-event',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-01'),
                body: 'Preserved description',
                website: 'https://example.invalid/first',
            ),
        );
        self::assertSame('https://example.invalid/first', $api->get(null, $event->id)?->website);
        self::assertTrue(
            $this->factory
                ->editorialWorkspace()->item($this->scenario->owner, $event->id)->canEditWebsite,
        );
        self::assertContains(
            'calendify.event',
            $this->factory
                ->editorialWorkspace()->creation(
                    $this->scenario->owner,
                    $this->scenario->publisher,
                    'calendify.event',
                )->linkableTypes,
        );
        $api->update(
            $this->scenario->owner,
            $event->id,
            '1',
            EntryPatch::in('en')->withWebsite('https://example.invalid/replacement'),
        );
        $view = $api->get(null, $event->id);
        self::assertNotNull($view);
        self::assertSame('2', $view->version);
        self::assertSame('https://example.invalid/replacement', $view->website);
        self::assertSame('Preserved description', $view->body);
        $api->update($this->scenario->owner, $event->id, '2', EntryPatch::in('en')->withoutWebsite());
        self::assertNull($api->get(null, $event->id)?->website);
    }

    public function testFieldPermissionIsRequiredInAdditionToCurrentManageAuthority(): void
    {
        $event = $this->scenario->event(visibility: 'private');
        $manager = $this->scenario->editor('Manager', ['event.manage']);
        $api = $this->factory->resources()->entries;
        self::assertFalse($this->factory->editorialWorkspace()->item($manager, $event->id)->canEditWebsite);
        self::assertNull($api->get($manager, $event->id));
        $this->reject(
            fn() => $api->update(
                $manager,
                $event->id,
                '1',
                EntryPatch::in('en')->withWebsite('https://example.invalid/denied'),
            ),
            'access.denied',
        );
        $linkOnly = $this->scenario->editor('LinkOnly', ['event.link.edit']);
        $this->reject(
            fn() => $api->update(
                $linkOnly,
                $event->id,
                '1',
                EntryPatch::in('en')->withWebsite('https://example.invalid/denied'),
            ),
            'resource.not_found',
        );
        $blind = $this->scenario->editor('Blind', ['event.manage', 'event.link.edit']);
        $result = $api->update(
            $blind,
            $event->id,
            '1',
            EntryPatch::in('en')->withWebsite('https://example.invalid/authorized'),
        );
        self::assertSame('2', $result->version);
        self::assertNull($api->get($blind, $event->id));
        self::assertSame('https://example.invalid/authorized', $api->get($this->scenario->owner, $event->id)?->website);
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

    public function testStaleWebsiteWriteCannotOverwriteCurrentTextOrUnsafeSchemeReachOutput(): void
    {
        $event = $this->scenario->event();
        $api = $this->factory->resources()->entries;
        $api->update($this->scenario->owner, $event->id, '1', EntryPatch::in('en')->withTitle('Changed title'));
        $this->reject(
            fn() => $api->update(
                $this->scenario->owner,
                $event->id,
                '1',
                EntryPatch::in('en')->withWebsite('https://example.invalid/stale'),
            ),
            'write.precondition_failed',
        );
        $this->reject(
            fn() => $api->update(
                $this->scenario->owner,
                $event->id,
                '2',
                EntryPatch::in('en')->withWebsite('javascript:alert(1)'),
            ),
            'publication.invalid_website',
        );
        self::assertSame('2', $this->scenario->version($event->id));
        self::assertNull($api->get(null, $event->id)?->website);
        // Direct SQL bypass is not a supported write, but corrupt stored links still fail closed.
        $this->scenario->connection->update(
            'content',
            ['website' => 'javascript:alert(1)'],
            ['id' => $this->scenario->internal($event->id)],
        );
        $this->reject(fn() => $api->get(null, $event->id), 'publication.invalid_website');
        $api->update($this->scenario->owner, $event->id, '2', EntryPatch::in('en')->withoutWebsite());
        self::assertSame('Changed title', $api->get(null, $event->id)?->title);
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->scenario = new PublicationScenario();
        $this->factory = new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock);
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
    }
}
