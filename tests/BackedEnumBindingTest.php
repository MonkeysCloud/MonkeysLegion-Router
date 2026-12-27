<?php
declare(strict_types=1);

namespace MonkeysLegion\Router\Tests;

use MonkeysLegion\Http\Message\{Response, ServerRequest, Stream, Uri};
use MonkeysLegion\Router\{CompiledRoutes, RouteCollection, Router};
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\{MiddlewareInterface, RequestHandlerInterface};

final class BackedEnumBindingTest extends TestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function testBindsBackedEnumsWithoutChangingRequestAttributes(bool $cached): void
    {
        $router = new Router(new RouteCollection());
        $router->get('/items/{state}/{priority}', [EnumBindingController::class, 'show'], 'items.show');
        if ($cached) {
            $compiled = CompiledRoutes::import($router->getCompiledRoutes()->export());
            $router = new Router(new RouteCollection());
            $router->loadCompiled($compiled);
        }
        $router->registerMiddleware('rewrite', new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                return $handler->handle($request->withAttribute('state', 'draft'));
            }
        });
        $router->addGlobalMiddleware('rewrite');
        $router->setNotFoundHandler(fn () => Response::json(['not_found' => true], 404));
        $url = $router->url('items.show', ['state' => ItemState::Published, 'priority' => Priority::High]);
        self::assertSame('/items/published/1', $url);
        $response = self::dispatch($router, $url);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['published', 1, 'draft'], json_decode((string) $response->getBody(), true));
        self::assertSame(['published', -1, 'draft'], json_decode((string) self::dispatch($router, '/items/published/-1')->getBody(), true));

        foreach (['/items/Published/1', '/items/published/01', '/items/published/+1', '/items/published/1.0',
            '/items/published/1e0', '/items/published/1x', '/items/published/9999999999999999999999999999', '/items/published/42'] as $invalid) {
            $response = self::dispatch($router, $invalid);
            self::assertSame(404, $response->getStatusCode(), $invalid);
            self::assertSame(['not_found' => true], json_decode((string) $response->getBody(), true));
        }
        $head = self::dispatch($router, '/items/unknown/1', 'HEAD');
        self::assertSame(404, $head->getStatusCode());
        self::assertSame('', (string) $head->getBody());
    }

    public function testMissingOptionalValuesUseRouteOrPhpDefaults(): void
    {
        $router = new Router(new RouteCollection());
        $router->get('/optional/{state?}', static fn (?ItemState $state) => Response::json(['state' => $state?->value]));
        $router->get('/php-default/{state?}', static fn (ItemState $state = ItemState::Draft) => Response::json(['state' => $state->value]));
        $router->get('/required/{state?}', static fn (ItemState $state) => Response::json(['state' => $state->value]));
        $router->add('GET', '/route-default/{state?}', static fn (ItemState $state) => Response::json(['state' => $state->value]), defaults: ['state' => 'published']);

        foreach (['/optional' => null, '/php-default' => 'draft', '/route-default' => 'published'] as $path => $expected) {
            $response = self::dispatch($router, $path);
            self::assertSame(200, $response->getStatusCode());
            self::assertSame(['state' => $expected], json_decode((string) $response->getBody(), true));
        }
        self::assertSame(404, self::dispatch($router, '/required')->getStatusCode());
        self::assertSame(404, self::dispatch($router, '/optional/invalid')->getStatusCode());
        self::assertSame(404, self::dispatch($router, '/php-default/invalid')->getStatusCode());
    }

    private static function dispatch(Router $router, string $path, string $method = 'GET'): ResponseInterface
    {
        return $router->dispatch(new ServerRequest($method, new Uri('https://example.com' . $path), Stream::createFromString('')));
    }
}

enum ItemState: string
{
    case Draft = 'draft';
    case Published = 'published';
}

enum Priority: int
{
    case High = 1;
    case Low = -1;
}

final class EnumBindingController
{
    public function show(ServerRequestInterface $request, ItemState $state, Priority $priority): Response
    {
        return Response::json([$state->value, $priority->value, $request->getAttribute('state')]);
    }
}
