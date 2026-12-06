<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Catalogue;

use Calendify\Core\Integration\Http\CatalogueQueryInput;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class CataloguePaginationInputTest extends TestCase
{
    public function testPageIsOptionalAndSurvivesCanonicalResourceBinding(): void
    {
        self::assertNull(CatalogueQueryInput::from(Request::create('/'))->page);
        $query = CatalogueQueryInput::from(Request::create('/?page=3&limit=20'));
        self::assertSame(3, $query->page);
        self::assertSame(3, $query->forKind('content')->page);
        self::assertSame(20, $query->pageSize);
        self::assertNull($query->cursor);
    }

    public function testMalformedOrAmbiguousPageSelectionsAreRejectedAtTheInputBoundary(): void
    {
        foreach (['page=0', 'page=-1', 'page=1.0', 'page=01', 'page=1000001', 'page=1&cursor=x'] as $query) {
            try {
                CatalogueQueryInput::from(Request::create('/?' . $query));
                self::fail('Expected invalid page selection: ' . $query);
            } catch (InvalidArgumentException $failure) {
                self::assertSame('catalogue.invalid_page', $failure->getMessage());
            }
        }
    }
}
