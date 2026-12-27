<?php
declare(strict_types=1);

namespace MonkeysLegion\Router\Tests;

use MonkeysLegion\Http\Message\{ServerRequest, Stream, Uri};
use MonkeysLegion\Router\{ControllerScanner, RouteCache, RouteCollection, Router};
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class RouteDeprecationTest extends TestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function testDiscoveredDeprecationHeaders(bool $cached): void
    {
        $router = new Router(new RouteCollection());
        (new ControllerScanner($router))->scan(__DIR__ . '/Fixtures', __NAMESPACE__ . '\\Fixtures');

        if ($cached) {
            $directory = sys_get_temp_dir() . '/ml-router-' . bin2hex(random_bytes(8));
            $cache = new RouteCache($directory);
            try {
                self::assertTrue($cache->save($router->getCompiledRoutes()));
                $compiled = $cache->load();
                self::assertNotNull($compiled);
                $router = new Router(new RouteCollection());
                $router->loadCompiled($compiled);
            } finally {
                $cache->clear();
                rmdir($directory);
            }
        }

        $index = self::dispatch($router, 'GET', '/api/v1/items');
        self::assertSame(200, $index->getStatusCode());
        self::assertSame(['@1793491200'], $index->getHeader('Deprecation'));
        self::assertSame(['Wed, 11 Nov 2026 23:59:59 GMT'], $index->getHeader('Sunset'));
        self::assertSame([
            '</api/v2/items>; rel="successor-version"',
            '<https://example.com/migrate>; rel="deprecation"',
        ], $index->getHeader('Link'));

        $show = self::dispatch($router, 'GET', '/api/v1/items/42');
        self::assertSame(['id' => '42'], json_decode((string) $show->getBody(), true));
        self::assertSame(['@1793577600'], $show->getHeader('Deprecation'));
        self::assertFalse($show->hasHeader('Sunset'));
        self::assertFalse($show->hasHeader('Link'));

        $head = self::dispatch($router, 'HEAD', '/api/v1/status');
        self::assertSame(['true'], $head->getHeader('Deprecation'));
        self::assertSame('', (string) $head->getBody());

        foreach ([['GET', '/api/v2/items', 200], ['GET', '/missing', 404], ['POST', '/api/v1/status', 405]] as [$method, $path, $status]) {
            $response = self::dispatch($router, $method, $path);
            self::assertSame($status, $response->getStatusCode());
            self::assertFalse($response->hasHeader('Deprecation'));
        }
        self::assertFalse(self::dispatch($router, 'OPTIONS', '/api/v1/items')->hasHeader('Deprecation'));
    }

    private static function dispatch(Router $router, string $method, string $path): ResponseInterface
    {
        return $router->dispatch(new ServerRequest($method, new Uri('https://example.com' . $path), Stream::createFromString('')));
    }
}
