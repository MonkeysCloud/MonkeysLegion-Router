<?php
declare(strict_types=1);

namespace MonkeysLegion\Router;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** @internal Request-local selection for routes that share a URI. */
final class ApiVersionSelector
{
    public const string META = '_api_version';
    public const string QUERY = 'api_version';

    /** @var array<string|int, int>|null */
    private ?array $acceptRanks = null;
    private bool $queryParsed = false;
    private ?string $queryVersion = null;
    private bool $varyAccept = false;

    public function __construct(private readonly ServerRequestInterface $request) {}

    /** An explicit match outranks a route without a request selector. */
    public function rank(RouteDefinition $route): int
    {
        $version = $route->meta[self::META] ?? null;
        return match ($version['strategy'] ?? null) {
            'header' => $this->headerRank($version['version']),
            'query' => $this->queryVersion() === $version['version'] ? 1 : -1,
            default => PHP_INT_MAX,
        };
    }

    public function decorate(ResponseInterface $response): ResponseInterface
    {
        if (!$this->varyAccept) {
            return $response;
        }
        $vary = array_map(static fn (string $value): string => strtolower(trim($value)), explode(',', $response->getHeaderLine('Vary')));
        return in_array('accept', $vary, true) || in_array('*', $vary, true)
            ? $response : $response->withAddedHeader('Vary', 'Accept');
    }

    public static function valid(string $version): bool
    {
        return strlen($version) <= 32 && preg_match('/\Av?[0-9]+(?:\.[0-9]+)*\z/', $version) === 1;
    }

    private function headerRank(string $version): int
    {
        $this->varyAccept = true;
        // An explicit query selector takes precedence over Accept.
        if ($this->queryVersion() !== null) {
            return -1;
        }
        $this->acceptRanks ??= self::acceptRanks($this->request->getHeaderLine('Accept'));
        return $this->acceptRanks[$version] ?? -1;
    }

    private function queryVersion(): ?string
    {
        if ($this->queryParsed) {
            return $this->queryVersion;
        }
        $this->queryParsed = true;
        // Read the URI so repeated keys cannot be silently flattened by PHP.
        foreach (explode('&', $this->request->getUri()->getQuery()) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $key = urldecode($key);
            if ($key !== self::QUERY && !str_starts_with($key, self::QUERY . '[')) {
                continue;
            }
            $value = urldecode($value);
            if ($key !== self::QUERY || $this->queryVersion !== null || !self::valid($value)) {
                return $this->queryVersion = ''; // Present, but invalid; cannot select a variant.
            }
            $this->queryVersion = $value;
        }
        return $this->queryVersion;
    }

    /** @return array<string|int, int> */
    private static function acceptRanks(string $header): array
    {
        if (strlen($header) > 8192 || $header === '') {
            return [];
        }
        $preferences = [];
        foreach (self::split($header, ',') as $range) {
            $parts = self::split($range, ';');
            $type = strtolower(trim(array_shift($parts) ?? ''));
            if (!preg_match('@\Aapplication/(?:json|vnd\.[a-z0-9!#$%&\x27*+.^_`|~-]+\+json)\z@D', $type)) {
                continue;
            }
            $version = null;
            $quality = null;
            foreach ($parts as $part) {
                [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
                $key = strtolower(trim($key));
                $value = trim($value);
                if ($key === 'version') {
                    if ($version !== null || $quality !== null) {
                        continue 2;
                    }
                    if (str_starts_with($value, '"') && str_ends_with($value, '"')) {
                        $value = substr($value, 1, -1);
                    }
                    if (!self::valid($value)) {
                        continue 2;
                    }
                    $version = $value;
                } elseif ($key === 'q') {
                    if ($quality !== null || !preg_match('/\A(?:0(?:\.\d{0,3})?|1(?:\.0{0,3})?)\z/D', $value)) {
                        continue 2;
                    }
                    $quality = (float) $value;
                }
            }
            $quality ??= 1.0;
            if ($version !== null && $quality > 0 && $quality > ($preferences[$version] ?? 0)) {
                // Reinsert on improvement so equal qualities retain the order of their winning ranges.
                unset($preferences[$version]);
                $preferences[$version] = $quality;
            }
        }
        arsort($preferences, SORT_NUMERIC);
        $ranks = [];
        foreach (array_keys($preferences) as $index => $version) {
            $ranks[$version] = $index + 2;
        }
        return $ranks;
    }

    /** @return list<string> */
    private static function split(string $value, string $delimiter): array
    {
        // Split only outside quoted parameters; reject malformed quoted strings.
        $parts = [];
        $start = 0;
        $quoted = false;
        for ($i = 0, $length = strlen($value); $i < $length; ++$i) {
            if ($quoted && $value[$i] === '\\') {
                ++$i;
            } elseif ($value[$i] === '"') {
                $quoted = !$quoted;
            } elseif (!$quoted && $value[$i] === $delimiter) {
                $parts[] = substr($value, $start, $i - $start);
                $start = $i + 1;
            }
        }
        if ($quoted) {
            return [];
        }
        $parts[] = substr($value, $start);
        return $parts;
    }
}
