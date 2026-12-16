<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/workloads.php';

function bench_verify_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException("Benchmark verification failed: {$message}");
    }
}

function bench_verify(): void
{
    $sizes = bench_fixture_graph_sizes();

    foreach ($sizes as $n) {
        $ns = "Bench\\G{$n}";
        $rootClass = $ns . '\\S0';

        // Concrete graph: exactly N reachable classes, a tree of N-1 edges.
        $reachable = [];
        $edges = 0;
        $stack = [$rootClass];
        while ($stack !== []) {
            $class = array_pop($stack);
            if (isset($reachable[$class])) {
                continue;
            }
            $reachable[$class] = true;
            $constructor = (new ReflectionClass($class))->getConstructor();
            if ($constructor === null) {
                continue;
            }
            foreach ($constructor->getParameters() as $parameter) {
                $type = $parameter->getType();
                bench_verify_assert($type instanceof ReflectionNamedType && !$type->isBuiltin(), "{$class} has a non-class dependency");
                $stack[] = $type->getName();
                $edges++;
            }
        }
        bench_verify_assert(count($reachable) === $n, "graph G{$n} must reach {$n} classes, got " . count($reachable));
        bench_verify_assert($edges === $n - 1, "graph G{$n} must have " . ($n - 1) . " edges, got {$edges}");
        bench_verify_assert(call_user_func($ns . '\\manual') instanceof $rootClass, "graph G{$n} manual root mismatch");

        $container = new Kaly\Di\Container(Kaly\Di\Definitions::create());
        bench_verify_assert($container->get($rootClass) instanceof $rootClass, "graph G{$n} autowire root mismatch");
        $explicit = ($ns . '\\definitionsExplicit')();
        bench_verify_assert(count($explicit->serviceIds()) === $n, "graph G{$n} explicit ids mismatch");
        bench_verify_assert(
            (new Kaly\Di\Container($explicit))->get($rootClass) instanceof $rootClass,
            "graph G{$n} explicit root mismatch",
        );

        // Realistic graph: N-1 nodes plus one shared Clock service.
        $rns = "Bench\\R{$n}";
        $rRoot = $rns . '\\C0';
        $nodeCount = $n - 1;
        $definitions = ($rns . '\\definitions')();
        $expectedServiceIds = [];
        for ($i = 0; $i < $nodeCount; $i++) {
            $kind = $i % 10;
            $c = $rns . "\\C{$i}";
            $interface = $rns . "\\I{$i}";
            if (in_array($kind, [1, 4, 7], true)) {
                $expectedServiceIds[] = $interface;
                bench_verify_assert($definitions->definitionFor($interface) === $c, "R{$n} bind {$i}");
            } elseif ($kind === 2) {
                $expectedServiceIds[] = $interface;
                bench_verify_assert($definitions->aliasFor($interface) === $c, "R{$n} alias {$i}");
            } elseif ($kind === 5) {
                $expectedServiceIds[] = $interface;
                bench_verify_assert($definitions->definitionFor($interface) instanceof Closure, "R{$n} factory {$i}");
            } elseif ($kind === 8) {
                bench_verify_assert(
                    $definitions->parametersFor($c) === ['label' => "node{$i}", 'retries' => 2],
                    "R{$n} configured parameters {$i}",
                );
            } else {
                bench_verify_assert($definitions->definitionFor($c) === null, "R{$n} concrete {$i} must be autowired");
            }
        }
        $actualServiceIds = $definitions->serviceIds();
        sort($actualServiceIds);
        sort($expectedServiceIds);
        bench_verify_assert($actualServiceIds === $expectedServiceIds, "R{$n} service ids mismatch");

        $reachable = [];
        $clockParameters = 0;
        $rEdges = 0;
        $stack = [$rRoot];
        while ($stack !== []) {
            $class = array_pop($stack);
            if (isset($reachable[$class])) {
                continue;
            }
            $reachable[$class] = true;
            $constructor = (new ReflectionClass($class))->getConstructor();
            if ($constructor === null) {
                continue;
            }
            foreach ($constructor->getParameters() as $parameter) {
                $type = $parameter->getType();
                if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
                    continue;
                }
                $name = $type->getName();
                if ($name === $rns . '\\Clock') {
                    $clockParameters++;
                    continue;
                }
                $short = substr($name, strlen($rns) + 1);
                if (str_starts_with($short, 'I')) {
                    $candidate = $rns . '\\C' . substr($short, 1);
                    bench_verify_assert(class_exists($candidate) && is_a($candidate, $name, true), "R{$n} interface mapping {$name}");
                    $name = $candidate;
                }
                $stack[] = $name;
                $rEdges++;
            }
        }
        bench_verify_assert(count($reachable) === $nodeCount, "R{$n} must reach {$nodeCount} classes, got " . count($reachable));
        bench_verify_assert($rEdges === $nodeCount - 1, "R{$n} must have " . ($nodeCount - 1) . " node edges, got {$rEdges}");
        bench_verify_assert($clockParameters === $nodeCount, "R{$n} must inject Clock into every node, got {$clockParameters}");
        bench_verify_assert(call_user_func($rns . '\\manual') instanceof $rRoot, "R{$n} manual root mismatch");

        $realistic = new Kaly\Di\Container($definitions);
        $first = $realistic->get($rRoot);
        bench_verify_assert($first instanceof $rRoot, "R{$n} realistic root mismatch");
        bench_verify_assert($realistic->get($rRoot) === $first, "R{$n} shared root mismatch");
        bench_verify_assert($realistic->has($rns . '\\Clock'), "R{$n} shared Clock must be available");
        bench_verify_assert($realistic->get($rns . '\\Clock') === $realistic->get($rns . '\\Clock'), "R{$n} Clock not shared");
        $instances = (new ReflectionProperty(Kaly\Di\Container::class, 'instances'))->getValue($realistic);
        bench_verify_assert(is_array($instances), "R{$n} container instances must be readable");
        $clockClass = $rns . '\\Clock';
        $clockInstances = array_values(array_filter(
            $instances,
            static fn(object $instance): bool => $instance instanceof $clockClass,
        ));
        bench_verify_assert(count($clockInstances) === 1, "R{$n} must cache exactly one Clock instance");
        bench_verify_assert($clockInstances[0] === $realistic->get($clockClass), "R{$n} Clock identity mismatch");
    }

    $factoryCalls = 0;
    $verifyDefinitions = Kaly\Di\Definitions::create()
        ->bind(BenchVerifyDependencyInterface::class, BenchVerifyDependency::class)
        ->factory('verify.unused', static function () use (&$factoryCalls): object {
            $factoryCalls++;
            return new BenchVerifyUnused();
        });
    $verifyContainer = new Kaly\Di\Container($verifyDefinitions);
    $verifyRoot = $verifyContainer->get(BenchVerifyRoot::class);
    bench_verify_assert($verifyRoot instanceof BenchVerifyRoot, 'verification root type mismatch');
    bench_verify_assert($verifyRoot->dependency instanceof BenchVerifyDependency, 'dependency was not injected');
    bench_verify_assert(
        $verifyRoot->shared === $verifyRoot->dependency->shared,
        'shared dependency identity was not preserved across injection points',
    );
    bench_verify_assert(
        $verifyRoot->shared === $verifyContainer->get(BenchVerifyShared::class),
        'shared dependency is not the container cached instance',
    );
    bench_verify_assert($verifyContainer->get(BenchVerifyRoot::class) === $verifyRoot, 'verification root is not shared');
    bench_verify_assert($factoryCalls === 0, 'unused factory must not be executed');

    $baseIds = count(Bench\R10\definitions()->serviceIds());
    $unusedIds = count(bench_unused_definitions(500)->serviceIds());
    bench_verify_assert($unusedIds === $baseIds + 500, 'unused declarations must add 500 service ids');
    $unusedContainer = new Kaly\Di\Container(bench_unused_definitions(500));
    bench_verify_assert(
        get_class($unusedContainer->get(Bench\R10\root())) === Bench\R10\root(),
        'unused workload root mismatch',
    );

    echo "OK: benchmark graph/scenario invariants verified for sizes " . implode(', ', $sizes) . "\n";
}

interface BenchVerifyDependencyInterface {}

final class BenchVerifyShared {}

final class BenchVerifyDependency implements BenchVerifyDependencyInterface
{
    public function __construct(
        public BenchVerifyShared $shared,
    ) {}
}

final class BenchVerifyRoot
{
    public function __construct(
        public BenchVerifyDependencyInterface $dependency,
        public BenchVerifyShared $shared,
    ) {}
}

final class BenchVerifyUnused {}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        bench_verify();
    } catch (Throwable $failure) {
        fwrite(STDERR, $failure->getMessage() . "\n");
        exit(1);
    }
}
