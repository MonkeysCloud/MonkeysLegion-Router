<?php
declare(strict_types=1);

namespace MonkeysLegion\Router\Attributes;

use Attribute;

/**
 * MonKeysLegion Framework — Router Package
 *
 * Marks an API endpoint as deprecated.
 *
 * The DeprecationMiddleware reads this attribute and adds the
 * Deprecation, Sunset, and Link headers to the response.
 *
 * Usage:
 *   #[Deprecated(reason: 'Use /api/v2/users instead', sunset: 'Wed, 11 Nov 2026 23:59:59 GMT')]
 *   #[Deprecated(link: 'https://docs.example.com/migration-guide')]
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_CLASS)]
final class Deprecated
{
    public function __construct(
        public readonly string $reason = '',
        public readonly string $since  = '',
        public readonly string $sunset = '',
        public readonly string $link   = '',
    ) {}
}
