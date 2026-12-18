<?php

declare(strict_types=1);

use Bench\R50\C0;
use Bench\R50\C2;
use Bench\R50\I1;
use Bench\R50\I2;
use Kaly\Di\Container;
use Psr\Container\ContainerInterface;

const WORKER_OPS = 100_000;
const WORKER_SYMFONY = __DIR__ . '/../.tmp/semi-compiled';

function worker_factory(bool $symfony): Closure
{
    if ($symfony) {
        require WORKER_SYMFONY . '/vendor/autoload.php';
        require WORKER_SYMFONY . '/SymfonyPublicBenchR50C0.php';
        return static fn () => new SymfonyPublicBenchR50C0();
    }
    return static fn () => new Container(Bench\R50\definitions());
}

// Use the same prebuilt fixture file in each new process. No fixture generation,
// Symfony compilation or JSON decoding in the child initialization interval.
$started = hrtime(true);
$options = getopt('', ['child:', 'fixture:', 'samples:', 'output:']);
if (isset($options['child'])) {
    require __DIR__ . '/autoload.php';
    require __DIR__ . '/../.tmp/bench/' . basename($options['fixture']);
    $loaded = hrtime(true);
    $make = worker_factory($options['child'] === 'symfony');
    $container = $make();
    $service = $container->get(C0::class);
    $ready = hrtime(true);
    if (!$service instanceof C0 || $container->get(C0::class) !== $service) {
        throw new RuntimeException('Unexpected worker root.');
    }
    echo json_encode(['bootstrap_ns' => $loaded - $started, 'init_ns' => $ready - $loaded, 'ready_ns' => $ready - $started], JSON_THROW_ON_ERROR);
    exit;
}

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/lib.php';

function worker_cold(string $variant, int $samples): array
{
    $command = [
        PHP_BINARY, '-d', 'zend.assertions=' . ini_get('zend.assertions'),
        '-d', 'opcache.enable_cli=' . ini_get('opcache.enable_cli'),
        __FILE__, "--child=$variant", '--fixture=' . basename(bench_fixtures_path()),
    ];
    $runs = [];
    for ($i = 0; $i < $samples; ++$i) {
        $start = hrtime(true);
        $child = bench_capture_process($command);
        $wall = hrtime(true) - $start;
        if ($child['exit_code'] !== 0) {
            throw new RuntimeException($child['stderr'] . $child['stdout']);
        }
        $runs[] = ['wall_ns' => $wall] + json_decode($child['stdout'], true, flags: JSON_THROW_ON_ERROR);
    }
    return $runs;
}

function worker_lookup(ContainerInterface $container, string $id, object $expected, int $samples): array
{
    if (!$container->has($id) || $container->get($id) !== $expected) {
        throw new RuntimeException("Unexpected worker service $id");
    }
    $get = bench_run(static function () use ($container, $id, $expected): int {
        $start = hrtime(true);
        for ($i = 0; $i < WORKER_OPS; ++$i) {
            $value = $container->get($id);
        }
        $elapsed = hrtime(true) - $start;
        if ($value !== $expected) {
            throw new RuntimeException("Identity changed for $id");
        }
        return $elapsed;
    }, WORKER_OPS, $samples);
    $has = bench_run(static function () use ($container, $id): int {
        $start = hrtime(true);
        for ($i = 0; $i < WORKER_OPS; ++$i) {
            $value = $container->has($id);
        }
        $elapsed = hrtime(true) - $start;
        if (!$value) {
            throw new RuntimeException("Lost $id");
        }
        return $elapsed;
    }, WORKER_OPS, $samples);
    return compact('get', 'has');
}

function worker_measure(Closure $make, int $samples): array
{
    $container = $make();
    $root = $container->get(C0::class);
    $target = $container->get(C2::class);
    if (!$root instanceof C0 || !$target instanceof C2 || $container->get(I2::class) !== $target) {
        throw new RuntimeException('Invalid fixture or alias.');
    }

    // One new container per task. Time initialization only, keeping it alive
    // through the end timestamp. Reuse loaded PHP and reflection metadata.
    $ops = 200;
    $init = bench_run(static function () use ($make, $ops): int {
        $elapsed = 0;
        for ($i = 0; $i < $ops; ++$i) {
            $start = hrtime(true);
            $worker = $make();
            $worker->get(C0::class);
            $elapsed += hrtime(true) - $start;
            unset($worker);
        }
        return $elapsed;
    }, $ops, $samples);

    // Preload both subtrees including the shared clock, leaving just C0 unbuilt.
    $extra = bench_run(static function () use ($make, $ops): int {
        $elapsed = 0;
        for ($i = 0; $i < $ops; ++$i) {
            $worker = $make();
            $worker->get(I1::class);
            $worker->get(I2::class);
            $start = hrtime(true);
            $first = $worker->get(C0::class);
            $elapsed += hrtime(true) - $start;
            if (!$first instanceof C0 || $worker->get(C0::class) !== $first) {
                throw new RuntimeException('Invalid incremental resolution.');
            }
            unset($first, $worker);
        }
        return $elapsed;
    }, $ops, $samples);

    $canonical = worker_lookup($container, C2::class, $target, $samples);
    $alias = worker_lookup($container, I2::class, $target, $samples);
    $consumer = new class($target) {
        public function __construct(public readonly C2 $service) {}
    };
    $direct = bench_run(static function () use ($consumer, $target): int {
        $start = hrtime(true);
        for ($i = 0; $i < WORKER_OPS; ++$i) {
            $value = $consumer->service;
        }
        $elapsed = hrtime(true) - $start;
        if ($value !== $target) {
            throw new RuntimeException('Invalid direct reference.');
        }
        return $elapsed;
    }, WORKER_OPS, $samples);

    gc_collect_cycles();
    $start = memory_get_usage();
    for ($i = 0; $i < WORKER_OPS; ++$i) {
        $container->get(C2::class);
        $container->get(I2::class);
        $container->has(C2::class);
        $container->has(I2::class);
    }
    $delta = memory_get_usage() - $start;
    return [
        'init' => $init, 'extra' => $extra, 'get' => $canonical['get'], 'has' => $canonical['has'],
        'get_alias' => $alias['get'], 'has_alias' => $alias['has'], 'direct' => $direct,
        'retained_delta_bytes' => $delta,
    ];
}

$samples = max(1, (int) ($options['samples'] ?? 7));
$variants = ['kaly'];
if (is_file(WORKER_SYMFONY . '/vendor/autoload.php') && is_file(WORKER_SYMFONY . '/SymfonyPublicBenchR50C0.php')) {
    $variants[] = 'symfony';
} else {
    fwrite(STDERR, "No prebuilt Symfony reference. See bench/README.md.\n");
}
gc_disable();
$results = [];
foreach ($variants as $variant) {
    $cold = worker_cold($variant, $samples);
    $metrics = worker_measure(worker_factory($variant === 'symfony'), $samples);
    $results[$variant] = ['cold' => $cold] + $metrics;
    echo "$variant\n";
    foreach (array_keys($cold[0]) as $key) {
        echo "  cold $key " . bench_format_ns(bench_median(array_column($cold, $key))) . "\n";
    }
    foreach ($metrics as $key => $value) {
        echo "  $key " . (is_array($value) ? bench_format_ns(bench_metric_ns($value)) : $value) . "\n";
    }
}
if (isset($options['output'])) {
    bench_write_json($options['output'], [
        'meta' => bench_meta($samples, [
            'mode' => 'worker', 'fixture' => 'realistic/50', 'iterations' => WORKER_OPS,
            'symfony' => in_array('symfony', $variants, true)
                ? Composer\InstalledVersions::getPrettyVersion('symfony/dependency-injection') : null,
        ]),
        'results' => $results,
    ]);
}
