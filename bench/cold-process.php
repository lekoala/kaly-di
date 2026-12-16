<?php

declare(strict_types=1);

$t0 = hrtime(true);

$options = getopt('', ['family:', 'n:']);
$family = (string) ($options['family'] ?? 'graph_autowire');
$n = isset($options['n']) ? (int) $options['n'] : 50;

$root = dirname(__DIR__);
$kalySrc = getenv('KALY_SRC');
require $root . '/vendor/autoload.php';
if (is_string($kalySrc) && $kalySrc !== '') {
    $kalySrc = rtrim($kalySrc, '/');
    spl_autoload_register(static function (string $class) use ($kalySrc): void {
        $prefix = 'Kaly\\Di\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }
        $file = $kalySrc . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }, true, true);
}
$t1 = hrtime(true);

require_once __DIR__ . '/generate-fixtures.php';
require_once bench_fixtures_path();
require_once __DIR__ . '/workloads.php';
$t2 = hrtime(true);

$workload = bench_workload($family, $n);
$definitions = ($workload['makeDefinitions'])();
$t3 = hrtime(true);

$container = new Kaly\Di\Container($definitions);
$t4 = hrtime(true);

$object = $container->get($workload['root']);
$t5 = hrtime(true);

echo json_encode([
    'family' => $family,
    'n' => $n,
    'zend_assertions' => ini_get('zend.assertions'),
    'opcache_enable_cli' => ini_get('opcache.enable_cli'),
    'autoload_ns' => $t1 - $t0,
    'fixtures_ns' => $t2 - $t1,
    'definition_build_ns' => $t3 - $t2,
    'container_create_ns' => $t4 - $t3,
    'first_resolution_ns' => $t5 - $t4,
    'total_script_ns' => $t5 - $t0,
    'peak_mem_bytes' => memory_get_peak_usage(true),
    'object_class' => $object::class,
], JSON_UNESCAPED_SLASHES) . "\n";
