<?php
declare(strict_types=1);

namespace MonkeysLegion\Router\Tests\MetadataFixtures;

use MonkeysLegion\Router\Attributes\{ApiResource, ApiVersion, Deprecated, Meta, Route, Throttle};

#[ApiResource(prefix: '/metadata-items', only: ['index', 'show'])]
#[ApiVersion('2', strategy: 'header')]
#[Deprecated]
#[Meta('scope', ['class' => true])]
#[Meta('scope', ['last' => true])]
#[Meta('optional', true)]
#[Meta('data', ['nested' => [7 => false, 'ratio' => 1.25, 'value' => null], 'text' => "line\n'quoted'"])]
final class MetadataController
{
    #[Route(['GET', 'POST'], '/metadata-direct', summary: 'Direct', meta: ['legacy' => 'preserved'])]
    #[Route('GET', '/metadata-alias')]
    #[Throttle(max: 3, per: 60)]
    #[Meta('scope', ['method' => 1])]
    #[Meta('scope', ['method' => 2])]
    #[Meta('optional', null)]
    #[Meta('handler', 'user handler')]
    #[Meta('throttle', 'user throttle')]
    #[Meta('_deprecation', 'user deprecation')]
    #[Meta('_api_version', 'user version')]
    public function direct(): void {}

    public function index(): void {}

    #[Meta('scope', 'resource method')]
    public function show(): void {}
}
