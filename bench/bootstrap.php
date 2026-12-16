<?php

declare(strict_types=1);

$benchRoot = dirname(__DIR__);

// KALY_SRC allows experiment-local ablations without touching the working tree.
$kalySrc = getenv('KALY_SRC');
require $benchRoot . '/vendor/autoload.php';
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

require_once __DIR__ . '/generate-fixtures.php';
require_once bench_fixtures_path();
