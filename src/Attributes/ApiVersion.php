<?php
declare(strict_types=1);

namespace MonkeysLegion\Router\Attributes;

use Attribute;

/**
 * MonKeysLegion Framework — Router Package
 *
 * Declares the API version for a controller or individual route.
 *
 * Usage:
 *   #[ApiVersion('v2')]                // URL prefix versioning: /api/v2/
 *   #[ApiVersion('2', strategy: 'header')]  // Accept: application/json; version=2
 *   #[ApiVersion('2', strategy: 'query')]   // ?api_version=2
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class ApiVersion
{
    /**
     * @param string $version  Version identifier (e.g., 'v2', '2', '2.1').
     * @param string $strategy Versioning strategy: 'url', 'header', or 'query'.
     */
    public function __construct(
        public readonly string $version,
        public readonly string $strategy = 'url',
    ) {}
}
