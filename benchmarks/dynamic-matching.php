<?php
declare(strict_types=1);

use MonkeysLegion\Router\CompiledRoutes;
use MonkeysLegion\Router\RouteCollection;
use MonkeysLegion\Router\RouteCompiler;

// Accept a separate checkout so the same harness can time the actual pre-change code.
$src = realpath(($argv[1] ?? dirname(__DIR__)) . '/src');
$iterations = (int) ($argv[2] ?? 100_000);
$samples = (int) ($argv[3] ?? 5);
if ($src === false || !is_file($src . '/CompiledRoutes.php') || $iterations < 1 || $samples < 1 || $samples % 2 === 0) {
    fwrite(STDERR, "Usage: php benchmarks/dynamic-matching.php [router-checkout] [iterations-per-sample] [odd-sample-count]\n");
    exit(1);
}

spl_autoload_register(static function (string $class) use ($src): void {
    $prefix = 'MonkeysLegion\\Router\\';
    if (str_starts_with($class, $prefix)) {
        require $src . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

/** @return array{CompiledRoutes, list<string>, list<string>, string, float} */
function fixture(bool $sharedPrefix, bool $fallback): array
{
    $routes = new RouteCollection();
    $paths = $names = [];
    for ($i = 0; $i < 500; ++$i) {
        $prefix = $sharedPrefix ? 'api' : sprintf('area-%02d', intdiv($i, 25));
        $path = sprintf('/%s/item-%03d', $prefix, $i);
        $name = "item.$i";
        $routes->add('GET', $path . ($fallback ? '/{id?}' : '/{id}'), [RouteCollection::class, 'all'], $name,
            constraints: ['id' => '\d+']);
        $paths[] = $path . '/42';
        $names[] = $name;
    }

    $compiler = new RouteCompiler();
    $table = $compiler->compile($routes);
    $start = hrtime(true);
    for ($i = 0; $i < 100; ++$i) {
        $table = $compiler->compile($routes);
    }
    $buildUs = (hrtime(true) - $start) / 100 / 1_000;
    return [$table, $paths, $names, $sharedPrefix ? '/api/absent/42' : '/area-19/absent/42', $buildUs];
}

/** @param list<string> $queries */
function run(CompiledRoutes $table, string $operation, array $queries, int $iterations): int
{
    $count = count($queries);
    $hits = 0;
    if ($operation === 'match') {
        for ($i = 0; $i < $iterations; ++$i) {
            $hits += (int) ($table->match('GET', $queries[$i % $count]) !== null);
        }
    } else {
        for ($i = 0; $i < $iterations; ++$i) {
            $hits += count($table->matchAll('GET', $queries[$i % $count]));
        }
    }
    return $hits;
}

printf("PHP %s | %s %s | PCRE %s (jit=%s) | opcache.enable_cli=%s | xdebug=%s\n", PHP_VERSION, PHP_OS_FAMILY, php_uname('m'),
    PCRE_VERSION, ini_get('pcre.jit'), ini_get('opcache.enable_cli') ?: '0', extension_loaded('xdebug') ? (getenv('XDEBUG_MODE') ?: ini_get('xdebug.mode')) : 'not loaded');
printf("Source: %s | 500 GET routes per fixture | %d calls × %d samples\n", $src, $iterations, $samples);
foreach (['spread' => [false, false], 'shared' => [true, false], 'fallback-only' => [true, true]] as $label => [$shared, $fallback]) {
    [$table, $paths, $names, $miss, $buildUs] = fixture($shared, $fallback);
    printf("\n%s: %.1f µs/build (100 compiles of pre-sorted collection; no matching)\n", $label, $buildUs);

    foreach ($paths as $index => $path) {
        $first = $table->match('GET', $path);
        $all = $table->matchAll('GET', $path);
        if ($first?->name() !== $names[$index] || $first->parameters !== ['id' => '42'] || count($all) !== 1
            || $all[0]->name() !== $first->name() || $all[0]->parameters !== $first->parameters) {
            throw new RuntimeException("Unexpected result for $path");
        }
    }
    if ($table->match('GET', $miss) !== null || $table->matchAll('GET', $miss) !== []) {
        throw new RuntimeException("Expected a miss for $miss");
    }

    // Deterministic mixed workload: every route once, in permuted order, plus 100 same-prefix misses.
    $mixed = [];
    for ($i = 0; $i < 500; ++$i) {
        $mixed[] = $paths[($i * 137) % 500];
        if ($i % 5 === 0) {
            $mixed[] = $miss;
        }
    }
    $workloads = ['mixed' => $mixed, 'early hit' => [$paths[0]]];
    if ($label !== 'fallback-only') {
        $workloads += ['late hit' => [$paths[499]], 'prefix miss' => [$miss], 'unknown prefix' => ['/unused/item-001/42']];
    }

    foreach (['match', 'matchAll'] as $operation) {
        foreach ($workloads as $workload => $queries) {
            $hits = run($table, $operation, $queries, $iterations);
            $rates = [];
            for ($i = 0; $i < $samples; ++$i) {
                $start = hrtime(true);
                $actual = run($table, $operation, $queries, $iterations);
                $elapsed = hrtime(true) - $start;
                if ($actual !== $hits) {
                    throw new RuntimeException('Hit count changed between samples');
                }
                $rates[] = $iterations / ($elapsed / 1e9);
            }
            $sorted = $rates;
            sort($sorted);
            printf("  %-8s %-14s %9.0f calls/s  [%s]\n", $operation, $workload, $sorted[intdiv($samples, 2)],
                implode(', ', array_map(static fn (float $rate): string => sprintf('%.0f', $rate), $rates)));
        }
    }
}
