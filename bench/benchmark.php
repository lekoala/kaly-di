<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/workloads.php';

/**
 * Collect the current benchmark scenarios in this process.
 *
 * @param list<string> $only
 * @param list<string> $families
 * @param list<int> $sizes
 * @return array<string, mixed>
 */
function bench_collect_results(int $samples, array $only, array $families, array $sizes): array
{
    $results = [
        'lifecycle' => [],
        'unused' => [],
        'injector' => [],
        'reflection_cache' => [],
    ];

    if (in_array('lifecycle', $only, true)) {
        foreach ($families as $family) {
            foreach ($sizes as $n) {
                fwrite(STDERR, "lifecycle {$family} N={$n}\n");
                $results['lifecycle'][$family][(string) $n] = bench_lifecycle($family, $n, $samples);
            }
        }
    }

    if (in_array('unused', $only, true)) {
        foreach ([0, 100, 500] as $unused) {
            fwrite(STDERR, "unused declarations={$unused}\n");
            $results['unused'][(string) $unused] = bench_unused($unused, $samples);
        }
    }

    if (in_array('injector', $only, true)) {
        fwrite(STDERR, "injector\n");
        $results['injector'] = bench_injector($samples);
    }

    if (in_array('reflection_cache', $only, true)) {
        fwrite(STDERR, "reflection_cache\n");
        $results['reflection_cache'] = bench_reflection_cache($samples);
    }

    return $results;
}

/**
 * @param array<string, mixed> $results
 */
function bench_print_results(array $results): void
{
    foreach ($results['lifecycle'] ?? [] as $family => $sizes) {
        foreach ($sizes as $n => $row) {
            echo "{$family} N={$n}: " . implode(' | ', array_map(
                static fn (string $key, mixed $metric): string => "{$key}=" . bench_format_ns(bench_metric_ns($metric)),
                array_keys($row),
                array_values($row),
            )) . "\n";
        }
    }
    foreach ($results['unused'] ?? [] as $unused => $row) {
        echo "unused={$unused}: " . implode(' | ', array_map(
            static fn (string $key, mixed $metric): string => "{$key}=" . bench_format_ns(bench_metric_ns($metric)),
            array_keys($row),
            array_values($row),
        )) . "\n";
    }
    if (($results['injector'] ?? []) !== []) {
        echo 'injector: ' . implode(' | ', array_map(
            static fn (string $key, mixed $metric): string => "{$key}=" . bench_format_ns(bench_metric_ns($metric)),
            array_keys($results['injector']),
            array_values($results['injector']),
        )) . "\n";
    }
    if (($results['reflection_cache'] ?? []) !== []) {
        echo 'reflection_cache: ' . implode(' | ', array_map(
            static fn (string $key, mixed $metric): string => "{$key}=" . bench_format_ns(bench_metric_ns($metric)),
            array_keys($results['reflection_cache']),
            array_values($results['reflection_cache']),
        )) . "\n";
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $options = getopt('', ['output::', 'samples::', 'only::', 'families::', 'sizes::']);
    $output = is_string($options['output'] ?? null) ? $options['output'] : null;
    $samples = is_numeric($options['samples'] ?? null) ? (int) $options['samples'] : 5;
    $only = is_string($options['only'] ?? null)
        ? explode(',', $options['only'])
        : ['lifecycle', 'unused', 'injector', 'reflection_cache'];
    $families = is_string($options['families'] ?? null)
        ? explode(',', $options['families'])
        : ['graph_autowire', 'graph_explicit', 'realistic'];
    $sizes = is_string($options['sizes'] ?? null)
        ? array_map('intval', explode(',', $options['sizes']))
        : bench_fixture_graph_sizes();

    gc_disable();
    $results = bench_collect_results($samples, $only, $families, $sizes);
    $envelope = [
        'meta' => bench_meta($samples, ['mode' => 'single']),
        'results' => $results,
    ];

    if ($output !== null) {
        bench_write_json($output, $envelope);
        fwrite(STDERR, "Wrote {$output}\n");
    }

    $meta = $envelope['meta'];
    echo "assertions={$meta['ini']['zend.assertions']} opcache_cli={$meta['ini']['opcache.enable_cli']}\n";
    bench_print_results($results);
}
