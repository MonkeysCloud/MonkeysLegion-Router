# Dynamic matching microbenchmark (Phase 2 B2)

From the Router repo root, run the **same harness** against the pre-change source and the current checkout. The harness needs PHP 8.4+ but not Composer dependencies. Run the commands sequentially on an otherwise idle machine.

```sh
baseline=$(mktemp -d)
git archive 339822021008598594b27f48ff52cf7de0ea0b81 src | tar -x -C "$baseline"
XDEBUG_MODE=off php -d opcache.enable_cli=0 -d pcre.jit=1 benchmarks/dynamic-matching.php "$baseline"
XDEBUG_MODE=off php -d opcache.enable_cli=0 -d pcre.jit=1 benchmarks/dynamic-matching.php .
```

Optional arguments after the source directory are iterations per sample (default `100000`) and an odd sample count (default `5`). Both median calls per second and all samples are printed. The harness checks the expected route and captures before timing and warms each query set. It uses three synthetic 500-dynamic-GET-route tables:

- **Spread:** 25 routes under each of 20 first segments, with a distinct literal second segment and a required numeric parameter.
- **Shared:** the same routes under one first segment, isolating chunk rejection from first-segment bucketing.
- **Fallback-only:** the shared-prefix fixture with optional numeric parameters, deliberately outside the allowlist.

Each mixed workload cycles over 500 hits and 100 same-prefix misses in a fixed order. The harness also reports a repeated first-route hit, and for the indexed fixtures, a last-route hit, a same-prefix miss, and an unknown-prefix miss. It measures `CompiledRoutes::match()` and `matchAll()` separately; it does not measure HTTP dispatch, middleware, controller discovery, or end-to-end throughput. It also reports the mean build cost over 100 compiles of a pre-sorted route collection, separately from the warmed match timings. Route cache load rebuilds the index rather than storing a second representation in the cache file.
