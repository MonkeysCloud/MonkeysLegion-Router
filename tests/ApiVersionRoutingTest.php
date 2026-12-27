<?php
declare(strict_types=1);

namespace MonkeysLegion\Router\Tests;

use MonkeysLegion\Http\Message\{ServerRequest, Stream, Uri};
use MonkeysLegion\Router\{CompiledRoutes, ControllerScanner, RouteCollection, Router};
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class ApiVersionRoutingTest extends TestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function testNegotiatesDiscoveredRoutes(bool $cached): void
    {
        $router = new Router(new RouteCollection());
        (new ControllerScanner($router))->scan(__DIR__ . '/Fixtures', __NAMESPACE__ . '\\Fixtures');
        if ($cached) {
            $compiled = CompiledRoutes::import($router->getCompiledRoutes()->export());
            $router = new Router(new RouteCollection());
            $router->loadCompiled($compiled);
        }

        foreach ([
            ['/api/items', '', null],
            ['/api/items', 'application/json; version=1', '1'],
            ['/api/items', 'application/vnd.example+json; version="2"', '2'],
            ['/api/items', 'application/json;version=2;q=0.1, application/json;version=1;q=0.9', '1'],
            ['/api/items', 'application/json;version=2;q=0.2, application/json;version=1;q=0.2', '2'],
            ['/api/items', 'application/json;version=999, application/json;version=2;q=0.2', '2'],
            ['/api/items', 'application/json;version=1;q=0', null],
            ['/api/items', 'application/json;q=1;version=1', null],
            ['/api/items', 'application/json;version=1;version=2', null],
            ['/api/items', 'application/json;profile="foo, application/json;version=1"', null],
            ['/api/items', 'application/json;profile="foo, application/json;version=1', null],
            ['/api/items?api_version=%33', 'application/json;version=2', '3'],
            ['/api/items?api_version=3&api_version=3', 'application/json;version=2', null],
            ['/api/items?api_version[]=3', '', null],
        ] as [$path, $accept, $expected]) {
            $response = self::request($router, 'GET', $path, $accept);
            self::assertSame(200, $response->getStatusCode());
            self::assertSame(['version' => $expected], json_decode((string) $response->getBody(), true));
            self::assertContains('Accept', $response->getHeader('Vary'));
        }

        $first = self::request($router, 'GET', '/api/items', 'application/json;version=1');
        self::assertSame('@1793491200', $first->getHeaderLine('Deprecation'));
        $second = self::request($router, 'GET', '/api/items', 'application/json;version=2');
        self::assertSame(['Origin', 'Accept'], $second->getHeader('Vary'));
        self::assertFalse($second->hasHeader('Deprecation'));
        $head = self::request($router, 'HEAD', '/api/items', 'application/json;version=1');
        self::assertSame('', (string) $head->getBody());
        self::assertSame('@1793491200', $head->getHeaderLine('Deprecation'));

        $options = self::request($router, 'OPTIONS', '/api/items', 'application/json;version=1');
        self::assertSame('GET, HEAD, OPTIONS', $options->getHeaderLine('Allow'));
        self::assertSame('Accept', $options->getHeaderLine('Vary'));
        self::assertSame('GET, HEAD, OPTIONS, POST', self::request($router, 'OPTIONS', '/api/items', 'application/json;version=2')->getHeaderLine('Allow'));
        $notAllowed = self::request($router, 'POST', '/api/items', 'application/json;version=1');
        self::assertSame(405, $notAllowed->getStatusCode());
        self::assertSame('Accept', $notAllowed->getHeaderLine('Vary'));
        $noVersion = self::request($router, 'GET', '/api/header-only');
        self::assertSame(404, $noVersion->getStatusCode());
        self::assertSame('Accept', $noVersion->getHeaderLine('Vary'));
        self::assertSame(404, self::request($router, 'GET', '/api/hosted', 'application/json;version=1')->getStatusCode());
        self::assertSame(200, self::request($router, 'GET', '/api/hosted', 'application/json;version=1', 'version.example.com')->getStatusCode());

        self::assertSame('/api/items?x=y&api_version=3', $router->url('items.query', ['x' => 'y', 'api_version' => '1']));
        self::assertSame('/api/v4/items/42', $router->url('items.show', ['id' => 42]));
        self::assertSame('/api/v5/items', $router->url('items.explicit'));
        $urlVersion = self::request($router, 'GET', '/api/v4/items/42');
        self::assertSame(['version' => 'v4', 'id' => '42'], json_decode((string) $urlVersion->getBody(), true));
        self::assertFalse($urlVersion->hasHeader('Vary'));

        self::assertSame(404, self::request($router, 'GET', '/widgets/42')->getStatusCode());
        $resource = self::request($router, 'GET', '/widgets/42?api_version=7');
        self::assertSame(['version' => '7', 'id' => '42'], json_decode((string) $resource->getBody(), true));
        self::assertFalse($resource->hasHeader('Vary'));
    }

    private static function request(Router $router, string $method, string $path, string $accept = '', string $host = 'example.com'): ResponseInterface
    {
        $request = new ServerRequest($method, new Uri('https://' . $host . $path), Stream::createFromString(''));
        return $router->dispatch($accept === '' ? $request : $request->withHeader('Accept', $accept));
    }
}
