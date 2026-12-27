<?php
declare(strict_types=1);

namespace MonkeysLegion\Router\Tests\Fixtures;

use MonkeysLegion\Http\Message\Response;
use MonkeysLegion\Router\Attributes\{ApiResource, ApiVersion};
use Psr\Http\Message\ServerRequestInterface;

#[ApiResource(prefix: '/widgets', only: ['show'])]
#[ApiVersion('7', strategy: 'query')]
final class VersionResourceController
{
    public function show(ServerRequestInterface $request, string $id): Response
    {
        return Response::json(['version' => $request->getAttribute('api_version'), 'id' => $id]);
    }
}
