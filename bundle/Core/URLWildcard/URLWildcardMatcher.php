<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\URLWildcard;

use Ibexa\Contracts\Core\Repository\URLWildcardService;
use Ibexa\Contracts\Core\Repository\Values\Content\URLWildcard;
use Ibexa\Contracts\Core\Repository\Values\Content\URLWildcard\Query\Criterion\LogicalOr;
use Ibexa\Contracts\Core\Repository\Values\Content\URLWildcard\Query\Criterion\SourceUrl;
use Ibexa\Contracts\Core\Repository\Values\Content\URLWildcard\URLWildcardQuery;
use Novactive\Bundle\eZSEOBundle\Core\Repository\Values\Content\URLWildcard\Query\Criterion\ExactSourceUrl;
use Symfony\Component\HttpFoundation\Request;

/**
 * Finds the URL wildcard (redirect) a request would trigger, without sending any HTTP request.
 * Shared by the request listener and the redirect check command.
 */
class URLWildcardMatcher
{
    private const PLACEHOLDERS_REGEXP = '(\{(\d+)\})';

    public function __construct(
        private URLWildcardService $wildcardService,
        private int $limit = 1000
    ) {
    }

    public function matchRequest(Request $request): ?MatchedRedirect
    {
        return $this->match(
            $request->getSchemeAndHttpHost(),
            $request->getPathInfo(),
            urldecode($request->getRequestUri())
        );
    }

    /**
     * @param string $schemeAndHost e.g. https://www.site.com
     * @param string $pathInfo      e.g. /old/page
     * @param string $requestUri    path + query string, decoded
     */
    public function match(string $schemeAndHost, string $pathInfo, string $requestUri): ?MatchedRedirect
    {
        return $this->matchAll($schemeAndHost, $pathInfo, $requestUri)[0] ?? null;
    }

    /**
     * Every wildcard matching the request, in priority order: the first one is the one that wins.
     *
     * @return MatchedRedirect[]
     */
    public function matchAll(string $schemeAndHost, string $pathInfo, string $requestUri): array
    {
        $requestedPath = $pathInfo;
        $requestedPathFull = $schemeAndHost.$requestedPath;
        $requestUriFull = $schemeAndHost.$requestUri;

        $criteria = [
            new SourceUrl('*'),
            new ExactSourceUrl($requestUriFull),
            new ExactSourceUrl($requestUri),
            new ExactSourceUrl($requestedPathFull),
            new ExactSourceUrl($requestedPath),
        ];
        if (!empty(trim($requestUri, '/ '))) {
            $criteria[] = new ExactSourceUrl(trim($requestUri, '/ '));
        }
        if (!empty(trim($requestedPath, '/ '))) {
            $criteria[] = new ExactSourceUrl(trim($requestedPath, '/ '));
        }

        $query = new URLWildcardQuery();
        $query->filter = new LogicalOr($criteria);
        $query->limit = $this->limit;

        $urlWildcards = $this->wildcardService->findUrlWildcards($query)->items;

        // Most specific wildcard first: exact sources, then host-qualified ones, then the earliest "*".
        usort($urlWildcards, static function (URLWildcard $urlA, URLWildcard $urlB) {
            return self::priority($urlA) <=> self::priority($urlB);
        });

        // Wildcard first, needles second: a specific wildcard must win whatever request form it matches.
        $needles = [$requestUriFull, $requestUri, $requestedPathFull, $requestedPath];
        $matches = [];
        foreach ($urlWildcards as $urlWildcard) {
            foreach ($needles as $needle) {
                $destination = $this->matchWildcard($needle, $urlWildcard);
                if (null !== $destination) {
                    $matches[] = $this->buildMatch($urlWildcard, $destination, $needle);
                    break;
                }
            }
        }

        return $matches;
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private static function priority(URLWildcard $wildcard): array
    {
        $star = strpos($wildcard->sourceUrl, '*');

        return [
            false === $star ? 0 : 1,
            preg_match('#^https?://#', $wildcard->sourceUrl) ? 0 : 1,
            false === $star ? 0 : $star,
        ];
    }

    private function buildMatch(URLWildcard $wildcard, string $destination, string $needle): MatchedRedirect
    {
        $absolute = str_starts_with($destination, 'http://') || str_starts_with($destination, 'https://');
        $destinationUrl = $absolute ? trim($destination, '/') : '/'.trim($destination, '/');

        // In URLAlias terms, "forward" means "redirect".
        return new MatchedRedirect($wildcard, $destinationUrl, $absolute, $wildcard->forward, $needle);
    }

    /**
     * Returns the destination (placeholders substituted) when the wildcard matches the url, null otherwise.
     */
    private function matchWildcard(string $url, URLWildcard $wildcard): ?string
    {
        if (preg_match($this->compile($wildcard->sourceUrl), $url, $match)) {
            return $this->substitute($wildcard->destinationUrl, $match);
        }

        return null;
    }

    private function compile(string $sourceUrl): string
    {
        return '(^'.str_replace('\\*', '(.*)', preg_quote($sourceUrl)).'$)U';
    }

    private function substitute(string $destinationUrl, array $values): string
    {
        preg_match_all(self::PLACEHOLDERS_REGEXP, $destinationUrl, $matches);

        foreach ($matches[1] as $match) {
            $destinationUrl = str_replace("{{$match}}", $values[$match], $destinationUrl);
        }

        return $destinationUrl;
    }
}
