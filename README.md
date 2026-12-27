# MonkeysLegion Router v2

High-performance, attribute-driven HTTP router for the MonkeysLegion framework.

**PHP 8.4+ required** • PSR-7/15 compliant • Compiled route matching

## Features

| Feature | Description |
|---|---|
| **Compiled Trie Matching** | O(1) static path lookup, O(k) regex for parametric routes, method-indexed |
| **PSR-15 Middleware** | Pure `Psr\Http\Server\MiddlewareInterface` pipeline, priority-based, cursor dispatch |
| **Attribute-Driven** | `#[Route]`, `#[RoutePrefix]`, `#[Middleware]`, `#[ApiResource]`, `#[Throttle]`, `#[WithoutMiddleware]` |
| **Controller Auto-Scanning** | Zero-config directory scanning for annotated controllers |
| **Auto-CRUD** | `#[ApiResource]` generates 5 RESTful routes automatically |
| **Route Parameter Binding** | Backed enums in incoming handler arguments; `id`, `getRouteKey()`, and backed enums in URL generation |
| **Signed URLs** | HMAC-SHA256 signed URLs with expiration support |
| **Route Cache** | Compiled routes cached as PHP files with OPcache warm-up |
| **Rate Limiting** | Per-route `#[Throttle]` attribute with IP/user/route strategies |
| **HEAD/OPTIONS** | Automatic HEAD delegation and OPTIONS responses |
| **Domain Constraints** | Per-route or per-group domain restrictions |
| **Route Debugger** | CLI-friendly route listing, filtering, and `match()` testing |

## Installation

```bash
composer require monkeyscloud/monkeyslegion-router "^2.0"
```

## Quick Start

```php
<?php
declare(strict_types=1);

use MonkeysLegion\Router\Router;
use MonkeysLegion\Router\RouteCollection;

$router = new Router(new RouteCollection());

$router->get('/users', fn($req) => new Response(
    Stream::createFromString(json_encode(['users' => []])),
    200,
    ['Content-Type' => 'application/json'],
), 'users.index');

$router->get('/users/{id:\d+}', fn($req, $id) => new Response(
    Stream::createFromString(json_encode(['id' => $id])),
    200,
), 'users.show');

$response = $router->dispatch($request);
```

## Attribute-Driven Controllers

```php
#[RoutePrefix('/api/v2/users')]
#[Middleware(['cors', 'throttle:60,1'])]
final class UserController
{
    #[Route('GET', '/', name: 'users.index', summary: 'List users', tags: ['Users'])]
    public function index(ServerRequestInterface $request): Response
    {
        return UserResource::collection($this->users->paginate())->toResponse();
    }

    #[Route('GET', '/{id:\d+}', name: 'users.show')]
    public function show(ServerRequestInterface $request, string $id): Response
    {
        return UserResource::make($this->users->findOrFail((int) $id))->toResponse();
    }

    #[Route('POST', '/', name: 'users.store')]
    #[Throttle(max: 10, per: 60)]
    public function store(CreateUserRequest $dto): Response
    {
        return UserResource::make($this->users->create($dto))->toResponse(status: 201);
    }
}
```

### Backed enum parameters

```php
enum ItemState: string
{
    case Draft = 'draft';
    case Published = 'published';
}

#[Route('GET', '/items/{state}', name: 'items.by-state')]
public function index(ItemState $state): Response { /* ... */ }
```

`/items/published` injects `ItemState::Published`. Binding uses the path parameter or route default with the same name, not arbitrary request attributes. String backing values match exactly; integer backing values use canonical decimal spelling (`1`, `0`, `-1`, not `01` or `+1`). An invalid value returns the router's 404 response without invoking the handler, even for a nullable parameter or one with a PHP default. An omitted optional segment uses the configured route default, then the PHP default or `null` when allowed. This works with cached routes and does not change the raw path values exposed as request attributes. Unit enums and union types are not bound automatically.

### Scoped entity parameters

```php
use MonkeysLegion\Router\Attributes\BindEntity;

#[Route('GET', '/teams/{team}/items/{item}')]
public function show(
    #[BindEntity(TeamResolver::class)] Team $team,
    #[BindEntity(ItemResolver::class, parent: 'team')] Item $item,
): Response { /* ... */ }
```

Register each resolver in the router's PSR-11 container. It implements `MonkeysLegion\Router\EntityBinding\EntityResolverInterface`, receiving the expected class, matched route key, resolved parent (if scoped), and request. The child resolver must perform a parent-constrained lookup (for example, `WHERE team_id = :team AND slug = :slug`) and return `null` on miss. Router resolves parents before children regardless of signature order and never retries a scoped lookup without its parent. A missing entity returns 404; an omitted optional key binds to `null` only for a nullable parameter. Lookups run after route middleware and work with cached routes. **Binding is not authorization**: enforce access to the resolved records in your application.

### Route metadata

Use repeatable `#[Meta('key', $value)]` attributes (from `MonkeysLegion\Router\Attributes`) on discovered controllers or actions, including API resources. Values may be scalars, `null`, or nested arrays. The last declaration wins within each scope; methods replace class values by key without merging nested arrays. Middleware and handlers read the user map with `$request->getAttribute('_route_meta', [])`. Routing internals remain separate. Rebuild route caches after adding or changing metadata.

### API versioning

Add `#[ApiVersion]` (from `MonkeysLegion\Router\Attributes`) to a discovered controller or action. A method declaration overrides the controller setting. The selected route provides its declared identifier as `$request->getAttribute('api_version')`.

| Declaration | Request for a route declared as `/api/users` |
|---|---|
| `#[ApiVersion('v2')]` | `GET /api/v2/users` |
| `#[ApiVersion('2', strategy: 'header')]` | `GET /api/users` with `Accept: application/json; version=2` |
| `#[ApiVersion('2', strategy: 'query')]` | `GET /api/users?api_version=2` |

URL versioning keeps an existing matching `/api/v2/` prefix and rejects a conflicting one at discovery. Use distinct route names for variants; named query-version URLs include the declared query value. Cached routes retain their version settings; rebuild the cache after upgrading or changing attributes.

Header versions also accept concrete vendor JSON media types (`application/vnd.example+json; version=2`). For matching variants, higher `q` wins, ties follow header order, and `q=0` is ignored. A query selector takes precedence over `Accept`; repeated or array-shaped version keys are not selectors. Matching header or query variants take precedence over an unversioned route for the same request method. Without a match, normal unversioned routing or the router's not-found behavior applies. Header-dependent responses include `Vary: Accept`. Version selection chooses a route, not a response media type.

### Deprecating a route

```php
use MonkeysLegion\Router\Attributes\Deprecated;
use MonkeysLegion\Router\Attributes\Route;

#[Route('GET', '/api/v1/users')]
#[Deprecated(
    since: '@1793491200',
    sunset: 'Wed, 11 Nov 2026 23:59:59 GMT',
    link: 'https://docs.example.com/migrate',
    reason: 'Use /api/v2/users instead',
)]
public function index(): Response { /* ... */ }
```

On discovered `#[Route]` and `#[ApiResource]` endpoints, Router adds `Deprecation`, optional `Sunset`, and a `Link` with `rel="deprecation"` without dropping existing links. A method attribute replaces the controller-level settings, including omitted fields. Use `@` followed by Unix seconds for an RFC 9745 deprecation date and an HTTP date for RFC 8594 `Sunset`. Omitting `since` emits the legacy `Deprecation: true` marker. `reason` is stored as route metadata, not sent as a header.

No middleware registration is needed for discovered routes. Rebuild route caches after upgrading or changing the attribute. Manually registered handlers are not scanned; this does not change route selection, add version negotiation, or disable a route on its sunset date.

## #[ApiResource] Auto-CRUD

```php
#[ApiResource(prefix: '/photos', parameter: 'photo', only: ['index', 'show', 'store', 'update', 'destroy'])]
final class PhotoController
{
    public function index(ServerRequestInterface $req): Response { /* ... */ }
    public function show(ServerRequestInterface $req, string $photo): Response { /* ... */ }
    public function store(ServerRequestInterface $req): Response { /* ... */ }
    public function update(ServerRequestInterface $req, string $photo): Response { /* ... */ }
    public function destroy(ServerRequestInterface $req, string $photo): Response { /* ... */ }
}
```

Generates:
- `GET /photos` → `photos.index`
- `GET /photos/{photo:\d+}` → `photos.show`
- `POST /photos` → `photos.store`
- `PUT /photos/{photo:\d+}` → `photos.update`
- `DELETE /photos/{photo:\d+}` → `photos.destroy`

## Controller Auto-Scanning

```php
$scanner = new ControllerScanner($router);
$scanner->scan(__DIR__ . '/app/Controller', 'App\\Controller');
```

All classes with `#[Route]` or `#[ApiResource]` attributes are automatically registered.

## Route Groups

```php
$router->group()
    ->prefix('/api/v2')
    ->middleware('auth')
    ->domain('api.example.com')
    ->group(function (Router $r) {
        $r->get('/users', $handler, 'api.users.index');
        $r->post('/users', $handler, 'api.users.store');
    });
```

## Middleware

```php
// Register named middleware
$router->registerMiddleware('auth', new AuthMiddleware(), priority: 100);
$router->registerMiddleware('cors', new CorsMiddleware(), priority: 200);

// Middleware groups
$router->registerMiddlewareGroup('api', ['cors', 'auth']);

// Global middleware (runs on every request)
$router->addGlobalMiddleware('timing');

// Per-method exclusion (unique to MonkeysLegion):
#[Middleware('auth')]
class AdminController
{
    #[Route('GET', '/login')]
    #[WithoutMiddleware('auth')]  // Login doesn't need auth
    public function login(): Response { /* ... */ }
}
```

## URL Generation

```php
$router->url('users.show', ['id' => 42]);
// → /users/42

// Model binding
$router->url('users.show', ['id' => $userEntity]);
// → /users/{entity->id}

// Absolute URLs
$router->getUrlGenerator()->baseUrl = 'https://api.example.com';
$router->url('users.index', absolute: true);
// → https://api.example.com/users
```

## Signed URLs

```php
$signed = new SignedUrlGenerator($router->getUrlGenerator(), $secret);

$url = $signed->generate('verify-email', ['id' => 42], expiration: 3600);
$signed->validate($url); // true

$url = $signed->temporarySignedRoute('download', 300, ['file' => 'report.pdf']);
```

### Single-use signed URLs

```php
use MonkeysLegion\Router\SignedUrl\SqliteSingleUseTokenStore;

$store = new SqliteSingleUseTokenStore('/private/app-state/signed-urls.sqlite');
$signed = new SignedUrlGenerator($router->getUrlGenerator(), $secret, singleUseStore: $store);
$url = $signed->generateSingleUse('confirm-action', 300, ['id' => 42]);
```

At redemption, check the intended action and application permissions, then pass the original URL (including the original query order and authority if signed) to `consumeSingleUse()`. Proceed only if it returns `true`. A successful claim cannot be undone if the later action fails; use a confirmation POST rather than consuming on a link preview or GET. `validate()` never consumes and does not authorize single-use URLs. Ordinary signed URLs are unchanged.

Use a dedicated, persistent SQLite file shared by all workers on one host, outside the web root, with `pdo_sqlite` and SQLite 3.24+. Schedule `$store->pruneExpired()` to remove expired rows. Multi-host deployments need a shared implementation of `SingleUseTokenStoreInterface` that guarantees atomic consumption; separate PSR-16 `get()` and `delete()` calls do not.

## Route Constraints

Built-in constraints: `int`, `uuid`, `ulid`, `slug`, `alpha`, `alphanumeric`, `date`, `ip`, `email`, `numeric`.

```php
$router->get('/users/{id:int}', $handler);
$router->get('/posts/{uuid:uuid}', $handler);
$router->get('/articles/{slug:slug}', $handler);
$router->get('/events/{date:date}', $handler);
$router->get('/records/{ulid:ulid}', $handler);
```

## Route Cache

```php
$cache = new RouteCache('/var/cache/routes');

if ($cache->has() && !$cache->isStale($sourceFiles)) {
    $compiled = $cache->load();
    $router->loadCompiled($compiled);
} else {
    // Register routes...
    $router->compile();
    $cache->save($router->getCompiledRoutes());
}
```

## Route Debugging

```php
$debugger = new RouteDebugger($router);

// ASCII table output
echo $debugger->render();

// Test a specific request (like Symfony's router:match)
$result = $debugger->match('GET', '/users/42');
// ['matched' => true, 'route' => [...], 'params' => ['id' => '42']]

// Filter routes
$getRoutes = $debugger->filter(method: 'GET');
$apiRoutes = $debugger->filter(pathContains: '/api');
```

## Per-Route Rate Limiting

```php
#[Route('POST', '/login')]
#[Throttle(max: 5, per: 300, by: 'ip')]  // 5 attempts per 5 minutes per IP
public function login(): Response { /* ... */ }
```

The `RouteRateLimiter` middleware reads `#[Throttle]` and returns `429 Too Many Requests` with `Retry-After` and rate limit headers.

## Architecture

```
Router (dispatch)
  ├── RouteCollection (registration, regex compilation)
  ├── RouteCompiler (splits static/dynamic, method-indexes)
  ├── CompiledRoutes (O(1) static + first-segment dynamic index)
  ├── MiddlewarePipeline (PSR-15, cursor-based, priority-sorted)
  ├── ControllerScanner (directory auto-discovery)
  ├── UrlGenerator (named routes, model binding)
  ├── SignedUrlGenerator (HMAC signed URLs)
  ├── RouteCache (OPcache-warm compiled routes)
  └── RouteDebugger (listing, matching, filtering)
```

Dynamic matching groups eligible regexes by HTTP method and literal first segment. Small combined regexes reject chunks that cannot match. A chunk that might match is checked against the original regexes so capture values, defaults, candidate order and host filtering are unchanged. Patterns outside the allowlist (including optional segments, greedy captures, custom modifiers and backreferences) still run individually in their original order. Existing route-cache files retain their format; the index is built when compiling or loading routes, not during matching.

See [the local microbenchmark](benchmarks/README.md) for setup, timings and trade-offs.

## Testing

```bash
composer install
vendor/bin/phpunit --bootstrap vendor/autoload.php tests
```

## License

MIT © MonkeysCloud Team