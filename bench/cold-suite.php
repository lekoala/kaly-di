<?php

declare(strict_types=1);

require_once __DIR__ . '/lib.php';

$options = getopt('', ['output::', 'runs::']);
$runs = is_numeric($options['runs'] ?? null) ? max(1, (int) $options['runs']) : 5;
$out = is_string($options['output'] ?? null)
    ? $options['output']
    : bench_repo_root() . '/.tmp/investigation/cold-process.json';

$configs = [
    ['assertions' => '1', 'opcache' => '1'],
    ['assertions' => '1', 'opcache' => '0'],
    ['assertions' => '-1', 'opcache' => '1'],
    ['assertions' => '-1', 'opcache' => '0'],
];
$families = ['graph_autowire', 'graph_explicit', 'realistic'];
$sizes = [10, 50, 200, 500];

function bench_run_cold(string $repo, string $assertions, string $opcache, string $family, int $n): array
{
    $result = bench_capture_process([
        PHP_BINARY,
        '-d',
        'zend.assertions=' . $assertions,
        '-d',
        'opcache.enable_cli=' . $opcache,
        $repo . '/bench/cold-process.php',
        '--family=' . $family,
        '--n=' . $n,
    ]);
    $output = preg_split('/\R/', trim($result['stdout'])) ?: [];
    $lastLine = trim((string) end($output));
    if ($result['exit_code'] !== 0 || $lastLine === '') {
        throw new RuntimeException('Cold process failed: ' . trim($result['stderr']));
    }
    return json_decode($lastLine, true, flags: JSON_THROW_ON_ERROR);
}

$results = [];
foreach ($configs as $config) {
    $key = "assert{$config['assertions']}_opcache{$config['opcache']}";
    $familySizes = $config['assertions'] === '1' && $config['opcache'] === '1'
        ? $sizes
        : [50];
    foreach ($families as $family) {
        foreach ($familySizes as $n) {
            $rawSamples = [];
            for ($i = 0; $i < $runs; $i++) {
                $rawSamples[] = bench_run_cold(bench_repo_root(), $config['assertions'], $config['opcache'], $family, $n);
            }
            $phases = [
                'autoload_ns',
                'fixtures_ns',
                'definition_build_ns',
                'container_create_ns',
                'first_resolution_ns',
                'total_script_ns',
                'peak_mem_bytes',
            ];
            $row = ['family' => $family, 'n' => $n, 'raw_samples' => $rawSamples];
            foreach ($phases as $phase) {
                $row[$phase] = bench_median(array_map(static fn (array $s): float => (float) $s[$phase], $rawSamples));
            }
            $results[$key][$family][(string) $n] = $row;
            fwrite(
                STDERR,
                sprintf(
                    "%s %s N=%d total=%.2fms first=%.3fms\n",
                    $key,
                    $family,
                    $n,
                    $row['total_script_ns'] / 1e6,
                    $row['first_resolution_ns'] / 1e6,
                ),
            );
        }
    }
}

bench_write_json($out, [
    'meta' => bench_meta($runs, ['mode' => 'cold-process']),
    'results' => $results,
]);
echo "Wrote {$out}\n";
