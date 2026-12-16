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
- `results/` — versioned reference result JSON files (`baseline-0.7.1.json`, `baseline-0.7.1-pr2.json`).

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
