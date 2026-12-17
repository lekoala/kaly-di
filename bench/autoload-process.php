<?php

declare(strict_types=1);

use Kaly\Di\Definitions;

require_once __DIR__ . '/autoload.php';

[, $directory, $mode, $unused, $eager] = $argv;
$count = 500 + (int) $unused;
$assertions = (int) ini_get('zend.assertions') === 1;
$calls = 0;
spl_autoload_register(static function (string $class) use ($directory, &$calls): void {
    if (str_starts_with($class, 'BenchLoad\\')) {
        $calls++;
        require $directory . '/' . substr($class, 10) . '.php';
    }
}, true, true);

$ids = array_map(static fn(int $i): string => "BenchLoad\\S$i", range(0, $count - 1));
$loaded = static fn(): int => count(array_filter($ids, static fn(string $id): bool => class_exists($id, false)));
$result = ['opcache' => function_exists('opcache_get_status') && opcache_get_status(false) !== false];
$startMemory = memory_get_usage();
$start = hrtime(true);
if ($mode === 'preloaded') {
    foreach ($ids as $id) {
        class_exists($id);
    }
}
$result['preload_ns'] = hrtime(true) - $start;
$result['preload_calls'] = $calls;
$result['preload_classes'] = $loaded();

foreach (['fresh', 'reused'] as $cycle) {
    $before = $calls;
    $start = hrtime(true);
    $definitions = $eager === '1' ? Definitions::create() : Definitions::create(eagerAssertions: false);
    foreach ($ids as $id) {
        $definitions->bind($id, $id);
    }
    $row = ['definitions_ns' => hrtime(true) - $start];
    $row['definition_calls'] = $calls - $before;
    $row['classes_after_definitions'] = $loaded();
    $before = $calls;
    $start = hrtime(true);
    $container = $definitions->createContainer();
    $built = hrtime(true);
    $root = $container->get($ids[0]);
    $row['resolution_ns'] = hrtime(true) - $built;
    $row['build_ns'] = $built - $start;
    $row['cycle_ns'] = $row['definitions_ns'] + $row['build_ns'] + $row['resolution_ns'];
    $row['resolution_calls'] = $calls - $before;
    $row['classes_after_resolution'] = $loaded();
    $loadAll = $mode === 'preloaded' || ($assertions && $eager === '1');
    $expected = $loadAll ? $count : 500;
    $atBind = $cycle === 'reused' ? $expected : ($loadAll ? $count : 0);
    if ($result['preload_classes'] !== ($mode === 'preloaded' ? $count : 0)
        || $row['classes_after_definitions'] !== $atBind || $row['classes_after_resolution'] !== $expected
        || $calls !== $expected || $container->get($ids[0]) !== $root) {
        throw new RuntimeException("Unexpected fixture loading or identity in $mode/$cycle");
    }
    unset($root, $container, $definitions);
    $row['retained_bytes'] = memory_get_usage() - $startMemory;
    $result[$cycle] = $row;
}
// Check provenance after timing so reflection cannot warm the first cycle.
if (is_string($kalySrc) && $kalySrc !== '') {
    $expectedFile = realpath($kalySrc . '/Definitions.php');
    if ($expectedFile === false || (new ReflectionClass(Definitions::class))->getFileName() !== $expectedFile) {
        throw new RuntimeException("Definitions was not loaded from KALY_SRC ($kalySrc)");
    }
}
echo json_encode($result, JSON_THROW_ON_ERROR);
