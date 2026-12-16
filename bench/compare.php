<?php

declare(strict_types=1);

require_once __DIR__ . '/lib.php';

/**
 * @param array<string, mixed> $data
 */
function bench_compare_load(string $path): array
{
    if (!is_file($path)) {
        throw new RuntimeException("File not found: {$path}");
    }
    $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($data)) {
        throw new RuntimeException("Invalid JSON object: {$path}");
    }
    return $data;
}

/**
 * @param array<string, mixed> $node
 * @param array<string, float> $metrics
 */
function bench_compare_metrics(array $node, string $path, array &$metrics): void
{
    if (isset($node['ns_per_op']) && is_numeric($node['ns_per_op'])) {
        $metrics[$path] = (float) $node['ns_per_op'];
        return;
    }
    foreach ($node as $key => $value) {
        if (is_array($value)) {
            bench_compare_metrics($value, $path === '' ? (string) $key : "{$path}.{$key}", $metrics);
        }
    }
}

function bench_compare_signed_ns(float $delta): string
{
    return ($delta < 0 ? '-' : '+') . bench_format_ns(abs($delta));
}

try {
    $filter = null;
    $arguments = [];
    for ($i = 1; $i < count($argv); $i++) {
        $arg = $argv[$i];
        if (str_starts_with($arg, '--filter=')) {
            $filter = substr($arg, strlen('--filter='));
        } elseif ($arg === '--filter' && isset($argv[$i + 1])) {
            $filter = $argv[++$i];
        } else {
            $arguments[] = $arg;
        }
    }
    if (count($arguments) !== 2) {
        fwrite(STDERR, "Usage: php bench/compare.php <baseline.json> <candidate.json> [--filter=substring]\n");
        exit(1);
    }
    [$baselinePath, $candidatePath] = $arguments;
    $baseline = bench_compare_load($baselinePath);
    $candidate = bench_compare_load($candidatePath);

    $baselineMeta = $baseline['meta'] ?? [];
    $candidateMeta = $candidate['meta'] ?? [];
    if (($baseline['meta']['schema'] ?? null) !== BENCH_SCHEMA || ($candidate['meta']['schema'] ?? null) !== BENCH_SCHEMA) {
        throw new RuntimeException('Unsupported benchmark schema.');
    }
    if (($baselineMeta['protocol_version'] ?? null) !== ($candidateMeta['protocol_version'] ?? null)) {
        throw new RuntimeException(
            'Incompatible benchmark protocol versions: '
            . (string) ($baselineMeta['protocol_version'] ?? 'unknown') . ' vs '
            . (string) ($candidateMeta['protocol_version'] ?? 'unknown'),
        );
    }

    $envKeys = [
        'php_version',
        'php_sapi',
        'os_family',
        'machine',
        'ini.zend.assertions',
        'ini.assert.exception',
        'ini.opcache.enable',
        'ini.opcache.enable_cli',
        'ini.opcache.jit',
        'ini.opcache.jit_buffer_size',
        'ini.memory_limit',
        'profiling_extensions',
        'gc_disabled',
        'kaly_src',
    ];
    $envValue = static function (array $meta, string $key): string {
        $current = $meta;
        foreach (explode('.', $key) as $part) {
            if (!is_array($current) || !array_key_exists($part, $current)) {
                return 'n/a';
            }
            $current = $current[$part];
        }
        return is_scalar($current) ? (string) $current : json_encode($current);
    };

    echo "== Benchmark comparison ==\n";
    echo 'Baseline metadata : revision=' . ($baselineMeta['source_revision'] ?? 'n/a')
        . ' tree=' . substr((string) ($baselineMeta['source_tree_sha256'] ?? 'n/a'), 0, 16)
        . ' executed=' . substr((string) ($baselineMeta['executed_src_tree_sha256'] ?? 'n/a'), 0, 16)
        . ' library=' . ($baselineMeta['library_version'] ?? 'n/a') . "\n";
    echo 'Candidate metadata: revision=' . ($candidateMeta['source_revision'] ?? 'n/a')
        . ' tree=' . substr((string) ($candidateMeta['source_tree_sha256'] ?? 'n/a'), 0, 16)
        . ' executed=' . substr((string) ($candidateMeta['executed_src_tree_sha256'] ?? 'n/a'), 0, 16)
        . ' library=' . ($candidateMeta['library_version'] ?? 'n/a') . "\n";
    echo 'Protocol: ' . (string) ($baselineMeta['protocol_version'] ?? 'n/a') . "\n";
    echo 'Source clean: baseline=' . (($baselineMeta['source_dirty'] ?? null) ? 'no' : 'yes')
        . ' candidate=' . (($candidateMeta['source_dirty'] ?? null) ? 'no' : 'yes') . "\n";

    $environmentDifferences = [];
    foreach ($envKeys as $key) {
        $before = $envValue($baselineMeta, $key);
        $after = $envValue($candidateMeta, $key);
        if ($before !== $after) {
            $environmentDifferences[] = "{$key}: {$before} -> {$after}";
        }
    }
    if ($environmentDifferences !== []) {
        echo "WARNING: environment differs; absolute comparisons are only reliable within one environment:\n";
        foreach ($environmentDifferences as $difference) {
            echo "  - {$difference}\n";
        }
    } else {
        echo "Environment: matched on recorded runtime fields.\n";
    }

    $baselineMetrics = [];
    $candidateMetrics = [];
    bench_compare_metrics($baseline['results'] ?? [], '', $baselineMetrics);
    bench_compare_metrics($candidate['results'] ?? [], '', $candidateMetrics);
    $paths = array_values(array_unique([...array_keys($baselineMetrics), ...array_keys($candidateMetrics)]));
    sort($paths);
    $paths = array_values(array_filter(
        $paths,
        static fn (string $path): bool => $filter === null || str_contains($path, $filter),
    ));

    if ($paths === []) {
        echo "No matching numeric benchmark metrics found.\n";
        exit(0);
    }

    echo "| Metric | Before | After | Delta abs | Delta % |\n";
    echo "| :--- | ---: | ---: | ---: | ---: |\n";
    $missing = 0;
    foreach ($paths as $path) {
        if (!isset($baselineMetrics[$path], $candidateMetrics[$path])) {
            $missing++;
            $before = isset($baselineMetrics[$path]) ? bench_format_ns($baselineMetrics[$path]) : 'missing';
            $after = isset($candidateMetrics[$path]) ? bench_format_ns($candidateMetrics[$path]) : 'missing';
            echo "| {$path} | {$before} | {$after} | n/a | n/a |\n";
            continue;
        }
        $before = $baselineMetrics[$path];
        $after = $candidateMetrics[$path];
        $delta = $after - $before;
        $percent = $before > 0 ? ($delta / $before) * 100.0 : null;
        $percentText = $percent === null ? 'n/a' : sprintf('%+.2f%%', $percent);
        echo '| ' . $path . ' | ' . bench_format_ns($before) . ' | ' . bench_format_ns($after)
            . ' | ' . bench_compare_signed_ns($delta) . ' | ' . $percentText . " |\n";
    }
    if ($missing > 0) {
        echo "\n{$missing} metric(s) missing from one side; partial comparison only.\n";
    }
    echo "\nInformational output only: no automatic pass/fail verdict and no temporal threshold.\n";
} catch (Throwable $failure) {
    fwrite(STDERR, $failure->getMessage() . "\n");
    exit(1);
}
