<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/workloads.php';
require_once __DIR__ . '/benchmark.php';

$options = getopt('', ['full', 'verify', 'help', 'output::', 'samples::']);
$full = array_key_exists('full', $options);
$verify = array_key_exists('verify', $options);
$help = array_key_exists('help', $options);
$output = is_string($options['output'] ?? null) ? $options['output'] : null;
$samples = is_numeric($options['samples'] ?? null) ? max(1, (int) $options['samples']) : 5;

if ($help) {
    echo <<<'TXT'
Usage:
  php bench/run.php [--samples=5] [--output=result.json]
      Quick representative benchmark (default).
  php bench/run.php --full [--samples=5] [--output=result.json]
      Full matrix (assertions x OPcache), cold processes and cache ablations.
  php bench/run.php --verify
      Verify graph/scenario invariants without timing assertions.
  php bench/compare.php baseline.json candidate.json
      Compare two benchmark result files (same environment recommended).

TXT;
    exit(0);
}

if ($verify) {
    require_once __DIR__ . '/verify.php';
    bench_verify();
    exit(0);
}

/**
 * @param list<string> $args
 * @param array<string, string> $ini
 * @return list<string>
 */
function bench_child_command(string $script, array $args, array $ini = []): array
{
    $command = [PHP_BINARY];
    foreach ($ini as $key => $value) {
        $command[] = '-d';
        $command[] = $key . '=' . $value;
    }
    $command[] = bench_repo_root() . '/bench/' . $script;
    foreach ($args as $arg) {
        $command[] = $arg;
    }
    return $command;
}

/**
 * @param list<string> $args
 * @param array<string, string> $ini
 * @param array<string, string> $env
 */
function bench_run_child(string $script, array $args, array $ini = [], array $env = []): void
{
    $result = bench_capture_process(bench_child_command($script, $args, $ini), $env);
    if ($result['exit_code'] !== 0) {
        $details = trim($result['stdout'] . "\n" . $result['stderr']);
        throw new RuntimeException(
            "Benchmark child failed ({$result['exit_code']}): {$script}"
            . ($details !== '' ? "\n{$details}" : ''),
        );
    }
}

/**
 * @param list<string> $args
 * @param array<string, string> $ini
 * @param array<string, string> $env
 */
function bench_capture_child(string $script, array $args, array $ini = [], array $env = []): string
{
    $result = bench_capture_process(bench_child_command($script, $args, $ini), $env);
    if ($result['exit_code'] !== 0) {
        $details = trim($result['stdout'] . "\n" . $result['stderr']);
        throw new RuntimeException(
            "Benchmark child failed ({$result['exit_code']}): {$script}"
            . ($details !== '' ? "\n{$details}" : ''),
        );
    }
    return trim($result['stdout']);
}

/**
 * @return array<string, mixed>
 */
function bench_read_json(string $path): array
{
    if (!is_file($path)) {
        throw new RuntimeException("Missing benchmark output: {$path}");
    }
    return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
}

gc_disable();

if (!$full) {
    $results = bench_collect_results(
        $samples,
        ['lifecycle', 'unused', 'injector', 'reflection_cache'],
        ['graph_autowire', 'graph_explicit', 'realistic'],
        bench_fixture_graph_sizes(),
    );
    $envelope = [
        'meta' => bench_meta($samples, ['mode' => 'quick']),
        'results' => $results,
    ];
    if ($output !== null) {
        bench_write_json($output, $envelope);
        echo "Wrote {$output}\n";
    }
    bench_print_results($results);
    exit(0);
}

$tmpDir = bench_repo_root() . '/.tmp/bench/full-' . getmypid() . '-' . bin2hex(random_bytes(4));
if (!is_dir($tmpDir)) {
    mkdir($tmpDir, 0777, true);
}

$matrix = [];
$configs = [
    ['assertions' => '1', 'opcache' => '1'],
    ['assertions' => '1', 'opcache' => '0'],
    ['assertions' => '-1', 'opcache' => '1'],
    ['assertions' => '-1', 'opcache' => '0'],
];
foreach ($configs as $config) {
    $key = "assert{$config['assertions']}_opcache{$config['opcache']}";
    fwrite(STDERR, "full matrix {$key}\n");
    $path = $tmpDir . "/matrix-{$key}.json";
    bench_run_child(
        'benchmark.php',
        ['--samples=' . $samples, '--output=' . $path],
        ['zend.assertions' => $config['assertions'], 'opcache.enable_cli' => $config['opcache']],
    );
    $matrix[$key] = bench_read_json($path);
}

fwrite(STDERR, "full cold processes\n");
$coldPath = $tmpDir . '/cold-process.json';
bench_run_child(
    'cold-suite.php',
    ['--runs=' . $samples, '--output=' . $coldPath],
    ['zend.assertions' => '1', 'opcache.enable_cli' => '1'],
);
$cold = bench_read_json($coldPath);

$ablations = [];
foreach (['baseline', 'names', 'reflection', 'hierarchy', 'all'] as $family) {
    fwrite(STDERR, "full ablation {$family}\n");
    $env = [];
    if ($family !== 'baseline') {
        $env['KALY_SRC'] = bench_capture_child('create-ablation.php', [$family]);
    }
    $path = $tmpDir . "/ablation-{$family}.json";
    bench_run_child(
        'benchmark.php',
        [
            '--samples=' . $samples,
            '--only=lifecycle,injector',
            '--families=graph_autowire,realistic',
            '--sizes=50,200',
            '--output=' . $path,
        ],
        ['zend.assertions' => '1', 'opcache.enable_cli' => '1'],
        $env,
    );
    $ablations[$family] = bench_read_json($path);
}

$envelope = [
    'meta' => bench_meta($samples, ['mode' => 'full']),
    'results' => [
        'matrix' => $matrix,
        'cold_process' => $cold,
        'ablations' => $ablations,
    ],
];

foreach (glob($tmpDir . '/*') ?: [] as $file) {
    unlink($file);
}
rmdir($tmpDir);

if ($output !== null) {
    bench_write_json($output, $envelope);
    echo "Wrote {$output}\n";
} else {
    echo "Full benchmark complete (use --output=... to save the detailed JSON).\n";
}
