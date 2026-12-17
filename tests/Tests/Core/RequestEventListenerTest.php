<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Core;

use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Novactive\Bundle\eZSEOBundle\Core\URLWildcard\URLWildcardMatcher;
use Novactive\Bundle\eZSEOBundle\Listener\RequestEventListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\RouterInterface;

class RequestEventListenerTest extends TestCase
{
    private function dispatch(?string $accept, int $expectedLookups): void
    {
        $matcher = $this->createMock(URLWildcardMatcher::class);
        $matcher->expects(self::exactly($expectedLookups))->method('matchRequest')->willReturn(null);

        $listener = new RequestEventListener(
            $matcher,
            $this->createStub(ConfigResolverInterface::class),
            $this->createStub(RouterInterface::class),
            'site'
        );
        $server = null === $accept ? [] : ['HTTP_ACCEPT' => $accept];
        $request = Request::create('https://www.site.fr/article/x', 'GET', [], [], [], $server);

        $listener->onKernelRequest(
            new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST)
        );
    }

    #[DataProvider('pageRequests')]
    public function testPageRequestsAreMatched(?string $accept): void
    {
        $this->dispatch($accept, 1);
    }

    public static function pageRequests(): iterable
    {
        yield 'no header' => [null];
        yield 'browser' => ['text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'];
        yield 'curl or crawler' => ['*/*'];
    }

    #[DataProvider('subRequests')]
    public function testNonPageRequestsAreIgnored(string $accept): void
    {
        $this->dispatch($accept, 0);
    }

    public static function subRequests(): iterable
    {
        yield 'user context hash' => ['application/vnd.fos.user-context-hash'];
        yield 'json' => ['application/json'];
    }
}
