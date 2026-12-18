<?php

declare(strict_types=1);

use Kaly\Di\Container;
use Kaly\Di\Definitions;
use Kaly\Di\ReflectionCache;

require __DIR__ . '/lib.php';
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/workloads.php';
require __DIR__ . '/semi-generate.php';

// Same lifecycle for all variants. Cold means empty Kaly metadata, with
// application classes and generated code already loaded. Include teardown.
function semi_measure(Closure $make, string $root, int $n, int $samples, bool $cold): array
{
    $ops = bench_ops_for_n($n)['first_resolution'];
    if (!$make() instanceof $root) {
        throw new RuntimeException("Unexpected root for $root");
    }
    return bench_run(static function () use ($make, $ops, $cold): int {
        $elapsed = 0;
        for ($i = 0; $i < $ops; ++$i) {
            if ($cold) {
                ReflectionCache::clear();
            }
            $start = hrtime(true);
            $make();
            $elapsed += hrtime(true) - $start;
        }
        return $elapsed;
    }, $ops, $samples);
}

function semi_kaly(Closure $definitions, ?Closure $plan, string $root, int $n, int $samples, array $known = []): array
{
    $shared = $definitions();
    $create = $plan === null
        ? static fn (Definitions $d) => new Container($d)
        : static fn (Definitions $d) => new Container($d, $plan, $known);
    $container = $create($shared);
    $instance = $container->get($root);
    $instances = (new ReflectionProperty(Container::class, 'instances'))->getValue($container);
    if ($container->get($root) !== $instance || count(array_unique(array_map(spl_object_id(...), $instances))) !== $n) {
        throw new RuntimeException("Sharing or graph size mismatch for $root");
    }

    if ($plan !== null && $root === Bench\G10\S0::class) {
        // The very same plan must honour a later parameter override, factory
        // and callback, even when the dependency is in the index.
        $leaf = new Bench\G10\S9();
        $fromFactory = new Bench\G10\S6();
        $calls = 0;
        $modified = $definitions()
            ->parameter(Bench\G10\S4::class, 'c9', $leaf)
            ->factory(Bench\G10\S6::class, static fn () => $fromFactory)
            ->callback(Bench\G10\S6::class, static function () use (&$calls): void {
                ++$calls;
            });
        $check = $create($modified);
        if ($check->get($root)->c1->c4->c9 !== $leaf
            || $check->get($root)->c2->c6 !== $fromFactory
            || $check->get(Bench\G10\S6::class) !== $fromFactory
            || $calls !== 1
        ) {
            throw new RuntimeException('Dispatch bypassed an override or sharing.');
        }
    }

    $resolve = static fn () => $create($shared)->get($root);
    $fresh = static fn () => $create($definitions())->get($root);
    return [
        'warm' => semi_measure($resolve, $root, $n, $samples, false),
        'cold' => semi_measure($resolve, $root, $n, $samples, true),
        'fresh' => semi_measure($fresh, $root, $n, $samples, true),
    ];
}

function semi_child(string $mode, int $samples): array
{
    $command = [PHP_BINARY];
    $settings = ['zend.assertions', 'opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size', 'opcache.file_update_protection'];
    foreach ($settings as $setting) {
        $command[] = '-d';
        $command[] = "$setting=" . ini_get($setting);
    }
    $child = bench_capture_process([...$command, __FILE__, "--dispatch=$mode", "--samples=$samples"]);
    if ($child['exit_code'] !== 0) {
        throw new RuntimeException($child['stderr'] . $child['stdout']);
    }
    return json_decode($child['stdout'], true, flags: JSON_THROW_ON_ERROR);
}

$options = getopt('', ['samples:', 'output:', 'dispatch:']);
$samples = max(1, (int) ($options['samples'] ?? 7));
$dir = bench_repo_root() . '/.tmp/semi-compiled';
if (!is_dir($dir)) {
    mkdir($dir, 0777, true);
}
gc_disable();
$dispatch = isset($options['dispatch']);
$indexed = ($options['dispatch'] ?? '') === 'indexed';
if ($dispatch) {
    semi_patch_container($dir, $indexed);
} else {
    // Separate process so stock Kaly pays no branch or property for the experiment.
    $plans = semi_child('plain', $samples);
    $indexes = semi_child('indexed', $samples);
    $symfony = is_file("$dir/vendor/autoload.php");
    if ($symfony) {
        require "$dir/vendor/autoload.php";
    } else {
        fwrite(STDERR, "Skipping Symfony. See bench/README.md for the optional installation.\n");
    }
    printf("%-22s %-17s %12s %12s %12s\n", 'Graph', 'Variant', 'warm', 'cold', 'fresh');
}

$results = [];
foreach (['graph_autowire', 'realistic'] as $family) {
    foreach (bench_fixture_graph_sizes() as $n) {
        $workload = bench_workload($family, $n);
        $root = $workload['root'];
        $key = "$family/$n";
        $generated = semi_generate($dir, $workload, $n, $dispatch, $indexed);
        if ($dispatch) {
            $known = $indexed ? constant((new ReflectionClass($root))->getNamespaceName() . '\\CONSTRUCTIBLE') : [];
            $results[$key] = semi_kaly($workload['makeDefinitions'], $generated, $root, $n, $samples, $known);
            continue;
        }
        $rows = [
            'manual' => ['warm' => semi_measure(Closure::fromCallable($workload['manual']), $root, $n, $samples, false)],
            'kaly' => semi_kaly($workload['makeDefinitions'], null, $root, $n, $samples),
            'factories' => semi_kaly($generated, null, $root, $n, $samples),
            'dispatch' => $plans[$key],
            'indexed' => $indexes[$key],
        ];
        if ($symfony) {
            foreach (['symfony-public' => true, 'symfony-private' => false] as $variant => $public) {
                $class = semi_symfony($dir, $workload, $n, $public);
                $make = static fn () => (new $class())->get($root);
                $rows[$variant] = ['warm' => semi_measure($make, $root, $n, $samples, false)];
            }
        }
        $results[$key] = $rows;
        foreach ($rows as $variant => $metrics) {
            printf("%-22s %-17s", $key, $variant);
            foreach (['warm', 'cold', 'fresh'] as $phase) {
                printf(" %12s", isset($metrics[$phase]) ? bench_format_ns(bench_metric_ns($metrics[$phase])) : '-');
            }
            echo "\n";
        }
    }
}

if ($dispatch) {
    echo json_encode($results, JSON_THROW_ON_ERROR);
} elseif (isset($options['output'])) {
    bench_write_json($options['output'], [
        'meta' => bench_meta($samples, [
            'mode' => 'semi-compiled',
            'symfony' => $symfony ? Composer\InstalledVersions::getPrettyVersion('symfony/dependency-injection') : null,
            'dispatch_sha256' => hash_file('sha256', "$dir/Container.php"),
            'indexed_sha256' => hash_file('sha256', "$dir/IndexedContainer.php"),
        ]),
        'results' => $results,
    ]);
}
