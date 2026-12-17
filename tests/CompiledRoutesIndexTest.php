<?php
declare(strict_types=1);

namespace MonkeysLegion\Router\Tests;

use MonkeysLegion\Http\Message\Response;
use MonkeysLegion\Http\Message\ServerRequest;
use MonkeysLegion\Http\Message\Stream;
use MonkeysLegion\Http\Message\Uri;
use MonkeysLegion\Router\CompiledRoutes;
use MonkeysLegion\Router\MatchResult;
use MonkeysLegion\Router\RouteCollection;
use MonkeysLegion\Router\RouteCompiler;
use MonkeysLegion\Router\RouteDefinition;
use MonkeysLegion\Router\Router;
use Psr\Http\Message\ServerRequestInterface;
use PHPUnit\Framework\TestCase;

final class CompiledRoutesIndexTest extends TestCase
{
    public function testOrderedOverlapsAcrossChunksFallbackAndLegacyCacheImport(): void
    {
        $static = self::route('static', '#^/api/42$#');
        $routes = [];
        for ($i = 0; $i < 38; ++$i) {
            $routes[] = self::route("route.$i", match ($i) {
                0 => '#^/other/(?P<id>\d+)$#',
                1, 18, 37 => '#^/api/(?P<id>\d+)$#',
                16 => '~^/api/(?P<id>\d+)$~i',
                default => "#^/api/item-$i/(?P<id>[^/]+)$#",
            });
        }
        $compiled = new CompiledRoutes(['GET' => ['/api/42' => $static]], ['GET' => $routes]);
        $legacyData = [
            'static' => ['GET' => ['/api/42' => $static->toArray()]],
            'dynamic' => ['GET' => array_map(static fn (RouteDefinition $r) => $r->toArray(), $routes)],
        ];
        self::assertSame($legacyData, $compiled->export());
        self::assertSame([$static, ...$routes], $compiled->allRoutes());

        foreach ([$compiled, CompiledRoutes::import($legacyData)] as $table) {
            self::assertSame($legacyData, $table->export());
            self::assertSame(['static', 'route.1', 'route.16', 'route.18', 'route.37'],
                array_map(static fn (MatchResult $m) => $m->name(), $table->matchAll('GET', '/api/42')));
            self::assertSame('static', $table->match('GET', '/api/42')?->name());
            self::assertSame('route.1', $table->match('GET', '/api/43')?->name());
            self::assertSame(['id' => '43'], $table->match('GET', '/api/43')?->parameters);
            self::assertSame(['route.1', 'route.16', 'route.18', 'route.37'],
                array_map(static fn (MatchResult $m) => $m->name(), $table->matchAll('GET', "/api/43\n")));
            self::assertSame('route.16', $table->match('GET', '/API/43')?->name());
            self::assertSame('route.0', $table->match('GET', '/other/07')?->name());
            self::assertSame(['id' => '07'], $table->match('GET', "/other/07\n")?->parameters);
            self::assertNull($table->match('GET', '/api2/42'));
            self::assertNull($table->match('POST', '/api/42'));
        }
    }

    public function testUnsupportedPatternsKeepTheirOriginalCapturesAndAnchors(): void
    {
        $routes = new RouteCollection();
        $handler = [self::class, 'testUnsupportedPatternsKeepTheirOriginalCapturesAndAnchors'];
        $routes->add('GET', '/api/{id?}', $handler, 'optional', defaults: ['id' => 'default']);
        $routes->add('GET', '/files/{path+}', $handler, 'greedy');
        $routes->add('GET', '/{id}/root', $handler, 'leading');
        $routes->add('GET', '/{id?}/tail', $handler, 'optional-leading');
        $routes->add('GET', '/api.v2/{id}', $handler, 'raw-dot');
        $routes->add('GET', '/api/report/{id}/version/{version}', $handler, 'two-captures', constraints: ['id' => '[0-9]+', 'version' => '[a-zA-Z]+']);
        $compiled = (new RouteCompiler())->compile($routes);
        foreach ([
            '/api' => ['optional', ['id' => 'default']],
            '/api/a' => ['optional', ['id' => 'a']],
            '/files/a/b' => ['greedy', ['path' => 'a/b']],
            '/first/root' => ['leading', ['id' => 'first']],
            '/tail' => ['optional-leading', []],
            '/apiXv2/a' => ['raw-dot', ['id' => 'a']],
            '/api/report/0/version/B' => ['two-captures', ['id' => '0', 'version' => 'B']],
        ] as $path => [$name, $params]) {
            self::assertSame($name, $compiled->match('GET', $path)?->name(), $path);
            self::assertSame($params, $compiled->match('GET', $path)?->parameters, $path);
        }

        $manual = new CompiledRoutes(dynamicMap: ['GET' => [
            self::route('unanchored', '~(?P<id>needle)~'),
            self::route('alternation', '#^/api/(?P<id>[0-9]+)$|^/outside$#', ['id' => 'missing']),
            self::route('backreference', '#^/api/(?P<id>[a-z]+)-\1$#'),
            self::route('empty', '#^/api/(?P<id>[0-9]*)$#', ['id' => 'empty points to default']),
            self::route('indexed', '#^/api/(?P<id>[^/]+)$#'),
        ]]);
        foreach ([
            '/other/needle/here' => ['unanchored', 'needle'],
            '/outside' => ['alternation', 'missing'],
            '/api/foo-foo' => ['backreference', 'foo'],
            '/api/' => ['empty', 'empty points to default'],
            '/api/foo-bar' => ['indexed', 'foo-bar'],
        ] as $path => [$name, $id]) {
            self::assertSame($name, $manual->match('GET', $path)?->name(), $path);
            self::assertSame(['id' => $id], $manual->match('GET', $path)?->parameters, $path);
        }
    }

    public function testCollectionSpecificityStillControlsOverlappingCandidates(): void
    {
        $routes = new RouteCollection();
        $handler = [self::class, 'testCollectionSpecificityStillControlsOverlappingCandidates'];
        $routes->add('GET', '/api/{first}/{second}', $handler, 'generic');
        $routes->add('GET', '/api/users/{id}', $handler, 'more-specific', constraints: ['id' => 'int']);
        $routes->add('GET', '/api/users/42', $handler, 'static');
        $compiled = (new RouteCompiler())->compile($routes);

        $candidates = $compiled->matchAll('GET', '/api/users/42');
        self::assertSame(['static', 'more-specific', 'generic'], array_map(static fn (MatchResult $m) => $m->name(), $candidates));
        self::assertSame(['id' => '42'], $candidates[1]->parameters);
        self::assertSame(['first' => 'users', 'second' => '42'], $candidates[2]->parameters);
        self::assertSame('generic', $compiled->match('GET', '/api/users/alice')?->name());
    }

    public function testDomainFilteringAndHttpDispatchUseOrderedCandidates(): void
    {
        $routes = new RouteCollection();
        $router = new Router($routes);
        $handler = static fn (ServerRequestInterface $request): Response => Response::html((string) $request->getAttribute('id'));
        $routes->add('GET', '/teams/{id}', static fn (): Response => Response::html('private'), 'private', domain: 'private.example');
        $routes->add('GET', '/teams/{id}', $handler, 'public', domain: 'public.example');
        $routes->add('POST', '/teams/{id}', $handler, 'write', domain: 'private.example');
        $check = [];
        self::assertSame(['GET'], $router->getCompiledRoutes()->getAllowedMethods('/teams/42', 'public.example',
            static function (string $pattern, string $host) use (&$check): bool {
                $check[] = $pattern;
                return $pattern === $host;
            }));
        self::assertSame(['private.example', 'public.example', 'private.example'], $check);

        $dispatch = static fn (string $method, string $host) => $router->dispatch(
            new ServerRequest($method, new Uri("http://$host/teams/42"), Stream::createFromString('')),
        );
        self::assertSame('42', (string) $dispatch('GET', 'public.example')->getBody());
        $head = $dispatch('HEAD', 'public.example');
        self::assertSame(200, $head->getStatusCode());
        self::assertSame('', (string) $head->getBody());
        self::assertSame('GET, HEAD, OPTIONS', $dispatch('OPTIONS', 'public.example')->getHeaderLine('Allow'));
        $denied = $dispatch('POST', 'public.example');
        self::assertSame(405, $denied->getStatusCode());
        self::assertSame('GET, HEAD', $denied->getHeaderLine('Allow'));
        self::assertSame(404, $dispatch('GET', 'unknown.example')->getStatusCode());
    }

    public function testAnInvalidFallbackRegexIsStillEvaluatedInOrder(): void
    {
        $table = new CompiledRoutes(dynamicMap: ['GET' => [
            self::route('early', '#^/api/(?P<id>\d+)$#'),
            self::route('invalid', '#^/api/(?P<id>\d+)/(?P<id>\d+)$#'),
            self::route('late', '#^/other/(?P<id>\d+)$#'),
        ]]);
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        }, E_WARNING);
        try {
            self::assertSame('early', $table->match('GET', '/api/42')?->name());
            self::assertSame([], $warnings);
            self::assertSame('late', $table->match('GET', '/other/42')?->name());
            self::assertCount(1, $warnings);
            self::assertStringContainsString('preg_match()', $warnings[0]);
        } finally {
            restore_error_handler();
        }
    }

    private static function route(string $name, string $regex, array $defaults = []): RouteDefinition
    {
        return new RouteDefinition('GET', '/unrelated/{id}', $regex, [self::class, 'testOrderedOverlapsAcrossChunksFallbackAndLegacyCacheImport'],
            paramNames: ['id'], name: $name, defaults: $defaults);
    }
}
