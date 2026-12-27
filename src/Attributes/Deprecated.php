<?php
declare(strict_types=1);

namespace MonkeysLegion\Router\Attributes;

use Attribute;

/**
 * MonKeysLegion Framework — Router Package
 *
 * Marks an API endpoint as deprecated.
 *
 * Controller discovery records this attribute in the compiled route. A method
 * declaration overrides a class declaration. See the README for header formats.
 *
 * Usage:
 *   #[Deprecated(reason: 'Use /api/v2/users instead', since: '@1793491200', sunset: 'Wed, 11 Nov 2026 23:59:59 GMT')]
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
