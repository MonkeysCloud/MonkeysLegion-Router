<?php
declare(strict_types=1);

namespace MonkeysLegion\Router;

/** @internal Reject-only index for a deliberately small subset of route regexes. */
final class DynamicRouteIndex
{
    private const CHUNK_SIZE = 16;
    private const MAX_REGEX_BYTES = 256;

    // Prove eligibility from the actual regex, not the template or constraint metadata.
    // No flags, arbitrary escapes, nested groups, optional segments or backreferences.
    private const ELIGIBLE = <<<'REGEX'
        ~\A [#]\^ (?<prefix>/[a-zA-Z0-9_-]+) /
        (?: [a-zA-Z0-9_/-]++ | \\\.
          | \(\?P<[a-zA-Z_][a-zA-Z0-9_]{0,31}>
            (?: \[\^/\] | \\d | \[0-9\] | \[a-zA-Z\] | \[a-zA-Z0-9\] ) \+ \)
        )*
        \$[#] \z~x
        REGEX;
    private const CAPTURE = '~\(\?P<([a-zA-Z_][a-zA-Z0-9_]*)>~';

    /** @var array<string, list<array{int, ?string, list<RouteDefinition>}>> */
    private readonly array $buckets;

    /** @var array<int, RouteDefinition> Original positions of unindexed routes. */
    private readonly array $fallback;

    /** @param list<RouteDefinition> $routes */
    public function __construct(array $routes)
    {
        $buckets = $pending = $fallback = [];
        $position = 0;
        foreach ($routes as $route) {
            $regex = $route->regex;
            if (strlen($regex) <= self::MAX_REGEX_BYTES && preg_match(self::ELIGIBLE, $regex, $parts) === 1) {
                preg_match_all(self::CAPTURE, $regex, $captures);
                // Duplicate names would be invalid in the original. Keep its original
                // evaluation (including warnings) rather than validating a rewritten form.
                if (count($captures[1]) === count(array_unique($captures[1]))) {
                    $prefix = $parts['prefix'];
                    $body = substr($regex, 2 + strlen($prefix) + 1, -2);
                    $pending[$prefix][] = [$position++, $route, preg_replace(self::CAPTURE, '(?:', $body)];
                    if (count($pending[$prefix]) === self::CHUNK_SIZE) {
                        self::flush($buckets, $prefix, $pending[$prefix]);
                        unset($pending[$prefix]);
                    }
                    continue;
                }
            }

            // No chunk can straddle a fallback route in the original order.
            foreach ($pending as $prefix => $chunk) {
                self::flush($buckets, $prefix, $chunk);
            }
            $pending = [];
            $fallback[$position++] = $route;
        }
        foreach ($pending as $prefix => $chunk) {
            self::flush($buckets, $prefix, $chunk);
        }

        $this->buckets = $buckets;
        $this->fallback = $fallback;
    }

    /** @return \Generator<int, array{RouteDefinition, array}> */
    public function matching(string $path): \Generator
    {
        $end = ($path[0] ?? '') === '/' ? strpos($path, '/', 1) : false;
        $chunks = $end !== false ? ($this->buckets[substr($path, 0, $end)] ?? []) : [];
        if ($chunks === []) {
            yield from self::matchRoutes($this->fallback, $path);
            return;
        }
        $index = 0;

        // Merge the selected bucket with unindexed routes without changing evaluation order.
        foreach ($this->fallback as $position => $route) {
            while (isset($chunks[$index]) && $chunks[$index][0] < $position) {
                yield from self::matchChunk($chunks[$index++], $path);
            }
            if (preg_match($route->regex, $path, $matches) === 1) {
                yield [$route, $matches];
            }
        }
        while (isset($chunks[$index])) {
            yield from self::matchChunk($chunks[$index++], $path);
        }
    }

    /**
     * @param array{int, ?string, list<RouteDefinition>} $chunk
     * @return \Generator<int, array{RouteDefinition, array}>
     */
    private static function matchChunk(array $chunk, string $path): \Generator
    {
        [, $gate, $routes] = $chunk;
        // A hit still uses the original regexes for captures and overlapping matches.
        // A PCRE error is not a miss: evaluate the originals in that case too.
        if ($gate !== null && preg_match($gate, $path) === 0) {
            return;
        }
        yield from self::matchRoutes($routes, $path);
    }

    /**
     * @param array<int, RouteDefinition> $routes
     * @return \Generator<int, array{RouteDefinition, array}>
     */
    private static function matchRoutes(array $routes, string $path): \Generator
    {
        foreach ($routes as $route) {
            if (preg_match($route->regex, $path, $matches) === 1) {
                yield [$route, $matches];
            }
        }
    }

    private static function flush(array &$buckets, string $prefix, array $chunk): void
    {
        $buckets[$prefix][] = [
            $chunk[0][0],
            count($chunk) === 1 ? null : '#^' . $prefix . '/(?:' . implode('|', array_column($chunk, 2)) . ')$#',
            array_column($chunk, 1),
        ];
    }
}
