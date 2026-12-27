<?php
declare(strict_types=1);

namespace MonkeysLegion\Router\Tests\Fixtures;

use MonkeysLegion\Http\Message\Response;
use MonkeysLegion\Router\Attributes\{ApiResource, Deprecated, Route};

#[ApiResource(prefix: '/api/v1/items', only: ['index', 'show'])]
#[Deprecated(since: '@1793491200', sunset: 'Wed, 11 Nov 2026 23:59:59 GMT', link: 'https://example.com/migrate')]
final class LegacyController
{
    public function index(): Response
    {
        return Response::json([])->withHeader('Link', '</api/v2/items>; rel="successor-version"');
    }

    #[Deprecated(since: '@1793577600', reason: 'Use v2')]
    public function show(string $id): Response
    {
        return Response::json(['id' => $id]);
    }

    #[Route('GET', '/api/v1/status')]
    #[Deprecated]
    public function status(): Response
    {
        return Response::html('legacy');
    }
}
