<?php
declare(strict_types=1);

namespace MonkeysLegion\Router\Tests\Fixtures;

use MonkeysLegion\Http\Message\Response;
use MonkeysLegion\Router\Attributes\{ApiVersion, Deprecated, Route, RoutePrefix};
use Psr\Http\Message\ServerRequestInterface;

#[RoutePrefix('/api')]
#[ApiVersion('1', strategy: 'header')]
final class VersionedController
{
    #[Route('GET', '/items', name: 'items.v1')]
    #[Deprecated(since: '@1793491200')]
    public function first(ServerRequestInterface $request): Response
    {
        return $this->response($request);
    }

    #[Route('GET', '/items', name: 'items.v2')]
    #[ApiVersion('2', strategy: 'header')]
    public function second(ServerRequestInterface $request): Response
    {
        return $this->response($request)->withHeader('Vary', 'Origin');
    }

    #[Route('GET', '/items', name: 'items.query')]
    #[ApiVersion('3', strategy: 'query')]
    public function query(ServerRequestInterface $request): Response
    {
        return $this->response($request);
    }

    #[Route('POST', '/items')]
    #[ApiVersion('2', strategy: 'header')]
    public function create(ServerRequestInterface $request): Response
    {
        return $this->response($request);
    }

    #[Route('GET', '/items/{id:\d+}', name: 'items.show')]
    #[ApiVersion('v4')]
    public function show(ServerRequestInterface $request, string $id): Response
    {
        return Response::json(['version' => $request->getAttribute('api_version'), 'id' => $id]);
    }

    #[Route('GET', '/v5/items', name: 'items.explicit')]
    #[ApiVersion('5')]
    public function explicit(ServerRequestInterface $request): Response
    {
        return $this->response($request);
    }

    #[Route('GET', '/hosted', domain: 'version.example.com')]
    public function hosted(ServerRequestInterface $request): Response
    {
        return $this->response($request);
    }

    #[Route('GET', '/header-only')]
    public function headerOnly(ServerRequestInterface $request): Response
    {
        return $this->response($request);
    }

    private function response(ServerRequestInterface $request): Response
    {
        return Response::json(['version' => $request->getAttribute('api_version')]);
    }
}
