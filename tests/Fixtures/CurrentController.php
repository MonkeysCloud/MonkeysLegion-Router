<?php
declare(strict_types=1);

namespace MonkeysLegion\Router\Tests\Fixtures;

use MonkeysLegion\Http\Message\Response;
use MonkeysLegion\Router\Attributes\Route;

final class CurrentController
{
    #[Route('GET', '/api/v2/items')]
    public function index(): Response
    {
        return Response::json([]);
    }

    #[Route('GET', '/api/items')]
    public function unversioned(): Response
    {
        return Response::json(['version' => null]);
    }
}
