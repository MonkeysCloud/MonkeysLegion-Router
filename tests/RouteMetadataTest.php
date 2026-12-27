<?php
declare(strict_types=1);

namespace MonkeysLegion\Router\Tests;

use InvalidArgumentException;
use MonkeysLegion\Http\Message\{Response, ServerRequest, Stream, Uri};
use MonkeysLegion\Router\Attributes\Meta;
use MonkeysLegion\Router\{ApiVersionSelector, ControllerScanner, RouteCache, RouteCollection, Router};
use MonkeysLegion\Router\Tests\MetadataFixtures\MetadataController;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\{MiddlewareInterface, RequestHandlerInterface};

final class RouteMetadataTest extends TestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function testDiscoveredMetadata(bool $cached): void
    {
        $router = new Router(new RouteCollection());
        (new ControllerScanner($router))->scan(__DIR__ . '/MetadataFixtures', __NAMESPACE__ . '\\MetadataFixtures');

        if ($cached) {
            $directory = sys_get_temp_dir() . '/ml-router-meta-' . bin2hex(random_bytes(8));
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

        $compiled = $router->getCompiledRoutes();
        self::assertCount(6, $compiled->allRoutes());
        $data = ['nested' => [7 => false, 'ratio' => 1.25, 'value' => null], 'text' => "line\n'quoted'"];
        foreach ([['GET', '/metadata-direct'], ['POST', '/metadata-direct'], ['GET', '/metadata-alias']] as [$method, $path]) {
            $match = $compiled->match($method, $path);
            self::assertNotNull($match);
            $meta = $match->route->meta;
            self::assertSame([
                'scope' => ['method' => 2],
                'optional' => null,
                'data' => $data,
                'handler' => 'user handler',
                'throttle' => 'user throttle',
                '_deprecation' => 'user deprecation',
                '_api_version' => 'user version',
            ], $meta['meta']);
            self::assertSame([MetadataController::class, 'direct'], $meta['handler']);
            self::assertSame(['max' => 3, 'per' => 60, 'by' => 'ip'], $meta['throttle']);
            self::assertSame('true', $meta['_deprecation']['since']);
            self::assertSame(['version' => '2', 'strategy' => 'header'], $meta[ApiVersionSelector::META]);
            if ($path === '/metadata-direct') {
                self::assertSame('Direct', $meta['summary']);
                self::assertSame('preserved', $meta['legacy']);
            }
        }

        $index = $compiled->match('GET', '/metadata-items');
        self::assertNotNull($index);
        self::assertSame(['scope' => ['last' => true], 'optional' => true, 'data' => $data], $index->route->meta['meta']);

        $show = $compiled->match('GET', '/metadata-items/42');
        self::assertNotNull($show);
        self::assertSame(['scope' => 'resource method', 'optional' => true, 'data' => $data], $show->route->meta['meta']);
        self::assertSame([MetadataController::class, 'show'], $show->route->meta['handler']);

        $plain = $compiled->match('GET', '/metadata-plain');
        self::assertNotNull($plain);
        self::assertArrayNotHasKey('meta', $plain->route->meta);

        $router->registerMiddleware('read-user-metadata', new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                return Response::json(['meta' => $request->getAttribute('_route_meta')]);
            }
        });
        $router->addGlobalMiddleware('read-user-metadata');
        foreach (['/metadata-items' => $index->route->meta['meta'], '/metadata-plain' => null] as $path => $expected) {
            $request = new ServerRequest('GET', new Uri('https://example.com' . $path), Stream::createFromString(''));
            $response = $router->dispatch($request->withHeader('Accept', 'application/json; version=2'));
            self::assertSame(200, $response->getStatusCode());
            self::assertSame(['meta' => $expected], json_decode((string) $response->getBody(), true));
        }
    }

    public function testRejectsObjectInNestedAttributeValue(): void
    {
        $controller = new #[Meta('unsafe', ['nested' => [new \stdClass()]])] class {};
        $attribute = (new \ReflectionClass($controller))->getAttributes(Meta::class)[0];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("#[Meta] value for 'unsafe'");
        $attribute->newInstance();
    }

    public function testRejectsRecursiveArray(): void
    {
        $value = [];
        $value['self'] = &$value;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must not contain references');
        new Meta('recursive', $value);
    }
}
