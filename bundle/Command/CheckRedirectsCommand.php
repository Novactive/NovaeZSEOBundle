<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Command;

use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use Ibexa\Contracts\Core\Repository\URLAliasService;
use Ibexa\Contracts\Core\Repository\URLWildcardService;
use Ibexa\Contracts\Core\Repository\Values\Content\URLWildcard;
use Novactive\Bundle\eZSEOBundle\Core\URLWildcard\URLWildcardMatcher;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Throwable;

/**
 * @SuppressWarnings(PHPMD.NPathComplexity)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.TooManyMethods)
 */
#[AsCommand(
    name: 'nova_ezseo:redirect:check',
    description: 'Checks that every URL wildcard (redirect) works: 
    matching, shadowing, chains, loops, destination. Local by default, --http for a real HTTP check.'
)]
class CheckRedirectsCommand extends Command
{
    private const OK = 'OK';
    private const SKIPPED = 'SKIPPED';
    private const CHAIN = 'CHAIN';
    private const LOOP = 'LOOP';
    private const WRONG_STATUS = 'WRONG_STATUS';
    private const WRONG_LOCATION = 'WRONG_LOCATION';
    private const BROKEN_DESTINATION = 'BROKEN_DESTINATION';
    private const HTTP_ERROR = 'HTTP_ERROR';
    private const NO_MATCH = 'NO_MATCH';
    private const SHADOWED = 'SHADOWED';

    /** Statuses that do not make the command fail. */
    private const NON_BLOCKING = [self::OK, self::SKIPPED, self::CHAIN];

    public function __construct(
        private URLWildcardService $urlWildcardService,
        private HttpClientInterface $httpClient,
        private URLWildcardMatcher $matcher,
        private URLAliasService $urlAliasService,
        private RouterInterface $router
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'url',
                null,
                InputOption::VALUE_REQUIRED,
                'Explain which wildcards match this full URL (priority order) and exit'
            )
            ->addOption(
                'http',
                null,
                InputOption::VALUE_NONE,
                'Check over real HTTP requests instead of matching locally'
            )
            ->addOption(
                'base-url',
                null,
                InputOption::VALUE_REQUIRED,
                'Site root, e.g. https://www.site.com (required by --http for relative sources)'
            )
            ->addOption(
                'max-hops',
                null,
                InputOption::VALUE_REQUIRED,
                'Max redirects followed per URL',
                '5'
            )
            ->addOption(
                'timeout',
                null,
                InputOption::VALUE_REQUIRED,
                'HTTP timeout in seconds',
                '10'
            )
            ->addOption(
                'concurrency',
                null,
                InputOption::VALUE_REQUIRED,
                'Parallel requests (--http only)',
                '10'
            )
            ->addOption(
                'output',
                'o',
                InputOption::VALUE_REQUIRED,
                'Save all results to this CSV file'
            )
            ->addOption(
                'only-failures',
                null,
                InputOption::VALUE_NONE,
                'Hide OK and SKIPPED rows'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $baseUrl = rtrim((string) $input->getOption('base-url'), '/');
        $http = (bool) $input->getOption('http');
        $maxHops = max(1, (int) $input->getOption('max-hops'));
        $timeout = max(1, (int) $input->getOption('timeout'));
        $concurrency = max(1, (int) $input->getOption('concurrency'));

        $explainUrl = $input->getOption('url');
        if (\is_string($explainUrl) && '' !== $explainUrl) {
            return $this->explain($io, $explainUrl);
        }

        $wildcards = $this->urlWildcardService->loadAll();
        if (0 === \count($wildcards)) {
            $io->success('No redirection to check.');

            return Command::SUCCESS;
        }

        $outputFile = $input->getOption('output');
        $csv = null;
        if (\is_string($outputFile) && '' !== $outputFile) {
            $csv = $this->openCsv($outputFile);
        }

        $results = [];
        $progress = $io->createProgressBar(\count($wildcards));
        $progress->start();

        foreach (array_chunk($wildcards, $concurrency) as $batch) {
            $batchStart = \count($results);
            // Fire the whole batch first: Symfony HttpClient is async, so responses load in parallel.
            $pending = [];
            foreach ($batch as $wildcard) {
                $skip = $this->skipReason($wildcard, $baseUrl, $http);
                if (null !== $skip) {
                    $results[] = $this->result($wildcard, $baseUrl, '-', self::SKIPPED, $skip);
                    continue;
                }
                [$source, $expected, $probed] = $this->probe($wildcard);
                if (!$http) {
                    $results[] = $this->checkLocal($wildcard, $source, $expected, $probed, $baseUrl, $maxHops);
                    continue;
                }
                $url = $this->buildUrl($source, $baseUrl);
                $pending[] = [$wildcard, $url, $expected, $probed, $this->request($url, $timeout)];
            }

            foreach ($pending as [$wildcard, $url, $expected, $probed, $response]) {
                $results[] = $this->check($wildcard, $url, $expected, $probed, $response, $maxHops, $timeout);
            }
            if (null !== $csv) {
                $this->appendCsv($csv, \array_slice($results, $batchStart));
            }
            $progress->advance(\count($batch));
        }
        $progress->finish();
        $io->newLine(2);

        if (null !== $csv) {
            fclose($csv);
            $io->writeln("Report saved to <info>$outputFile</info>");
        }

        $this->render($io, $results, (bool) $input->getOption('only-failures'));

        $failures = array_filter(
            $results,
            static fn (array $result) => !\in_array($result['status'], self::NON_BLOCKING, true)
        );

        return \count($failures) > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    private function explain(SymfonyStyle $io, string $url): int
    {
        [$host, $path, $uri] = $this->splitUrl($url);
        $matches = $this->matcher->matchAll($host, $path, urldecode($uri));
        if (!$matches) {
            $io->warning('No wildcard matches this URL (bundle listener).');
            $this->explainNative($io, $path);

            return Command::SUCCESS;
        }

        $rows = [];
        foreach ($matches as $rank => $m) {
            $rows[] = [
                0 === $rank ? '<info>WINS</info>' : '#'.($rank + 1),
                $m->wildcard->id,
                $m->wildcard->sourceUrl,
                $m->destinationUrl,
                $m->redirect ? 'redirect' : 'forward',
                $m->needle,
            ];
        }
        $io->table(['Rank', 'ID', 'Source', 'Destination', 'Type', 'Matched form'], $rows);
        $this->explainNative($io, $path);

        return Command::SUCCESS;
    }

    /**
     * Ibexa's own wildcard router also runs (url_wildcards.enabled): it only sees the path, never the host.
     */
    private function explainNative(SymfonyStyle $io, string $path): void
    {
        try {
            $result = $this->urlWildcardService->translate($path);
            $io->writeln(sprintf(
                'Ibexa native router (path only): <comment>%s → %s</comment> (%s)',
                $path,
                $result->uri,
                $result->forward ? 'redirect' : 'forward'
            ));
        } catch (NotFoundException) {
            $io->writeln('Ibexa native router (path only): no match');
        }
    }

    private function skipReason(URLWildcard $wildcard, string $baseUrl, bool $http): ?string
    {
        if ($http && '' === $baseUrl && !preg_match('#^https?://#', $wildcard->sourceUrl)) {
            return '--base-url required for relative source';
        }
        // "*" inside the host (e.g. https://*.site.com): no way to guess a resolvable host.
        if (
            preg_match('#^https?://[^/]*\*#', $wildcard->sourceUrl) &&
            !$this->isHostEndWildcard($wildcard->sourceUrl)
        ) {
            return 'Wildcard inside the host, cannot be requested';
        }

        return null;
    }

    /**
     * Wildcards are probed: each "*" is replaced by a sample token, and the {n} placeholders
     * of the destination by the matching token (same substitution as RequestEventListener).
     *
     * @return array{0: string, 1: string, 2: bool} requestable source, expected destination, is probed
     */
    private function probe(URLWildcard $wildcard): array
    {
        $count = substr_count($wildcard->sourceUrl, '*');
        if (0 === $count) {
            return [$wildcard->sourceUrl, $wildcard->destinationUrl, false];
        }

        $prefix = $this->isHostEndWildcard($wildcard->sourceUrl) ? '/' : '';
        $tokens = [];
        $i = 0;
        $source = preg_replace_callback('/\*/', static function () use (&$tokens, &$i, $prefix): string {
            ++$i;

            return $tokens[$i] = (1 === $i ? $prefix : '').'nova-check'.$i;
        }, $wildcard->sourceUrl);
        $expected = preg_replace_callback(
            '/\{(\d+)\}/',
            static fn (array $match): string => $tokens[(int) $match[1]] ?? $match[0],
            $wildcard->destinationUrl
        );

        return [$source, $expected, true];
    }

    /**
     * "*" right after the host (https://host.com*): it stands for the path, so the probe must start with "/".
     */
    private function isHostEndWildcard(string $source): bool
    {
        return 1 === preg_match('#^https?://[^/*]+\*(?:/|$)#', $source);
    }

    /**
     * Same decision as the request listener, taken locally: which wildcard answers, where does it lead.
     */
    private function checkLocal(
        URLWildcard $wildcard,
        string $source,
        string $expected,
        bool $probed,
        string $baseUrl,
        int $maxHops
    ): array {
        $url = $this->buildUrl($source, '' !== $baseUrl ? $baseUrl : 'http://localhost');
        [$host, $path, $uri] = $this->splitUrl($url);

        $match = $this->matcher->match($host, $path, $uri);
        if (null === $match) {
            return $this->result($wildcard, $url, $expected, self::NO_MATCH, 'No wildcard matches this URL');
        }
        $matched = (string) $match->wildcard->id;
        if ($match->wildcard->id !== $wildcard->id) {
            return $this->result(
                $wildcard,
                $url,
                $expected,
                self::SHADOWED,
                "Shadowed by #$matched ({$match->wildcard->sourceUrl} → {$match->wildcard->destinationUrl})",
                $matched
            );
        }
        $normalized = preg_match('#^https?://#', $expected) ? trim($expected, '/') : '/'.trim($expected, '/');
        if ($match->destinationUrl !== $normalized) {
            return $this->result(
                $wildcard,
                $url,
                $expected,
                self::WRONG_LOCATION,
                "Resolves to {$match->destinationUrl}",
                $matched
            );
        }

        $visited = [$host.$uri];
        $chain = ['#'.$matched];
        $current = $match;
        while (true) {
            if ($current->absolute) {
                [$destHost, $destPath, $destUri] = $this->splitUrl($current->destinationUrl);
                if ($destHost !== $host) {
                    return $this->result(
                        $wildcard,
                        $url,
                        $expected,
                        self::OK,
                        'External destination, not verified',
                        $matched
                    );
                }
            } else {
                [, $destPath, $destUri] = $this->splitUrl($host.$current->destinationUrl);
            }

            if (\in_array($host.$destUri, $visited, true)) {
                $chain[] = $current->destinationUrl.' (already visited)';

                return $this->result(
                    $wildcard,
                    $url,
                    $expected,
                    self::LOOP,
                    'Wildcards '.implode(' → ', $chain),
                    $matched
                );
            }
            $visited[] = $host.$destUri;

            $next = $this->matcher->match($host, $destPath, $destUri);
            if (null === $next) {
                break;
            }
            $chain[] = '#'.$next->wildcard->id;
            if (\count($chain) > $maxHops) {
                return $this->result(
                    $wildcard,
                    $url,
                    $expected,
                    self::CHAIN,
                    "More than $maxHops hops: wildcards ".implode(' → ', $chain).' → …',
                    $matched
                );
            }
            $current = $next;
        }

        if (!$current->absolute && !$probed && !$this->destinationExists($destPath)) {
            return $this->result(
                $wildcard,
                $url,
                $expected,
                self::BROKEN_DESTINATION,
                "$destUri matches no URL alias nor route",
                $matched
            );
        }

        if (\count($chain) > 1) {
            return $this->result(
                $wildcard,
                $url,
                $expected,
                self::CHAIN,
                'Wildcards '.implode(' → ', $chain).", final: {$current->destinationUrl}",
                $matched
            );
        }

        return $this->result(
            $wildcard,
            $url,
            $expected,
            self::OK,
            $probed ? 'Wildcard matched, destination not verified (sample value)' : 'Matched, destination exists',
            $matched
        );
    }

    /**
     * @return array{0: string, 1: string, 2: string} scheme+host, path, path with query string
     */
    private function splitUrl(string $url): array
    {
        $parts = parse_url($url) ?: [];
        $host = ($parts['scheme'] ?? 'http').
                '://'.($parts['host'] ?? 'localhost').
                (isset($parts['port']) ? ':'.$parts['port'] : '');
        $path = $parts['path'] ?? '/';

        return [$host, $path, $path.(isset($parts['query']) ? '?'.$parts['query'] : '')];
    }

    private function destinationExists(string $path): bool
    {
        $path = rawurldecode($path);
        if ('/' === $path || '' === $path) {
            return true;
        }
        try {
            $this->urlAliasService->lookup($path);

            return true;
        } catch (NotFoundException|Throwable) {
            try {
                $this->router->match($path);

                return true;
            } catch (Throwable) {
                return false;
            }
        }
    }

    private function buildUrl(string $source, string $baseUrl): string
    {
        if (preg_match('#^https?://#', $source)) {
            return $source;
        }

        return $baseUrl.'/'.ltrim($source, '/');
    }

    private function request(string $url, int $timeout): ResponseInterface
    {
        return $this->httpClient->request('GET', $url, ['max_redirects' => 0, 'timeout' => $timeout]);
    }

    private function check(
        URLWildcard $wildcard,
        string $url,
        string $expected,
        bool $probed,
        ResponseInterface $response,
        int $maxHops,
        int $timeout
    ): array {
        try {
            $status = $response->getStatusCode();
            $location = $response->getHeaders(false)['location'][0] ?? null;
        } catch (TransportExceptionInterface $e) {
            return $this->result(
                $wildcard,
                $url,
                $expected,
                self::HTTP_ERROR,
                $e->getMessage()
            );
        }

        // Internal forward: no HTTP redirect expected.
        if (!$wildcard->forward) {
            return 200 === $status || ($probed && $status < 500)
                ? $this->result(
                    $wildcard,
                    $url,
                    $expected,
                    self::OK,
                    "Forward, HTTP $status"
                )
                : $this->result(
                    $wildcard,
                    $url,
                    $expected,
                    self::WRONG_STATUS,
                    "Forward expected HTTP 200, got $status"
                );
        }

        if (301 !== $status) {
            return $this->result(
                $wildcard,
                $url,
                $expected,
                self::WRONG_STATUS,
                "Expected HTTP 301, got $status"
            );
        }
        if (null === $location) {
            return $this->result(
                $wildcard,
                $url,
                $expected,
                self::WRONG_LOCATION,
                'HTTP 301 without Location header'
            );
        }
        if (!$this->locationMatches($location, $expected)) {
            return $this->result(
                $wildcard,
                $url,
                $expected,
                self::WRONG_LOCATION,
                "Location: $location"
            );
        }

        return $this->followHops(
            $wildcard,
            $url,
            $expected,
            $probed,
            $this->resolve($location, $url),
            $maxHops,
            $timeout
        );
    }

    /**
     * Follows the redirect by hand from the first Location to the final page.
     */
    private function followHops(
        URLWildcard $wildcard,
        string $source,
        string $expected,
        bool $probed,
        string $current,
        int $maxHops,
        int $timeout
    ): array {
        $path = [$source];
        $hops = 1;

        while (true) {
            if (\in_array($current, $path, true)) {
                $path[] = $current;

                return $this->result($wildcard, $source, $expected, self::LOOP, implode(' → ', $path));
            }
            $path[] = $current;

            try {
                $response = $this->request($current, $timeout);
                $status = $response->getStatusCode();
                $location = $response->getHeaders(false)['location'][0] ?? null;
            } catch (TransportExceptionInterface $e) {
                return $this->result($wildcard, $source, $expected, self::HTTP_ERROR, "$current: ".$e->getMessage());
            }

            if ($status >= 300 && $status < 400 && null !== $location) {
                ++$hops;
                if ($hops > $maxHops) {
                    return $this->result(
                        $wildcard,
                        $source,
                        $expected,
                        self::CHAIN,
                        "More than $maxHops hops: ".implode(' → ', $path).' → …'
                    );
                }
                $current = $this->resolve($location, $current);
                continue;
            }

            if (200 !== $status && !$probed) {
                return $this->result(
                    $wildcard,
                    $source,
                    $expected,
                    self::BROKEN_DESTINATION,
                    "$current returned HTTP $status"
                );
            }

            if ($hops > 1) {
                return $this->result($wildcard, $source, $expected, self::CHAIN, implode(' → ', $path));
            }

            return $this->result(
                $wildcard,
                $source,
                $expected,
                self::OK,
                $probed
                    ? "Wildcard, HTTP 301, destination not verified (sample value, HTTP $status)"
                    : 'HTTP 301, destination HTTP 200'
            );
        }
    }

    private function locationMatches(string $location, string $destination): bool
    {
        if (preg_match('#^https?://#', $destination)) {
            return rtrim($location, '/') === rtrim($destination, '/');
        }

        // Relative destination: siteaccess may be prepended (URILexer), host may be added.
        $parts = parse_url($location);
        $locationPath = trim(($parts['path'] ?? '').(isset($parts['query']) ? '?'.$parts['query'] : ''), '/');
        $destinationPath = trim($destination, '/');

        return $locationPath === $destinationPath || str_ends_with($locationPath, '/'.$destinationPath);
    }

    private function resolve(string $location, string $current): string
    {
        if (preg_match('#^https?://#', $location)) {
            return $location;
        }
        $parts = parse_url($current);
        $origin = ($parts['scheme'] ?? 'https').
                  '://'.($parts['host'] ?? '').
                  (isset($parts['port']) ? ':'.$parts['port'] : '');

        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }

        return $origin.rtrim(\dirname($parts['path'] ?? '/'), '/').'/'.$location;
    }

    private function result(
        URLWildcard $wildcard,
        string $url,
        string $expected,
        string $status,
        string $detail,
        string $matched = ''
    ): array {
        return [
            'id' => $wildcard->id,
            'source' => $wildcard->sourceUrl,
            'url' => $url,
            'expected' => $expected,
            'status' => $status,
            'detail' => $detail,
            'matched' => $matched,
        ];
    }

    /**
     * @return resource
     */
    private function openCsv(string $file)
    {
        $handle = fopen($file, 'w');
        if (false === $handle) {
            throw new RuntimeException("Cannot write to $file");
        }
        fputcsv(
            $handle,
            ['ID', 'Source', 'Requested URL', 'Expected', 'Status', 'Matched', 'Detail'],
            ';'
        );

        return $handle;
    }

    /**
     * @param resource $handle
     */
    private function appendCsv($handle, array $results): void
    {
        foreach ($results as $r) {
            fputcsv(
                $handle,
                [$r['id'], $r['source'], $r['url'], $r['expected'], $r['status'], $r['matched'], $r['detail']],
                ';'
            );
        }
        fflush($handle);
    }

    private function render(SymfonyStyle $io, array $results, bool $onlyFailures): void
    {
        $counts = array_count_values(array_column($results, 'status'));

        $rows = [];
        foreach ($results as $r) {
            if ($onlyFailures && \in_array($r['status'], [self::OK, self::SKIPPED], true)) {
                continue;
            }
            $rows[] = [
                $r['id'], $r['source'], $r['expected'], $this->colorize($r['status']), $r['matched'], $r['detail']];
        }
        if ($rows) {
            $io->table(['ID', 'Source', 'Expected', 'Status', 'Matched', 'Detail'], $rows);
        }

        $summary = [];
        foreach ($counts as $status => $count) {
            $summary[] = "$status: $count";
        }
        $errors = array_sum(array_diff_key($counts, array_flip(self::NON_BLOCKING)));

        if ($errors > 0) {
            $io->error(sprintf('%d redirection(s) failing. %s', $errors, implode(', ', $summary)));
        } else {
            $io->success('All redirections are working. '.implode(', ', $summary));
        }
    }

    private function colorize(string $status): string
    {
        return match (true) {
            self::OK === $status => "<info>$status</info>",
            \in_array($status, [self::SKIPPED, self::CHAIN], true) => "<comment>$status</comment>",
            default => "<error>$status</error>",
        };
    }
}
