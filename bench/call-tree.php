<?php

declare(strict_types=1);

$path = $argv[1] ?? '';
$rootName = $argv[2] ?? 'Kaly\\Di\\Container::get';
$maxDepth = isset($argv[3]) ? (int) $argv[3] : 6;
$limit = isset($argv[4]) ? (int) $argv[4] : 12;
if ($path === '' || !is_file($path)) {
    fwrite(STDERR, "Usage: php bench/call-tree.php <profile.ztp> [rootFunctionName] [maxDepth] [childLimit]\n");
    exit(1);
}
$data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
$funcs = $data['funcs'];
$nodes = $data['nodes'];
$children = [];
$byId = [];
foreach ($nodes as $node) {
    $byId[$node['id']] = $node;
    $children[$node['parent']][] = $node['id'];
}
$fmtMs = static fn (int $ns): string => number_format($ns / 1_000_000, 3) . 'ms';

// Pick the heaviest occurrence of the requested root function.
$best = null;
foreach ($nodes as $node) {
    $name = $funcs[$node['func']]['name'] ?? '';
    if ($name === $rootName) {
        if ($best === null || $node['incl_ns'] > $best['incl_ns']) {
            $best = $node;
        }
    }
}
if ($best === null) {
    fwrite(STDERR, "Function {$rootName} not found in profile\n");
    exit(1);
}

$fmtNode = static function (array $node) use ($funcs, $fmtMs): string {
    $f = $funcs[$node['func']];
    return sprintf(
        '%s  calls=%d incl=%s self=%s alloc=%s',
        $f['name'],
        $node['calls'],
        $fmtMs($node['incl_ns']),
        $fmtMs($node['self_ns']),
        number_format($node['incl_alloc'] / 1024, 1) . 'KB',
    );
};

$printed = 0;
$printTree = static function (int $nodeId, int $depth, bool $isRoot = false) use (
    &$printTree,
    &$printed,
    $children,
    $byId,
    $maxDepth,
    $limit,
    $fmtNode,
): void {
    if (!isset($byId[$nodeId]) || $printed > 200) {
        return;
    }
    $printed++;
    $node = $byId[$nodeId];
    echo str_repeat('  ', $depth) . $fmtNode($node) . "\n";
    if ($depth >= $maxDepth) {
        return;
    }
    $kids = $children[$nodeId] ?? [];
    usort($kids, static fn (int $a, int $b): int => $byId[$b]['incl_ns'] <=> $byId[$a]['incl_ns']);
    $shown = 0;
    foreach ($kids as $kid) {
        if ($shown >= $limit) {
            break;
        }
        $printTree($kid, $depth + 1);
        $shown++;
    }
};

echo "== call tree {$rootName} in " . basename($path) . " ==\n";
$printTree($best['id'], 0, true);
