<?php

declare(strict_types=1);

/**
 * Generates deterministic benchmark fixtures in .tmp/bench.
 *
 * The generated classes are not performance-logic fixtures: they only provide
 * representative constructor graphs for concrete autowiring, exhaustive
 * explicit self-bindings, realistic mixed configuration and unused services.
 */

function bench_fixture_graph_sizes(): array
{
    return [10, 50, 200, 500];
}

function bench_generate_fixture_code(): string
{
    $code = "<?php\n\ndeclare(strict_types=1);\n";
    foreach (bench_fixture_graph_sizes() as $n) {
        $code .= self_graph_namespace($n);
        $code .= self_realistic_namespace($n);
    }
    return $code;
}

function self_graph_namespace(int $n): string
{
    $ns = "Bench\\G{$n}";
    $out = "\nnamespace {$ns};\n\nuse Kaly\\Di\\Definitions;\n\n";

    for ($i = 0; $i < $n; $i++) {
        $children = [];
        $left = 2 * $i + 1;
        $right = 2 * $i + 2;
        if ($left < $n) {
            $children[] = [$left, "c{$left}"];
        }
        if ($right < $n) {
            $children[] = [$right, "c{$right}"];
        }
        if ($children === []) {
            $out .= "class S{$i} {}\n";
        } else {
            $params = [];
            foreach ($children as [$child, $name]) {
                $params[] = "public S{$child} \${$name}";
            }
            $out .= "class S{$i} { public function __construct(" . implode(', ', $params) . ") {} }\n";
        }
    }

    // Manual, statically typed construction lower bound.
    $out .= "\nfunction manual(): S0 {\n";
    $vars = [];
    for ($i = $n - 1; $i >= 0; $i--) {
        $var = "\$s{$i}";
        $vars[$i] = $var;
        $args = [];
        $left = 2 * $i + 1;
        $right = 2 * $i + 2;
        if ($left < $n) {
            $args[] = $vars[$left];
        }
        if ($right < $n) {
            $args[] = $vars[$right];
        }
        $out .= "    {$var} = new S{$i}(" . implode(', ', $args) . ");\n";
    }
    $out .= "    return \$s0;\n}\n";

    $out .= "\nfunction root(): string { return S0::class; }\n";
    $out .= "function rootRef(): string { return S0::class; }\n";
    $out .= "function definitions(): Definitions {\n    return Definitions::create();\n}\n";
    $out .= "function definitionsExplicit(): Definitions {\n    \$d = Definitions::create();\n";
    for ($i = 0; $i < $n; $i++) {
        $out .= "    \$d->bind(S{$i}::class, S{$i}::class);\n";
    }
    $out .= "    return \$d;\n}\n";
    return $out;
}

function self_realistic_namespace(int $n): string
{
    $ns = "Bench\\R{$n}";
    $nodeCount = $n - 1;
    $out = "\nnamespace {$ns};\n\nuse Kaly\\Di\\Definitions;\nuse Psr\\Container\\ContainerInterface;\n\n";
    $out .= "class Clock {}\n\n";

    $refType = [];
    $factoryCode = [];
    $definitionCalls = [];
    $paramsConfig = [];

    for ($i = 0; $i < $nodeCount; $i++) {
        $kind = $i % 10;
        $children = [];
        $left = 2 * $i + 1;
        $right = 2 * $i + 2;
        if ($left < $nodeCount) {
            $children[] = $left;
        }
        if ($right < $nodeCount) {
            $children[] = $right;
        }
        // References to children depend on the child node kind, not on this one.
        // We resolve them t wo-pass after ref types are known.
    }

    // First pass: kind and exported reference type.
    for ($i = 0; $i < $nodeCount; $i++) {
        $kind = $i % 10;
        if (in_array($kind, [0, 3, 6, 8, 9], true)) {
            $refType[$i] = "C{$i}";
        } else {
            $refType[$i] = "I{$i}";
        }
    }

    // Second pass: declarations and configuration.
    for ($i = 0; $i < $nodeCount; $i++) {
        $kind = $i % 10;
        $children = [];
        $left = 2 * $i + 1;
        $right = 2 * $i + 2;
        if ($left < $nodeCount) {
            $children[] = $left;
        }
        if ($right < $nodeCount) {
            $children[] = $right;
        }
        $params = [];
        $args = [];
        if ($kind === 8) {
            $params[] = 'string $label';
            $params[] = 'int $retries';
            $args[] = "'node{$i}'";
            $args[] = '2';
            $paramsConfig[$i] = true;
        }
        foreach ($children as $child) {
            $params[] = $refType[$child] . " \$c{$child}";
            $args[] = "\$c{$child}";
        }
        $params[] = 'Clock $clock';
        $args[] = '$clock';

        $isInterface = in_array($kind, [1, 2, 4, 5, 7], true);
        if ($isInterface) {
            $out .= "interface I{$i} {}\n";
            $out .= "class C{$i} implements I{$i} { public function __construct(" . implode(', ', $params) . ") {} }\n";
            if ($kind === 2) {
                $definitionCalls[] = "    \$d->alias(I{$i}::class, C{$i}::class);";
            } elseif ($kind === 5) {
                // Factory dependencies are fetched from the container by id.
                $fetchArgs = [];
                if ($kind === 8) {
                    $fetchArgs[] = "'node{$i}'";
                    $fetchArgs[] = '2';
                }
                foreach ($children as $child) {
                    $fetchArgs[] = "\$c->get({$refType[$child]}::class)";
                }
                $fetchArgs[] = "\$c->get(Clock::class)";
                $factoryCode[] = "    \$d->factory(I{$i}::class, static function (ContainerInterface \$c): C{$i} { return new C{$i}(" . implode(', ', $fetchArgs) . "); });";
            } else {
                $definitionCalls[] = "    \$d->bind(I{$i}::class, C{$i}::class);";
            }
        } else {
            $out .= "class C{$i} { public function __construct(" . implode(', ', $params) . ") {} }\n";
            if ($kind === 8) {
                $definitionCalls[] = "    \$d->parameters(C{$i}::class, label: 'node{$i}', retries: 2);";
            }
        }
    }

    // Manual lower bound: one Clock plus every node class directly instantiated.
    $out .= "\nfunction manual(): C0 {\n    \$clock = new Clock();\n";
    for ($i = $nodeCount - 1; $i >= 0; $i--) {
        $kind = $i % 10;
        $children = [];
        $left = 2 * $i + 1;
        $right = 2 * $i + 2;
        if ($left < $nodeCount) {
            $children[] = $left;
        }
        if ($right < $nodeCount) {
            $children[] = $right;
        }
        $args = [];
        if ($kind === 8) {
            $args[] = "'node{$i}'";
            $args[] = '2';
        }
        foreach ($children as $child) {
            $args[] = "\$n{$child}";
        }
        $args[] = '$clock';
        $out .= "    \$n{$i} = new C{$i}(" . implode(', ', $args) . ");\n";
    }
    $out .= "    return \$n0;\n}\n";

    $out .= "\nfunction root(): string { return C0::class; }\n";
    $out .= "function rootRef(): string { return C0::class; }\n";
    $out .= "function definitions(): Definitions {\n    \$d = Definitions::create();\n";
    // Factory definitions need the definition calls plus factory calls. Keep
    // registration order deterministic: all binds/aliases, then factories, then
    // parameters. This also avoids creating closures before the final builder.
    foreach ($definitionCalls as $line) {
        $out .= $line . "\n";
    }
    foreach ($factoryCode as $line) {
        $out .= $line . "\n";
    }
    $out .= "    return \$d;\n}\n";
    return $out;
}

function bench_fixtures_path(): string
{
    $root = dirname(__DIR__);
    $code = bench_generate_fixture_code();
    // Also include unused-service fixtures.
    $unused = "\nnamespace Bench\\Unused;\n\n";
    for ($i = 0; $i < 500; $i++) {
        $unused .= "class U{$i} {}\n";
    }
    $code .= $unused;
    $hash = substr(hash('sha256', $code), 0, 16);
    $dir = $root . '/.tmp/bench';
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    $path = $dir . '/fixtures-' . $hash . '.php';
    if (!is_file($path)) {
        $tmp = $path . '.tmp.' . getmypid();
        file_put_contents($tmp, $code);
        rename($tmp, $path);
    }
    return $path;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $path = bench_fixtures_path();
    echo "Generated fixtures: {$path}\n";
    echo "Size: " . filesize($path) . " bytes\n";
}
