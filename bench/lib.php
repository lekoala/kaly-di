<?php

declare(strict_types=1);

const BENCH_SCHEMA = 'kaly-di-benchmark';
const BENCH_PROTOCOL_VERSION = '1';

function bench_repo_root(): string
{
    return dirname(__DIR__);
}

function bench_git(string $args): ?string
{
    $output = [];
    $code = 0;
    exec('git -C ' . escapeshellarg(bench_repo_root()) . ' ' . $args . ' 2>/dev/null', $output, $code);
    if ($code !== 0) {
        return null;
    }
    return trim(implode("\n", $output));
}

function bench_tree_sha256(string $directory): ?string
{
    if (!is_dir($directory)) {
        return null;
    }
    $root = rtrim($directory, '/\\');
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    );
    foreach ($iterator as $file) {
        if ($file->isFile()) {
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            $files[$relative] = $file->getPathname();
        }
    }
    ksort($files);
    $context = hash_init('sha256');
    foreach ($files as $relative => $path) {
        hash_update($context, $relative . "\0");
        hash_update_file($context, $path);
        hash_update($context, "\0");
    }
    return hash_final($context);
}

function bench_source_tree_sha256(): ?string
{
    return bench_tree_sha256(bench_repo_root() . '/src');
}

/**
 * @param list<string> $command
 * @param array<string, string> $env
 * @return array{exit_code: int, stdout: string, stderr: string}
 */
function bench_capture_process(array $command, array $env = []): array
{
    $environment = $env === [] ? null : array_merge(getenv(), $env);
    $process = proc_open(
        $command,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        bench_repo_root(),
        $environment,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start benchmark child process.');
    }
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [
        'exit_code' => proc_close($process),
        'stdout' => $stdout,
        'stderr' => $stderr,
    ];
}

function bench_library_version(): ?string
{
    $changelog = bench_repo_root() . '/CHANGELOG.md';
    if (!is_file($changelog)) {
        return null;
    }
    $contents = (string) file_get_contents($changelog);
    return preg_match('/^## \[([^\]]+)\]/m', $contents, $matches) === 1 ? $matches[1] : null;
}

/**
 * @param array<string, mixed> $extra
 * @return array<string, mixed>
 */
function bench_meta(int $samples, array $extra = []): array
{
    $profilingExtensions = [];
    foreach (['zendtop', 'xdebug', 'pcov', 'xhprof', 'spx'] as $extension) {
        $profilingExtensions[$extension] = extension_loaded($extension);
    }
    $kalySrc = getenv('KALY_SRC');
    $kalySrc = is_string($kalySrc) && $kalySrc !== '' ? (realpath($kalySrc) ?: $kalySrc) : null;
    $executedSrc = $kalySrc ?? bench_repo_root() . '/src';
    return $extra + [
        'schema' => BENCH_SCHEMA,
        'protocol_version' => BENCH_PROTOCOL_VERSION,
        'source_revision' => bench_git('rev-parse HEAD'),
        'source_tree_sha256' => bench_tree_sha256(bench_repo_root() . '/src'),
        'executed_src_tree_sha256' => bench_tree_sha256($executedSrc),
        'source_dirty' => bench_git('status --porcelain -- src') !== '',
        'library_version' => bench_library_version(),
        'php_version' => PHP_VERSION,
        'php_sapi' => PHP_SAPI,
        'os_family' => PHP_OS_FAMILY,
        'machine' => php_uname('m'),
        'ini' => [
            'zend.assertions' => ini_get('zend.assertions'),
            'assert.exception' => ini_get('assert.exception'),
            'opcache.enable' => ini_get('opcache.enable'),
            'opcache.enable_cli' => ini_get('opcache.enable_cli'),
            'opcache.jit' => ini_get('opcache.jit'),
            'opcache.jit_buffer_size' => ini_get('opcache.jit_buffer_size'),
            'memory_limit' => ini_get('memory_limit'),
        ],
        'profiling_extensions' => $profilingExtensions,
        'kaly_src' => $kalySrc,
        'gc_disabled' => !gc_enabled(),
        'samples' => $samples,
        'timestamp' => date('c'),
    ];
}

function bench_write_json(string $path, array $data): void
{
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}

function bench_format_ns(float $ns): string
{
    return $ns >= 1_000_000
        ? number_format($ns / 1_000_000, 3) . 'ms'
        : ($ns >= 1_000 ? number_format($ns / 1_000, 2) . 'us' : number_format($ns, 1) . 'ns');
}

/**
 * @param array<string, mixed>|float|int $metric
 */
function bench_metric_ns(array|float|int $metric): float
{
    return is_array($metric) ? (float) $metric['ns_per_op'] : (float) $metric;
}

/**
 * @param callable(): int $sample Runs the measured portion and returns elapsed ns.
 * @param int $ops Number of logical operations represented by one sample.
 * @return array{ns_per_op: float, min_ns_per_op: float, max_ns_per_op: float, samples: list<float>, ops_per_sample: int}
 */
function bench_run(callable $sample, int $ops, int $samples = 5, int $warmup = 1): array
{
    for ($i = 0; $i < $warmup; $i++) {
        $sample();
    }
    $values = [];
    for ($i = 0; $i < $samples; $i++) {
        gc_collect_cycles();
        $elapsed = $sample();
        $values[] = $elapsed / $ops;
    }
    $sorted = $values;
    sort($sorted);
    $count = count($sorted);
    $median = $count % 2 === 1
        ? $sorted[intdiv($count, 2)]
        : ($sorted[intdiv($count, 2) - 1] + $sorted[intdiv($count, 2)]) / 2.0;
    return [
        'ns_per_op' => $median,
        'min_ns_per_op' => $sorted[0],
        'max_ns_per_op' => $sorted[$count - 1],
        'samples' => $values,
        'ops_per_sample' => $ops,
    ];
}

/**
 * @param callable $fn
 */
function bench_batch(int $ops, callable $fn): int
{
    $start = hrtime(true);
    for ($i = 0; $i < $ops; $i++) {
        $fn($i);
    }
    return hrtime(true) - $start;
}

function bench_median(array $values): float
{
    sort($values);
    $c = count($values);
    return $c % 2 === 1
        ? $values[intdiv($c, 2)]
        : ($values[intdiv($c, 2) - 1] + $values[intdiv($c, 2)]) / 2.0;
}
