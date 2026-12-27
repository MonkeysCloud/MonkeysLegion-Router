<?php
declare(strict_types=1);

namespace MonkeysLegion\Router\Tests\MetadataFixtures;

use MonkeysLegion\Router\Attributes\{Meta, Route};

final class PlainController
{
    #[Route('GET', '/metadata-plain')]
    public function index(): void {}

    #[Meta('scope', 'does not create a route')]
    public function helper(): void {}
}
