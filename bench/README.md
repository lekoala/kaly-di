# Kaly DI benchmarks and profiling

Investigation-only tooling. Nothing under `src/` is modified or required at runtime, and zendtop is not a project dependency. `bench/` is excluded from Composer archives and `git archive` output.

## Quick start

```sh
# Representative benchmark, a few seconds, no zendtop required.
php -d zend.assertions=1 -d opcache.enable_cli=1 bench/run.php

# Save a result file for before/after comparison.
php -d zend.assertions=1 -d opcache.enable_cli=1 bench/run.php --output=.tmp/before.json

# Full investigation matrix: assertions x OPcache, cold processes, cache ablations.
php bench/run.php --full --output=.tmp/full.json

# Correctness checks for graph and scenario invariants (no timing threshold).
php bench/run.php --verify

# Compare two result files from the same environment.
php bench/compare.php .tmp/before.json .tmp/after.json
php bench/compare.php .tmp/before.json .tmp/after.json --filter=lifecycle
```

## Result metadata and comparison

Each result file records:

- `protocol_version` — bump `BENCH_PROTOCOL_VERSION` in `lib.php` when workloads/metrics change;
- exact source revision, source tree SHA-256 for `src/`, dirty flag for `src/`, and `executed_src_tree_sha256` for the code actually loaded (`KALY_SRC` overrides included);
- effective PHP/runtime configuration: assertions, OPcache, JIT, memory limit, relevant extensions, GC state;
- raw per-sample values for every timing metric (`samples` arrays), not only medians.

`bench/results/baseline-0.7.1.json` is the historical reference captured on the unmodified
0.7.1 source tree (exact source revision and source/executed tree hashes are recorded in the
file). Historical baselines are documentation; when validating an optimization, run the same
protocol before and after on the same machine with matched runtime configuration.
`compare.php` prints absolute and relative deltas only, with no pass/fail verdict and no
temporal threshold, and warns when any recorded runtime field (PHP version, SAPI, OS/arch,
ini settings, profiling extensions, GC state, `KALY_SRC`) differs.

## Files

- `run.php` — quick/full/verify entry point.
- `lib.php` — measurement helpers, protocol version, metadata capture, JSON writing.
- `generate-fixtures.php` — deterministic fixture generator (graphs 10/50/200/500; autowire, explicit self-bindings, realistic mixed config, unused services, manual lower bounds).
- `workloads.php` — lifecycle measurement functions.
- `benchmark.php` — single-configuration benchmark runner used by `run.php --full` (and directly for debugging).
- `cold-process.php` / `cold-suite.php` — fresh-process measurements with raw samples.
- `verify.php` — graph/scenario correctness invariants.
- `compare.php` — informational before/after comparison.
- Profiling scripts stay flat for compactness (`profile.php`, `create-ablation.php`, `analyze-profile.php`, `call-tree.php`) and are optional; they require a separately installed zendtop (`bin/zendtop` and its extension), never a production dependency.
- `reports/runtime-investigation.md` — initial investigation report and historical reference.
- `reports/optimization-cumulative.md` — PR1–PR2 cumulative results and residual metadata observations.
- `results/` — versioned reference result JSON files (`baseline-0.7.1.json`, `baseline-0.7.1-pr2.json`, `baseline-0.7.2.json`).

## Optional zendtop profiling

Install zendtop outside the project (for example in a temporary directory), build its
extension, and point `ZT` at `bin/zendtop`.

```sh
ZT=/path/to/zendtop/bin/zendtop
$ZT run --summary -o .tmp/investigation/profiles/profile.ztp -- \
  php -d zend.assertions=1 -d opcache.enable_cli=1 bench/profile.php \
  --scenario=resolve_warm --family=realistic --n=50 --iterations=100
php bench/analyze-profile.php .tmp/investigation/profiles/profile.ztp --top=20 --mode=focus
php bench/call-tree.php .tmp/investigation/profiles/profile.ztp 'Kaly\Di\Container::get' 9 8
$ZT diff --markdown before.ztp after.ztp
$ZT html profile.ztp -o flamegraph.html

# Experiment-local ReflectionCache ablation copies under .tmp/investigation/ablations/
php bench/create-ablation.php all
KALY_SRC="$(pwd)/.tmp/investigation/ablations/all" php bench/run.php --samples=3
```

Generated `.ztp` profiles, HTML flamegraphs and ablation copies are not versioned.

## Autoload and unused bindings

Run `php bench/autoload-suite.php --runs=3 --output=.tmp/autoload.json` with CLI OPcache installed.
The suite generates a width-five tree of 500 services and up to 1,000 unused leaves
in `.tmp/autoload-v1/`, one file per class. Every declared service binds to itself.
Each sample starts a PHP process, resolves the tree, drops the container and definitions,
then repeats with new definitions and a new container in the same process.

Set `KALY_SRC` to an alternate source directory to measure another implementation.
Each child verifies the loaded `Definitions.php` after timing. Versions without
the `eagerAssertions` parameter run only the 32 default-policy configurations
(`eager1`) and report `supports_eager_assertions: false` in the metadata.

The 64 configurations cross on-demand loading and explicit preloading with 0, 100,
500 or 1,000 unused declarations, PHP assertions (1 or -1), builder
`eagerAssertions` (1 or 0) and CLI OPcache (1 or 0). Compare `eager1` and
`eager0` with `assert1` to isolate the builder option. With `assert-1` both
policies must load the same classes. Each sample's `cycle_ns` sums registration,
container construction and first resolution before computing medians.
Preloading here means calling class_exists before composition. The child records
that time separately. OPcache file update protection is disabled for generated files.
Each process starts independently, so this does not model a shared warm FPM cache.

Compare definitions with assertions on and off in the preloaded case to estimate
validation overhead. Compare against on-demand loading to see how much work moves
between registration and resolution. Timings exclude process startup, Composer
bootstrap and fixture counters. Calls and class counts cover fixture classes only.
Retained bytes are the change in PHP memory usage since before preloading, after
releasing each graph, including loaded library code, caches and measurement overhead.
The suite checks loading counts and root identity even with assertions disabled.
The JSON contains child samples and per-cycle medians. Configuration keys describe
child settings while the metadata describes the parent.

## Alias chains

Run `php -d zend.assertions=-1 bench/alias-chain.php` to measure container creation
and first resolution through 0 to 128 aliases. Registration is outside the timer.
Each length checks identity with the original instance.

## Production lookup comparison

`results/baseline-0.7.2.json` records the clean 0.7.2 tag with assertions disabled.
The earlier 0.7.1 reports used assertions enabled. Reproduce the production comparison
on the same machine with the following commands.

```sh
php -d zend.assertions=-1 -d opcache.enable_cli=1 bench/run.php --output=.tmp/after.json
php bench/compare.php bench/results/baseline-0.7.2.json .tmp/after.json
```
