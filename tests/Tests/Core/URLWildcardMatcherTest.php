<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Core;

use Ibexa\Contracts\Core\Repository\URLWildcardService;
use Ibexa\Contracts\Core\Repository\Values\Content\URLWildcard;
use Ibexa\Contracts\Core\Repository\Values\Content\URLWildcard\SearchResult;
use Novactive\Bundle\eZSEOBundle\Core\URLWildcard\URLWildcardMatcher;
use PHPUnit\Framework\TestCase;

class URLWildcardMatcherTest extends TestCase
{
    private function matcher(array $wildcards): URLWildcardMatcher
    {
        $service = $this->createMock(URLWildcardService::class);
        $service->method('findUrlWildcards')->willReturn(new SearchResult(['items' => $wildcards]));

        return new URLWildcardMatcher($service);
    }

    private function wildcard(int $id, string $source, string $destination, bool $forward = true): URLWildcard
    {
        return new URLWildcard(
            ['id' => $id, 'sourceUrl' => $source, 'destinationUrl' => $destination, 'forward' => $forward]
        );
    }

    public function testExactMatchWinsOverWildcard(): void
    {
        $matcher = $this->matcher([
            $this->wildcard(1, '/old/*', '/new/{1}'),
            $this->wildcard(2, '/old/page', '/special'),
        ]);

        $match = $matcher->match('https://site.com', '/old/page', '/old/page');

        self::assertSame(2, $match->wildcard->id);
        self::assertSame('/special', $match->destinationUrl);
    }

    public function testPlaceholdersAreSubstituted(): void
    {
        $matcher = $this->matcher([$this->wildcard(1, '/old/*/x/*', 'new/{2}/{1}')]);

        $match = $matcher->match('https://site.com', '/old/a/x/b', '/old/a/x/b');

        self::assertSame('/new/b/a', $match->destinationUrl);
        self::assertFalse($match->absolute);
        self::assertTrue($match->redirect);
    }

    public function testAbsoluteDestination(): void
    {
        $matcher = $this->matcher([$this->wildcard(1, '/a', 'https://other.com/b/', false)]);

        $match = $matcher->match('https://site.com', '/a', '/a');

        self::assertSame('https://other.com/b', $match->destinationUrl);
        self::assertTrue($match->absolute);
        self::assertFalse($match->redirect);
    }

    public function testHostEndWildcardMatchesFullUrl(): void
    {
        $matcher = $this->matcher([$this->wildcard(1, 'https://site.com*', '/home{1}')]);

        $match = $matcher->match('https://site.com', '/nova-check1', '/nova-check1');

        self::assertSame(1, $match->wildcard->id);
        self::assertSame('/home/nova-check1', $match->destinationUrl);
    }

    public function testNoMatch(): void
    {
        $matcher = $this->matcher([$this->wildcard(1, '/old/*', '/new/{1}')]);

        self::assertNull($matcher->match('https://site.com', '/other', '/other'));
    }

    public function testExactPathBeatsHostWildcard(): void
    {
        $matcher = $this->matcher([
            $this->wildcard(1, 'https://www.old.fr*', 'https://www.new.fr'),
            $this->wildcard(2, '/article/page', '/vos-besoins/page'),
        ]);

        $match = $matcher->match('https://www.old.fr', '/article/page', '/article/page');

        self::assertSame(2, $match->wildcard->id);
    }

    public function testHostQualifiedExactBeatsGenericExact(): void
    {
        $matcher = $this->matcher([
            $this->wildcard(1, '/a', '/generic'),
            $this->wildcard(2, 'https://www.old.fr/a', '/specific'),
        ]);

        $match = $matcher->match('https://www.old.fr', '/a', '/a');

        self::assertSame(2, $match->wildcard->id);
    }
}
