<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/lib.php';
require __DIR__ . '/workloads.php';

use Kaly\Di\Container;
use Kaly\Di\Definitions;
use Kaly\Di\Injector;
use Kaly\Di\ReflectionCache;

$options = getopt('', ['scenario:', 'family::', 'n::', 'iterations::', 'unused::']);
$scenario = (string) ($options['scenario'] ?? 'resolve_warm');
$family = (string) ($options['family'] ?? 'graph_autowire');
$n = isset($options['n']) ? (int) $options['n'] : 50;
$iterations = isset($options['iterations']) ? (int) $options['iterations'] : null;
$unused = isset($options['unused']) ? (int) $options['unused'] : 0;

gc_disable();

if ($scenario === 'definition') {
    $workload = bench_workload($family, $n);
    $makeDefinitions = $workload['makeDefinitions'];
    $iterations ??= max(5, intdiv(20000, $n));
    for ($i = 0; $i < $iterations; $i++) {
        $definitions = $makeDefinitions();
    }
    echo "done definition {$family} N={$n} iterations={$iterations}\n";
    exit(0);
}

if ($scenario === 'definition_unused') {
    $iterations ??= max(5, intdiv(2000, max(10, $unused)));
    for ($i = 0; $i < $iterations; $i++) {
        $definitions = bench_unused_definitions($unused);
    }
    echo "done definition_unused unused={$unused} iterations={$iterations}\n";
    exit(0);
}

if ($scenario === 'container') {
    $workload = bench_workload($family, $n);
    $definitions = ($workload['makeDefinitions'])();
    $iterations ??= 50000;
    for ($i = 0; $i < $iterations; $i++) {
        $container = new Container($definitions);
    }
    echo "done container {$family} N={$n} iterations={$iterations}\n";
    exit(0);
}

if ($scenario === 'unused_resolve') {
    $definitions = bench_unused_definitions($unused);
    $root = Bench\R10\root();
    $iterations ??= 100;
    for ($i = 0; $i < $iterations; $i++) {
        $container = new Container($definitions);
        $object = $container->get($root);
    }
    echo "done unused_resolve unused={$unused} iterations={$iterations}\n";
    exit(0);
}

if (str_starts_with($scenario, 'injector')) {
    $container = new Container(Bench\G10\definitions());
    $injector = new Injector($container);
    $leaf = Bench\G10\S9::class;
    $consumer = Bench\G10\S4::class;
    $container->get($leaf);
    $closure = static function (Bench\G10\S9 $dep, int $value): int {
        return $value;
    };
    if ($scenario === 'injector_make') {
        $iterations ??= 10000;
        $injector->make($consumer);
        for ($i = 0; $i < $iterations; $i++) {
            $object = $injector->make($consumer);
        }
    } elseif ($scenario === 'injector_make_leaf') {
        $iterations ??= 20000;
        $injector->make($leaf);
        for ($i = 0; $i < $iterations; $i++) {
            $object = $injector->make($leaf);
        }
    } elseif ($scenario === 'injector_invoke') {
        $iterations ??= 10000;
        $injector->invoke($closure, value: 42);
        for ($i = 0; $i < $iterations; $i++) {
            $value = $injector->invoke($closure, value: 42);
        }
    } else {
        fwrite(STDERR, "Unknown injector scenario: {$scenario}\n");
        exit(1);
    }
    echo "done {$scenario} iterations={$iterations}\n";
    exit(0);
}

$workload = bench_workload($family, $n);
$makeDefinitions = $workload['makeDefinitions'];
$root = $workload['root'];
$definitions = $makeDefinitions();

if ($scenario === 'resolve_warm') {
    $iterations ??= max(5, intdiv(5000, $n));
    // One warm-up resolution loads classes and warms immutable reflection
    // metadata; only one graph is extra among a repeated workload.
    $container = new Container($definitions);
    $object = $container->get($root);
    unset($object, $container);
    for ($i = 0; $i < $iterations; $i++) {
        $container = new Container($definitions);
        $object = $container->get($root);
    }
    echo "done resolve_warm {$family} N={$n} iterations={$iterations}\n";
    exit(0);
}

if ($scenario === 'resolve_cold') {
    $iterations ??= max(2, intdiv(1000, $n));
    for ($i = 0; $i < $iterations; $i++) {
        $container = new Container($definitions);
        ReflectionCache::clear();
        $object = $container->get($root);
    }
    echo "done resolve_cold {$family} N={$n} iterations={$iterations}\n";
    exit(0);
}

if ($scenario === 'resolve_warm_excluding_warmup') {
    $iterations ??= max(5, intdiv(5000, $n));
    $container = new Container($definitions);
    $object = $container->get($root);
    unset($object, $container);
    for ($i = 0; $i < $iterations; $i++) {
        $container = new Container($definitions);
        $object = $container->get($root);
    }
    echo "done {$scenario} {$family} N={$n} iterations={$iterations}\n";
    exit(0);
}

if ($scenario === 'reuse_canonical' || $scenario === 'reuse_noncanonical') {
    $container = new Container($definitions);
    $container->get($root);
    $id = $root;
    if ($scenario === 'reuse_noncanonical') {
        $id = '\\' . strtolower($root);
        $container->get($id);
    }
    $iterations ??= ($scenario === 'reuse_canonical' ? 100000 : 20000);
    for ($i = 0; $i < $iterations; $i++) {
        $object = $container->get($id);
    }
    echo "done {$scenario} {$family} N={$n} iterations={$iterations}\n";
    exit(0);
}

if ($scenario === 'fresh_resolve_warm') {
    $iterations ??= max(5, intdiv(5000, $n));
    $container = new Container($definitions);
    $object = $container->get($root);
    unset($object, $container);
    for ($i = 0; $i < $iterations; $i++) {
        $container = new Container($definitions);
        $object = $container->get($root);
        unset($object, $container);
    }
    echo "done fresh_resolve_warm {$family} N={$n} iterations={$iterations}\n";
    exit(0);
}

if ($scenario === 'manual') {
    $manual = $workload['manual'];
    if ($manual === null) {
        fwrite(STDERR, "No manual reference for {$family}\n");
        exit(1);
    }
    $iterations ??= max(5, intdiv(5000, $n));
    for ($i = 0; $i < $iterations; $i++) {
        $object = $manual();
    }
    echo "done manual {$family} N={$n} iterations={$iterations}\n";
    exit(0);
}

fwrite(STDERR, "Unknown scenario: {$scenario}\n");
exit(1);
