<?php

declare(strict_types=1);

use Kaly\Di\Container;
use Kaly\Di\Definitions;
use Kaly\Di\ReflectionCache;

interface BenchReflInterfaceA {}
interface BenchReflInterfaceB {}
class BenchReflParent {}
class BenchReflChild extends BenchReflParent implements BenchReflInterfaceA, BenchReflInterfaceB
{
    public function __construct(
        public BenchReflParent $parent,
        public int $value = 1,
    ) {}
}

/**
 * @return array{root: string, makeDefinitions: Closure(): Definitions, manual: ?callable, label: string}
 */
function bench_workload(string $family, int $n): array
{
    if ($family === 'graph_autowire') {
        $ns = "Bench\\G{$n}";
        return [
            'label' => "autowire N={$n}",
            'root' => $ns . '\\S0',
            'makeDefinitions' => static fn (): Definitions => Definitions::create(),
            'manual' => $ns . '\\manual',
        ];
    }
    if ($family === 'graph_explicit') {
        $ns = "Bench\\G{$n}";
        $definitionsFunction = $ns . '\\definitionsExplicit';
        return [
            'label' => "explicit N={$n}",
            'root' => $ns . '\\S0',
            'makeDefinitions' => static fn (): Definitions => $definitionsFunction(),
            'manual' => $ns . '\\manual',
        ];
    }
    if ($family === 'realistic') {
        $ns = "Bench\\R{$n}";
        $definitionsFunction = $ns . '\\definitions';
        return [
            'label' => "realistic N={$n}",
            'root' => $ns . '\\C0',
            'makeDefinitions' => static fn (): Definitions => $definitionsFunction(),
            'manual' => $ns . '\\manual',
        ];
    }
    throw new InvalidArgumentException("Unknown workload family: {$family}");
}

function bench_unused_definitions(int $unused): Definitions
{
    $definitions = Bench\R10\definitions();
    for ($i = 0; $i < $unused; $i++) {
        $class = "Bench\\Unused\\U{$i}";
        if ($i % 2 === 0) {
            $definitions->bind($class, $class);
        } else {
            $definitions->factory("unused.{$i}", static function () use ($class): object {
                return new $class();
            });
        }
    }
    return $definitions;
}

function bench_ops_for_n(int $n): array
{
    return [
        'definition_build' => max(3, intdiv(4000, $n)),
        'container_create' => 20000,
        'first_resolution' => max(3, intdiv(10000, $n)),
        'shared_reuse_canonical' => 100000,
        'shared_reuse_noncanonical' => 10000,
        'manual' => max(3, intdiv(10000, $n)),
    ];
}

/**
 * Measure the four lifecycle phases for a family/size plus manual reference.
 *
 * @return array<string, float> median ns per operation
 */
function bench_lifecycle(string $family, int $n, int $samples = 5): array
{
    $workload = bench_workload($family, $n);
    $makeDefinitions = $workload['makeDefinitions'];
    $root = $workload['root'];
    $manual = $workload['manual'];
    $ops = bench_ops_for_n($n);
    $results = [];

    // Warm PHP class loading and the immutable reflection cache the same way a
    // long-lived process would have it after boot.
    $warmDefs = $makeDefinitions();
    $warmContainer = new Container($warmDefs);
    $warmContainer->get($root);
    unset($warmContainer, $warmDefs);

    // 1. Definition construction.
    $defOps = $ops['definition_build'];
    $results['definition_build'] = bench_run(static function () use ($makeDefinitions, $defOps): int {
        $start = hrtime(true);
        $definitions = null;
        for ($i = 0; $i < $defOps; $i++) {
            $definitions = $makeDefinitions();
        }
        return hrtime(true) - $start;
    }, $defOps, $samples);

    // 2. Container creation with shared definitions.
    $sharedDefs = $makeDefinitions();
    $containerOps = $ops['container_create'];
    $results['container_create'] = bench_run(static function () use ($sharedDefs, $containerOps): int {
        $start = hrtime(true);
        $container = null;
        for ($i = 0; $i < $containerOps; $i++) {
            $container = new Container($sharedDefs);
        }
        return hrtime(true) - $start;
    }, $containerOps, $samples);

    // 3a. First resolution with a warm reflection cache (get() only: the
    // container is prepared outside the timer).
    $firstOps = $ops['first_resolution'];
    $results['first_resolution_warm'] = bench_run(static function () use ($sharedDefs, $root, $firstOps): int {
        $containers = [];
        for ($i = 0; $i < $firstOps; $i++) {
            $containers[] = new Container($sharedDefs);
        }
        $start = hrtime(true);
        $objects = [];
        foreach ($containers as $container) {
            $objects[] = $container->get($root);
        }
        $elapsed = hrtime(true) - $start;
        unset($containers, $objects);
        return $elapsed;
    }, $firstOps, $samples);

    // 3b. First resolution with a cold reflection cache for the graph.
    $results['first_resolution_cold'] = bench_run(static function () use ($sharedDefs, $root, $firstOps): int {
        $total = 0;
        for ($i = 0; $i < $firstOps; $i++) {
            $container = new Container($sharedDefs);
            ReflectionCache::clear();
            $start = hrtime(true);
            $object = $container->get($root);
            $total += hrtime(true) - $start;
            unset($object, $container);
        }
        return $total;
    }, $firstOps, $samples);

    // Repeated container construction + first resolution (fresh request model).
    $results['fresh_container_resolve_warm'] = bench_run(static function () use ($sharedDefs, $root, $firstOps): int {
        $start = hrtime(true);
        for ($i = 0; $i < $firstOps; $i++) {
            $container = new Container($sharedDefs);
            $object = $container->get($root);
            unset($object, $container);
        }
        return hrtime(true) - $start;
    }, $firstOps, $samples);

    // 4. Shared-instance reuse (long-lived container).
    $container = new Container($sharedDefs);
    $container->get($root);
    $reuseOps = $ops['shared_reuse_canonical'];
    $results['shared_reuse_canonical'] = bench_run(static function () use ($container, $root, $reuseOps): int {
        $start = hrtime(true);
        $object = null;
        for ($i = 0; $i < $reuseOps; $i++) {
            $object = $container->get($root);
        }
        return hrtime(true) - $start;
    }, $reuseOps, $samples);

    // Repeated non-canonical spelling access on the same cached entry.
    $spelling = '\\' . strtolower($root);
    $container->get($spelling);
    $spellingOps = $ops['shared_reuse_noncanonical'];
    $results['shared_reuse_noncanonical'] = bench_run(static function () use ($container, $spelling, $spellingOps): int {
        $start = hrtime(true);
        $object = null;
        for ($i = 0; $i < $spellingOps; $i++) {
            $object = $container->get($spelling);
        }
        return hrtime(true) - $start;
    }, $spellingOps, $samples);

    // Manual PHP instantiation lower bound.
    if ($manual !== null) {
        $manualOps = $ops['manual'];
        $results['manual_instantiation'] = bench_run(static function () use ($manual, $manualOps): int {
            $start = hrtime(true);
            $object = null;
            for ($i = 0; $i < $manualOps; $i++) {
                $object = $manual();
            }
            return hrtime(true) - $start;
        }, $manualOps, $samples);
    }

    return $results;
}

/**
 * @return array<string, float>
 */
function bench_unused(int $unused, int $samples = 5): array
{
    $maker = static fn (): Definitions => bench_unused_definitions($unused);
    $root = Bench\R10\root();
    // Warm reflection cache for all reachable classes plus U classes in binds.
    $warm = $maker();
    (new Container($warm))->get($root);
    unset($warm);

    $defOps = max(3, intdiv(2000, max(10, $unused)));
    $results = [];
    $results['definition_build'] = bench_run(static function () use ($maker, $defOps): int {
        $start = hrtime(true);
        for ($i = 0; $i < $defOps; $i++) {
            $definitions = $maker();
        }
        return hrtime(true) - $start;
    }, $defOps, $samples);

    $definitions = $maker();
    $containerOps = 20000;
    $results['container_create'] = bench_run(static function () use ($definitions, $containerOps): int {
        $start = hrtime(true);
        for ($i = 0; $i < $containerOps; $i++) {
            $container = new Container($definitions);
        }
        return hrtime(true) - $start;
    }, $containerOps, $samples);

    $resolveOps = 1000;
    $results['first_resolution_warm'] = bench_run(static function () use ($definitions, $root, $resolveOps): int {
        $containers = [];
        for ($i = 0; $i < $resolveOps; $i++) {
            $containers[] = new Container($definitions);
        }
        $start = hrtime(true);
        foreach ($containers as $container) {
            $object = $container->get($root);
        }
        $elapsed = hrtime(true) - $start;
        unset($containers, $object);
        return $elapsed;
    }, $resolveOps, $samples);

    $results['fresh_container_resolve_warm'] = bench_run(static function () use ($definitions, $root, $resolveOps): int {
        $start = hrtime(true);
        for ($i = 0; $i < $resolveOps; $i++) {
            $container = new Container($definitions);
            $object = $container->get($root);
            unset($object, $container);
        }
        return hrtime(true) - $start;
    }, $resolveOps, $samples);

    $container = new Container($definitions);
    $container->get($root);
    $reuseOps = 100000;
    $results['shared_reuse_canonical'] = bench_run(static function () use ($container, $root, $reuseOps): int {
        $start = hrtime(true);
        for ($i = 0; $i < $reuseOps; $i++) {
            $object = $container->get($root);
        }
        return hrtime(true) - $start;
    }, $reuseOps, $samples);

    return $results;
}

/**
 * @return array<string, float>
 */
function bench_injector(int $samples = 5): array
{
    $container = new Container(Bench\G10\definitions());
    $injector = new Kaly\Di\Injector($container);
    $leaf = Bench\G10\S9::class;
    $consumer = Bench\G10\S4::class;
    $container->get($leaf);
    $injector->make($leaf);
    $injector->make($consumer);
    $closure = static function (Bench\G10\S9 $dep, int $value): int {
        return $value;
    };
    $injector->invoke($closure, value: 42);
    $sharedLeaf = $container->get($leaf);

    $results = [];
    $leafOps = 20000;
    $results['injector_make_leaf'] = bench_run(static function () use ($injector, $leaf, $leafOps): int {
        $start = hrtime(true);
        for ($i = 0; $i < $leafOps; $i++) {
            $object = $injector->make($leaf);
        }
        return hrtime(true) - $start;
    }, $leafOps, $samples);

    $consumerOps = 10000;
    $results['injector_make_consumer_shared_dep'] = bench_run(
        static function () use ($injector, $consumer, $consumerOps): int {
            $start = hrtime(true);
            for ($i = 0; $i < $consumerOps; $i++) {
                $object = $injector->make($consumer);
            }
            return hrtime(true) - $start;
        },
        $consumerOps,
        $samples,
    );

    $invokeOps = 10000;
    $results['injector_invoke_closure'] = bench_run(
        static function () use ($injector, $closure, $invokeOps): int {
            $start = hrtime(true);
            for ($i = 0; $i < $invokeOps; $i++) {
                $value = $injector->invoke($closure, value: 42);
            }
            return hrtime(true) - $start;
        },
        $invokeOps,
        $samples,
    );

    $manualLeafOps = 100000;
    $results['manual_new_leaf'] = bench_run(static function () use ($leaf, $manualLeafOps): int {
        $start = hrtime(true);
        for ($i = 0; $i < $manualLeafOps; $i++) {
            $object = new $leaf();
        }
        return hrtime(true) - $start;
    }, $manualLeafOps, $samples);

    $manualConsumerOps = 100000;
    $results['manual_new_consumer'] = bench_run(
        static function () use ($consumer, $sharedLeaf, $manualConsumerOps): int {
            $start = hrtime(true);
            for ($i = 0; $i < $manualConsumerOps; $i++) {
                $object = new $consumer($sharedLeaf);
            }
            return hrtime(true) - $start;
        },
        $manualConsumerOps,
        $samples,
    );

    $directInvokeOps = 100000;
    $results['manual_closure_call'] = bench_run(
        static function () use ($closure, $sharedLeaf, $directInvokeOps): int {
            $start = hrtime(true);
            for ($i = 0; $i < $directInvokeOps; $i++) {
                $value = $closure($sharedLeaf, 42);
            }
            return hrtime(true) - $start;
        },
        $directInvokeOps,
        $samples,
    );

    return $results;
}

/**
 * Microbenchmark each ReflectionCache metadata family warm vs cold vs raw.
 *
 * @return array<string, float>
 */
function bench_reflection_cache(int $samples = 5): array
{
    $class = BenchReflChild::class;
    $results = [];

    // Warm the cache entries before warm measurements.
    ReflectionCache::canonicalName($class);
    ReflectionCache::reflection($class);
    ReflectionCache::classHierarchy($class);

    $ops = 100000;
    $results['canonical_name_warm'] = bench_run(static function () use ($class, $ops): int {
        $start = hrtime(true);
        for ($i = 0; $i < $ops; $i++) {
            $name = ReflectionCache::canonicalName($class);
        }
        return hrtime(true) - $start;
    }, $ops, $samples);

    $coldOps = 2000;
    $results['canonical_name_cold'] = bench_run(static function () use ($class, $coldOps): int {
        $total = 0;
        for ($i = 0; $i < $coldOps; $i++) {
            ReflectionCache::clear();
            $start = hrtime(true);
            $name = ReflectionCache::canonicalName($class);
            $total += hrtime(true) - $start;
        }
        return $total;
    }, $coldOps, $samples);

    $rawOps = 2000;
    $results['canonical_name_raw'] = bench_run(static function () use ($class, $rawOps): int {
        $total = 0;
        for ($i = 0; $i < $rawOps; $i++) {
            $start = hrtime(true);
            $name = class_exists($class) || interface_exists($class)
                ? (new ReflectionClass($class))->getName()
                : null;
            $total += hrtime(true) - $start;
        }
        return $total;
    }, $rawOps, $samples);

    $results['reflection_warm'] = bench_run(static function () use ($class, $ops): int {
        $start = hrtime(true);
        for ($i = 0; $i < $ops; $i++) {
            $entry = ReflectionCache::reflection($class);
        }
        return hrtime(true) - $start;
    }, $ops, $samples);

    $results['reflection_cold'] = bench_run(static function () use ($class, $coldOps): int {
        $total = 0;
        for ($i = 0; $i < $coldOps; $i++) {
            ReflectionCache::clear();
            $start = hrtime(true);
            $entry = ReflectionCache::reflection($class);
            $total += hrtime(true) - $start;
        }
        return $total;
    }, $coldOps, $samples);

    $results['reflection_raw'] = bench_run(static function () use ($class, $rawOps): int {
        $total = 0;
        for ($i = 0; $i < $rawOps; $i++) {
            $start = hrtime(true);
            $refl = new ReflectionClass($class);
            $constructor = $refl->getConstructor();
            $params = $constructor ? $constructor->getParameters() : [];
            $total += hrtime(true) - $start;
        }
        return $total;
    }, $rawOps, $samples);

    $results['hierarchy_warm'] = bench_run(static function () use ($class, $ops): int {
        $start = hrtime(true);
        for ($i = 0; $i < $ops; $i++) {
            $hierarchy = ReflectionCache::classHierarchy($class);
        }
        return hrtime(true) - $start;
    }, $ops, $samples);

    $results['hierarchy_cold'] = bench_run(static function () use ($class, $coldOps): int {
        $total = 0;
        for ($i = 0; $i < $coldOps; $i++) {
            ReflectionCache::clear();
            $start = hrtime(true);
            $hierarchy = ReflectionCache::classHierarchy($class);
            $total += hrtime(true) - $start;
        }
        return $total;
    }, $coldOps, $samples);

    $results['hierarchy_raw'] = bench_run(static function () use ($class, $rawOps): int {
        $total = 0;
        for ($i = 0; $i < $rawOps; $i++) {
            $start = hrtime(true);
            $interfacesRaw = class_implements($class);
            $interfaces = is_array($interfacesRaw) ? $interfacesRaw : [];
            ksort($interfaces);
            $parentsRaw = class_parents($class);
            $parents = is_array($parentsRaw) ? $parentsRaw : [];
            $hierarchy = ['interfaces' => array_values($interfaces), 'parents' => array_values($parents)];
            $total += hrtime(true) - $start;
        }
        return $total;
    }, $rawOps, $samples);

    return $results;
}
