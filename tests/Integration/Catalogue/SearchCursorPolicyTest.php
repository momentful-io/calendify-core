<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Catalogue;

use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Native convenience continuation is independent of strict temporal pagination and source verification. */
final class SearchCursorPolicyTest extends TestCase
{
    private PublicationScenario $s;

    /** @return iterable<string,array{PaginationPolicy}> */
    public static function policies(): iterable
    {
        yield 'live' => [PaginationPolicy::LiveKeyset];
        yield 'strict' => [PaginationPolicy::StrictRestart];
    }

    #[DataProvider('policies')]
    public function testVisibleEditsAllowNativeContinuationUnderEitherTemporalPolicy(PaginationPolicy $policy): void
    {
        $connection = SyntheticDatabase::withReadPolicy($this->s->connection, new ReadPolicy(pagination: $policy));
        try {
            $reader = (new CoreServices($connection, $this->s->accounts->clock))->catalogueReader(
                str_repeat('search-policy-', 4),
            );
            $all = $reader->read(null, new CatalogueQuery('Invented', kind: 'content', pageSize: 100));
            self::assertCount(3, $all->items);
            $first = $reader->read(null, new CatalogueQuery('Invented', kind: 'content', pageSize: 1));
            self::assertNotNull($first->nextCursor);
            $frontier = $connection->fetchAssociative(
                "SELECT p.public_uuid,MAX(MATCH(d.title,d.summary,d.body) AGAINST('Invented*' IN BOOLEAN MODE)) score
                FROM publication_search_document d JOIN publication p ON p.id=d.publication_id WHERE p.public_uuid=? GROUP BY p.public_uuid",
                [$first->items[0]->id->bytes()],
                [ParameterType::BINARY],
            );
            self::assertIsArray($frontier);
            $changed = $all->items[1]->id;
            (new CoreServices($this->s->connection, $this->s->accounts->clock))->resources()->entries->update(
                $this->s->owner,
                $changed,
                $this->s->version($changed),
                EntryPatch::in('en')->withTitle('Invented revised title'),
            );
            $next = $reader->read(
                null,
                new CatalogueQuery('Invented', kind: 'content', pageSize: 1, cursor: $first->nextCursor),
            );
            // Native corpus statistics can move even unedited matches across a live rank frontier.
            // Independently select the small quiet fixture after the old native score/UUID frontier.
            $current = $connection->fetchAllAssociative(
                "SELECT p.public_uuid,MAX(MATCH(d.title,d.summary,d.body) AGAINST('Invented*' IN BOOLEAN MODE)) score
                FROM publication_search_document d JOIN publication p ON p.id=d.publication_id WHERE p.visibility='public'
                GROUP BY p.public_uuid HAVING score>0 ORDER BY score DESC,p.public_uuid ASC",
            );
            $expected = array_values(array_filter($current, static fn(array $row): bool
                => (float) $row['score'] < (float) $frontier['score']
                || ((float) $row['score'] === (float) $frontier['score']
                    && strcmp(
                        (string) $row['public_uuid'],
                        (string) $frontier['public_uuid'],
                    ) > 0)));
            $found = [];
            do {
                foreach ($next->items as $item) {
                    $found[] = $item->id->bytes();
                }
                $cursor = $next->nextCursor;
                if (null !== $cursor) {
                    $next = $reader->read(
                        null,
                        new CatalogueQuery('Invented', kind: 'content', pageSize: 1, cursor: $cursor),
                    );
                }
            } while (null !== $cursor);
            self::assertSame(array_column($expected, 'public_uuid'), $found);
            self::assertTrue($next->totalIsLowerBound);
            $fresh = $reader->read(null, new CatalogueQuery('Invented', kind: 'content', pageSize: 100));
            $changedItems = array_values(
                array_filter($fresh->items, static fn($item): bool => (string) $item->id === (string) $changed),
            );
            self::assertCount(1, $changedItems);
            self::assertSame('Invented revised title', $changedItems[0]->title);
        } finally {
            $connection->close();
        }
    }

    #[DataProvider('policies')]
    public function testCurrentPermissionsAreAppliedBeforeContinuationOutput(PaginationPolicy $policy): void
    {
        $connection = SyntheticDatabase::withReadPolicy($this->s->connection, new ReadPolicy(pagination: $policy));
        try {
            $reader = (new CoreServices($connection, $this->s->accounts->clock))->catalogueReader(
                str_repeat('search-policy-', 4),
            );
            $all = $reader->read(null, new CatalogueQuery('Invented', kind: 'content', pageSize: 100));
            $first = $reader->read(null, new CatalogueQuery('Invented', kind: 'content', pageSize: 1));
            $hidden = $all->items[1]->id;
            (new CoreServices($this->s->connection, $this->s->accounts->clock))->resources()->entries->update(
                $this->s->owner,
                $hidden,
                $this->s->version($hidden),
                EntryPatch::in('en')->withVisibility('private'),
            );
            $next = $reader->read(
                null,
                new CatalogueQuery('Invented', kind: 'content', pageSize: 1, cursor: $first->nextCursor),
            );
            self::assertSame((string) $all->items[2]->id, (string) $next->items[0]->id);
            self::assertGreaterThanOrEqual(\count($next->items), $next->total);
            self::assertTrue($next->totalIsLowerBound);
        } finally {
            $connection->close();
        }
    }

    public function testQueryAndActorRemainBoundWhileTemporalPaginationPolicyDoesNotFreezeSearch(): void
    {
        $key = str_repeat('search-policy-', 4);
        $live = (new CoreServices($this->s->connection, $this->s->accounts->clock))->catalogueReader($key);
        $first = $live->read(null, new CatalogueQuery('Invented', kind: 'content', pageSize: 1));
        self::assertNotNull($first->nextCursor);
        $connection = SyntheticDatabase::withReadPolicy(
            $this->s->connection,
            new ReadPolicy(pagination: PaginationPolicy::StrictRestart),
        );
        $strict = (new CoreServices($connection, $this->s->accounts->clock))->catalogueReader($key);
        try {
            foreach (
                [
                    fn() => $live->read(
                        null,
                        new CatalogueQuery('Different', kind: 'content', pageSize: 1, cursor: $first->nextCursor),
                    ),
                    fn() => $live->read(
                        $this->s->owner,
                        new CatalogueQuery('Invented', kind: 'content', pageSize: 1, cursor: $first->nextCursor),
                    ),
                ] as $operation
            ) {
                try {
                    $operation();
                    self::fail('A keyset cannot change its query or actor.');
                } catch (DomainException $failure) {
                    self::assertSame('cursor.context_changed', $failure->getMessage());
                }
            }
            $next = $strict->read(
                null,
                new CatalogueQuery('Invented', kind: 'content', pageSize: 1, cursor: $first->nextCursor),
            );
            self::assertLessThanOrEqual(1, \count($next->items));
            self::assertTrue($next->totalIsLowerBound);
        } finally {
            $connection->close();
        }
    }

    protected function setUp(): void
    {
        $this->s = new PublicationScenario();
        foreach (['one', 'two', 'three'] as $slug) {
            $this->s->event($slug);
        }
    }

    protected function tearDown(): void
    {
        $this->s->connection->close();
    }
}
