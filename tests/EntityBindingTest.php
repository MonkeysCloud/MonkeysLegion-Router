<?php
declare(strict_types=1);

namespace MonkeysLegion\Router\Tests;

use LogicException;
use MonkeysLegion\Http\Message\{Response, ServerRequest, Stream, Uri};
use MonkeysLegion\Router\Attributes\BindEntity;
use MonkeysLegion\Router\{CompiledRoutes, RouteCollection, Router};
use MonkeysLegion\Router\EntityBinding\EntityResolverInterface;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\{MiddlewareInterface, RequestHandlerInterface};

final class EntityBindingTest extends TestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function testScopedLookupUsesMatchedKeysAndRunsAfterMiddleware(bool $cached): void
    {
        $router = new Router(new RouteCollection());
        $router->get('/teams/{team}/items/{item}', [EntityBindingController::class, 'show']);
        $router->get('/optional/{team?}/{item?}', [EntityBindingController::class, 'optional']);
        $router->add('GET', '/default/{team?}', [EntityBindingController::class, 'team'], defaults: ['team' => 'alpha']);
        if ($cached) {
            $compiled = CompiledRoutes::import($router->getCompiledRoutes()->export());
            $router = new Router(new RouteCollection());
            $router->loadCompiled($compiled);
        }
        $resolver = new TestEntityResolver();
        self::setResolver($router, $resolver);
        $router->registerMiddleware('context', new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                if ($request->hasHeader('X-Deny')) {
                    return Response::json([], 403);
                }
                return $handler->handle($request->withAttribute('team', 'spoofed')->withAttribute('context', 'ready'));
            }
        });
        $router->addGlobalMiddleware('context');

        self::assertSame(403, self::dispatch($router, '/teams/alpha/items/shared', deny: true)->getStatusCode());
        self::assertSame([], $resolver->calls);
        foreach (['alpha', 'beta'] as $team) {
            $response = self::dispatch($router, "/teams/$team/items/shared");
            self::assertSame(200, $response->getStatusCode());
            self::assertSame([$team, 'shared', 'spoofed'], json_decode((string) $response->getBody(), true));
        }
        self::assertSame([
            [BindingTeam::class, 'alpha', null, 'ready'], [BindingItem::class, 'shared', 'alpha', 'ready'],
            [BindingTeam::class, 'beta', null, 'ready'], [BindingItem::class, 'shared', 'beta', 'ready'],
        ], $resolver->calls);
        self::assertSame(404, self::dispatch($router, '/teams/beta/items/alpha-only')->getStatusCode());
        self::assertSame([BindingItem::class, 'alpha-only', 'beta', 'ready'], end($resolver->calls));
        self::assertSame(404, self::dispatch($router, '/teams/missing/items/shared', 'HEAD')->getStatusCode());
        self::assertSame([BindingTeam::class, 'missing', null, 'ready'], end($resolver->calls));

        $calls = count($resolver->calls);
        self::assertSame('[null,null]', (string) self::dispatch($router, '/optional')->getBody());
        self::assertCount($calls, $resolver->calls);
        self::assertSame('["alpha",null]', (string) self::dispatch($router, '/optional/alpha')->getBody());
        self::assertSame('"alpha"', (string) self::dispatch($router, '/default')->getBody());
    }

    public function testCycleIsConfigurationErrorBeforeAnyLookup(): void
    {
        $router = new Router(new RouteCollection());
        $resolver = new TestEntityResolver();
        self::setResolver($router, $resolver);
        $router->get('/cycle/{team}/{item}', static function (
            #[BindEntity(TestEntityResolver::class, parent: 'item')] BindingTeam $team,
            #[BindEntity(TestEntityResolver::class, parent: 'team')] BindingItem $item,
        ): Response { return Response::json([]); });
        try {
            $this->expectException(LogicException::class);
            self::dispatch($router, '/cycle/alpha/shared');
        } finally {
            self::assertSame([], $resolver->calls);
        }
    }

    private static function setResolver(Router $router, TestEntityResolver $resolver): void
    {
        $container = self::createStub(ContainerInterface::class);
        $container->method('has')->willReturnCallback(static fn (string $id): bool => $id === TestEntityResolver::class);
        $container->method('get')->willReturn($resolver);
        $router->setContainer($container);
    }

    private static function dispatch(Router $router, string $path, string $method = 'GET', bool $deny = false): ResponseInterface
    {
        $request = new ServerRequest($method, new Uri('https://example.com' . $path), Stream::createFromString(''));
        return $router->dispatch($deny ? $request->withHeader('X-Deny', '1') : $request);
    }
}

final readonly class BindingTeam
{
    public function __construct(public string $key) {}
}

final readonly class BindingItem
{
    public function __construct(public string $key, public string $owner) {}
}

final class TestEntityResolver implements EntityResolverInterface
{
    public array $calls = [];

    public function resolve(string $entityClass, string $key, ?object $parent, ServerRequestInterface $request): ?object
    {
        $this->calls[] = [$entityClass, $key, $parent?->key, $request->getAttribute('context')];
        if ($entityClass === BindingTeam::class) {
            return in_array($key, ['alpha', 'beta'], true) ? new BindingTeam($key) : null;
        }
        if (!$parent instanceof BindingTeam || ($key !== 'shared' && !($key === 'alpha-only' && $parent->key === 'alpha'))) {
            return null;
        }
        return new BindingItem($key, $parent->key);
    }
}

final class EntityBindingController
{
    public function show(
        #[BindEntity(TestEntityResolver::class, parent: 'team')] BindingItem $item,
        ServerRequestInterface $request,
        #[BindEntity(TestEntityResolver::class)] BindingTeam $team,
    ): Response {
        return Response::json([$item->owner, $item->key, $request->getAttribute('team')]);
    }

    public function optional(
        #[BindEntity(TestEntityResolver::class)] ?BindingTeam $team,
        #[BindEntity(TestEntityResolver::class, parent: 'team')] ?BindingItem $item,
    ): Response {
        return Response::json([$team?->key, $item?->key]);
    }

    public function team(#[BindEntity(TestEntityResolver::class)] BindingTeam $team): Response
    {
        return Response::json($team->key);
    }
}
