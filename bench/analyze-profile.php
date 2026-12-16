<?php

declare(strict_types=1);

$path = $argv[1] ?? '';
if ($path === '' || !is_file($path)) {
    fwrite(STDERR, "Usage: php bench/analyze-profile.php <profile.ztp> [--top=N] [--mode=all|kaly]\n");
    exit(1);
}
$top = 20;
$mode = 'all';
foreach (array_slice($argv, 2) as $arg) {
    if (str_starts_with($arg, '--top=')) {
        $top = (int) substr($arg, 6);
    } elseif (str_starts_with($arg, '--mode=')) {
        $mode = substr($arg, 7);
    }
}

$data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
$meta = $data['meta'];
$funcs = $data['funcs'];

$fmtMs = static fn (int $ns): string => number_format($ns / 1_000_000, 3) . 'ms';
$fmtKb = static fn (int $bytes): string => number_format($bytes / 1024, 1) . 'KB';

echo "== " . basename($path) . " ==\n";
echo sprintf(
    "wall=%s calls=%d peak=%s funcs=%d\n",
    $fmtMs($meta['wall_ns']),
    $meta['total_calls'],
    $fmtKb($meta['peak_mem_bytes']),
    count($funcs),
);

$isKaly = static fn (array $f): bool => str_starts_with($f['name'], 'Kaly\\Di\\');
$isReflectionOrCore = static function (array $f): bool {
    $n = $f['name'];
    return str_starts_with($n, 'Reflection')
        || in_array($n, [
            'array_key_exists', 'array_map', 'array_values', 'array_keys', 'array_diff', 'array_replace',
            'array_filter', 'array_merge', 'array_slice', 'in_array', 'count', 'sort', 'ksort',
            'ltrim', 'strtolower', 'strcasecmp', 'str_contains', 'str_starts_with', 'implode', 'sprintf',
            'class_exists', 'interface_exists', 'trait_exists', 'class_implements', 'class_parents', 'is_a',
            'is_object', 'is_string', 'is_array', 'get_debug_type', 'get_class', 'method_exists',
            'preg_match', 'spl_object_id', 'gettype', 'is_callable',
        ], true);
};

$filtered = $funcs;
if ($mode === 'kaly') {
    $filtered = array_values(array_filter($funcs, $isKaly));
} elseif ($mode === 'focus') {
    $filtered = array_values(array_filter($funcs, static fn (array $f): bool => $isKaly($f) || $isReflectionOrCore($f)));
}

$bySelf = $filtered;
usort($bySelf, static fn (array $a, array $b): int => $b['self_ns'] <=> $a['self_ns']);
echo "-- top {$top} by self time --\n";
foreach (array_slice($bySelf, 0, $top) as $f) {
    echo sprintf(
        "%10s self %10s incl %8dx %9s self-alloc %s:%d\n",
        $fmtMs($f['self_ns']),
        $fmtMs($f['incl_ns']),
        $f['calls'],
        $fmtKb($f['self_alloc']),
        basename($f['file']),
        $f['line'],
    ) . "  {$f['name']}\n";
}

$byCalls = $filtered;
usort($byCalls, static fn (array $a, array $b): int => $b['calls'] <=> $a['calls']);
echo "-- top {$top} by calls --\n";
foreach (array_slice($byCalls, 0, $top) as $f) {
    echo sprintf(
        "%9dx self %10s incl %10s alloc %s  %s\n",
        $f['calls'],
        $fmtMs($f['self_ns']),
        $fmtMs($f['incl_ns']),
        $fmtKb($f['incl_alloc']),
        $f['name'],
    );
}

$byAlloc = $filtered;
usort($byAlloc, static fn (array $a, array $b): int => $b['self_alloc'] <=> $a['self_alloc']);
echo "-- top {$top} by self allocation --\n";
foreach (array_slice($byAlloc, 0, $top) as $f) {
    if ($f['self_alloc'] === 0) {
        break;
    }
    echo sprintf(
        "%9s self-alloc %10s incl-alloc %8dx  %s\n",
        $fmtKb($f['self_alloc']),
        $fmtKb($f['incl_alloc']),
        $f['calls'],
        $f['name'],
    );
}

$byInclAlloc = $filtered;
usort($byInclAlloc, static fn (array $a, array $b): int => $b['incl_alloc'] <=> $a['incl_alloc']);
echo "-- top {$top} by inclusive allocation --\n";
foreach (array_slice($byInclAlloc, 0, $top) as $f) {
    echo sprintf(
        "%10s incl-alloc %10s self-alloc %8dx  %s\n",
        $fmtKb($f['incl_alloc']),
        $fmtKb($f['self_alloc']),
        $f['calls'],
        $f['name'],
    );
}
