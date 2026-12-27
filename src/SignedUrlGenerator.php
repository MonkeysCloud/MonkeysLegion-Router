<?php
declare(strict_types=1);

namespace MonkeysLegion\Router;

use InvalidArgumentException;
use LogicException;
use MonkeysLegion\Router\SignedUrl\SingleUseTokenStoreInterface;
use RuntimeException;

/**
 * MonkeysLegion Framework — Router Package
 *
 * Generate and validate signed (tamper-proof) URLs.
 *
 * Usage:
 *   $url = $signed->generate('verify-email', ['id' => 42], expiration: 3600);
 *   $isValid = $signed->validate($url);
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
final class SignedUrlGenerator
{
    private const SINGLE_USE_DOMAIN = "monkeyslegion.router.single-use.v1\0";
    private const NONCE_PARAMETER = '_ml_single_use';

    public function __construct(
        private readonly UrlGenerator $urlGenerator,
        private readonly string       $secret,
        private readonly ?SingleUseTokenStoreInterface $singleUseStore = null,
    ) {
        if (strlen($secret) < 16) {
            throw new InvalidArgumentException('Secret must be at least 16 characters.');
        }
    }

    /**
     * Generate a signed URL for a named route.
     *
     * @param string              $routeName  Named route identifier.
     * @param array<string,mixed> $parameters Route parameters.
     * @param int|null            $expiration TTL in seconds (null = never expires).
     * @param string              $baseUrl    Optional base URL for absolute URLs.
     */
    public function generate(
        string $routeName,
        array  $parameters = [],
        ?int   $expiration = null,
        string $baseUrl = '',
    ): string {
        $query = [];

        if ($expiration !== null) {
            $query['expires'] = (string) (time() + $expiration);
        }

        $url = $this->generateRouteUrl($routeName, $parameters, $baseUrl);

        if ($query !== []) {
            $separator = str_contains($url, '?') ? '&' : '?';
            $url .= $separator . http_build_query($query);
        }

        // Compute HMAC signature
        $signature = hash_hmac('sha256', $url, $this->secret);
        $url .= (str_contains($url, '?') ? '&' : '?') . 'signature=' . $signature;

        return $url;
    }

    /**
     * Generate a temporary signed route (convenience shorthand).
     */
    public function temporarySignedRoute(
        string $routeName,
        int    $expiresInSeconds,
        array  $parameters = [],
        string $baseUrl = '',
    ): string {
        return $this->generate($routeName, $parameters, $expiresInSeconds, $baseUrl);
    }

    /**
     * Issue a single-use URL with a positive TTL in seconds. No URL is returned
     * unless its token has been registered in the configured store.
     *
     * @param array<string,mixed> $parameters Route and query parameters.
     */
    public function generateSingleUse(
        string $routeName,
        int $expiresInSeconds,
        array $parameters = [],
        string $baseUrl = '',
    ): string {
        $now = time();
        if ($expiresInSeconds <= 0 || $expiresInSeconds > PHP_INT_MAX - $now) {
            throw new InvalidArgumentException('Single-use URLs require a positive, representable expiration.');
        }
        if ($this->singleUseStore === null) {
            throw new LogicException('Single-use URLs require an atomic token store.');
        }

        $url = $this->generateRouteUrl($routeName, $parameters, $baseUrl);
        $parts = parse_url($url);
        if ($parts === false || isset($parts['fragment'])) {
            throw new InvalidArgumentException('Single-use URLs must be valid URLs without fragments.');
        }
        foreach (preg_split('/[&;]/', $parts['query'] ?? '') ?: [] as $field) {
            // Account for URL encoding, bracket notation and PHP query key normalization.
            $name = urldecode(explode('=', $field, 2)[0]);
            $name = explode("\0", explode('[', ltrim($name, ' '), 2)[0], 2)[0];
            $name = str_replace([' ', '.'], '_', $name);
            if (in_array($name, ['expires', self::NONCE_PARAMETER, 'signature'], true)) {
                throw new InvalidArgumentException('Single-use URL query contains a reserved signing parameter.');
            }
        }

        $expiresAt = $now + $expiresInSeconds;
        $nonce = bin2hex(random_bytes(16));
        $url .= (isset($parts['query']) ? '&' : '?')
            . 'expires=' . $expiresAt . '&' . self::NONCE_PARAMETER . '=' . $nonce;
        $signature = $this->singleUseSignature($url);

        if (!$this->singleUseStore->register(hash('sha256', $signature), $expiresAt)) {
            throw new RuntimeException('Could not register the single-use URL token.');
        }

        return $url . '&signature=' . $signature;
    }

    /**
     * Verify and atomically redeem a single-use URL. Pass the original URL,
     * including its query order and, if signed, its scheme and authority.
     * Only call at redemption, after checking that the URL targets the intended
     * action and passes any other application checks. A successful claim is not
     * rolled back if the caller's subsequent action fails.
     * Returns false if the store is missing, unavailable, or cannot claim the token.
     */
    public function consumeSingleUse(string $url): bool
    {
        if ($this->singleUseStore === null) {
            return false;
        }

        $parts = parse_url($url);
        if ($parts === false || isset($parts['fragment']) || !isset($parts['query'])) {
            return false;
        }
        if (preg_match(
            '/(?:^|&)expires=([1-9][0-9]*)&' . self::NONCE_PARAMETER . '=[a-f0-9]{32}&signature=([a-f0-9]{64})\z/',
            $parts['query'],
            $matches,
        ) !== 1) {
            return false;
        }

        [, $expires, $signature] = $matches;
        $expiresAt = (int) $expires;
        if ((string) $expiresAt !== $expires || $expiresAt <= time()) {
            return false;
        }
        $unsignedUrl = substr($url, 0, -strlen('&signature=' . $signature));
        if (!hash_equals($this->singleUseSignature($unsignedUrl), $signature)) {
            return false;
        }

        try {
            return $this->singleUseStore->consume(hash('sha256', $signature), $expiresAt);
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * Inspect an ordinary signed URL. Single-use URLs are deliberately signed
     * in a separate domain and must be authorized through consumeSingleUse().
     * This method never reads or modifies the token store.
     */
    public function validate(string $url): bool
    {
        $parts = parse_url($url);
        if ($parts === false) {
            return false;
        }

        $query = [];
        parse_str($parts['query'] ?? '', $query);

        if (!is_string($query['signature'] ?? null)) {
            return false;
        }

        $signature = $query['signature'];
        unset($query['signature']);

        // Check expiration
        if (isset($query['expires']) && (int) $query['expires'] < time()) {
            return false;
        }

        // Reconstruct URL without signature
        $baseUrl = ($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '');
        if (isset($parts['port'])) {
            $baseUrl .= ':' . $parts['port'];
        }
        $baseUrl .= ($parts['path'] ?? '');
        if ($query !== []) {
            $baseUrl .= '?' . http_build_query($query);
        }

        // Strip scheme://host if not present in original
        if (!isset($parts['scheme'])) {
            $baseUrl = $parts['path'] ?? '';
            if ($query !== []) {
                $baseUrl .= '?' . http_build_query($query);
            }
        }

        $expected = hash_hmac('sha256', $baseUrl, $this->secret);

        return hash_equals($expected, $signature);
    }

    private function generateRouteUrl(string $routeName, array $parameters, string $baseUrl): string
    {
        if ($baseUrl === '') {
            return $this->urlGenerator->generate($routeName, $parameters);
        }

        $previousBase = $this->urlGenerator->baseUrl;
        $this->urlGenerator->baseUrl = $baseUrl;
        try {
            return $this->urlGenerator->generate($routeName, $parameters, true);
        } finally {
            $this->urlGenerator->baseUrl = $previousBase;
        }
    }

    private function singleUseSignature(string $url): string
    {
        return hash_hmac('sha256', self::SINGLE_USE_DOMAIN . $url, $this->secret);
    }
}
