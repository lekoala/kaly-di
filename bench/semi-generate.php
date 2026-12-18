<?php

declare(strict_types=1);

use Kaly\Di\Definitions;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;

// Only the dispatch process loads this copy. Keep the normal builder, lookup,
// sharing, cycle guard, callbacks and fallback. Never retry a failed constructor.
function semi_patch_container(string $dir, bool $indexed = false): void
{
    $src = getenv('KALY_SRC') ?: bench_repo_root() . '/src';
    $code = file_get_contents("$src/Container.php");
    if ($indexed) {
        // Only exact, known concrete names. Definitions (including aliases)
        // have already won, and alternative spellings still use Kaly.
        $lookup = '            $class = ReflectionCache::canonicalName($id);';
        $code = str_replace($lookup, <<<'PHP'
            if (isset($this->known[$id])) {
                return $id;
            }
PHP
            . "\n" . $lookup, $code, $matches);
        if ($matches !== 1) {
            throw new RuntimeException('Review the benchmark lookup patch.');
        }
    }
    $hook = <<<'PHP'
        if ($this->definitions->allParametersFor($class, $id) === []) {
            $instance = ($this->plan)($class, $this);
            if ($instance !== null) {
                return $instance;
            }
        }

PHP;
    $anchor = '        if (!class_exists($class)) {';
    $code = str_replace($anchor, $hook . "\n" . $anchor, $code, $hooks);
    $code = str_replace(
        '__construct(?Definitions $definitions = null)',
        '__construct(?Definitions $definitions, private readonly Closure $plan, private readonly array $known = [])',
        $code,
        $constructors,
    );
    if ($hooks !== 1 || $constructors !== 1) {
        throw new RuntimeException('Container changed, review the benchmark patch.');
    }
    semi_load($dir, $indexed ? 'IndexedContainer' : 'Container', $code);
}

function semi_load(string $dir, string $name, string $code): void
{
    $path = "$dir/$name.php";
    if (!is_file($path) || file_get_contents($path) !== $code) {
        file_put_contents($path, $code);
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($path, true);
        }
    }
    require $path;
}

// The generated expression depends only on the constructor, never on a binding.
function semi_expression(ReflectionClass $class): ?string
{
    if (!$class->isInstantiable() || $class->isInternal()) {
        return null;
    }
    $args = [];
    foreach ($class->getConstructor()?->getParameters() ?? [] as $param) {
        $type = $param->getType();
        if (!$type instanceof ReflectionNamedType || $type->isBuiltin() || $type->allowsNull()
            || $param->isOptional() || $param->isVariadic() || $param->isPassedByReference()
            || in_array($type->getName(), ['self', 'parent'], true)) {
            return null;
        }
        $args[] = $param->name . ': $c->get(\\' . $type->getName() . '::class)';
    }
    return "new \\{$class->name}(" . implode(', ', $args) . ')';
}

// Fixture adapter. Each concrete class exports at most one interface. The
// original realistic factories are simple "new" expressions with typed gets.
function semi_services(string $root, int $n, Definitions $defs): Generator
{
    $ns = (new ReflectionClass($root))->getNamespaceName();
    $mixed = str_ends_with($root, '\\C0');
    for ($i = 0; $i < $n; ++$i) {
        $short = !$mixed ? "S$i" : ($i === $n - 1 ? 'Clock' : "C$i");
        $class = new ReflectionClass("$ns\\$short");
        $id = $class->getInterfaceNames()[0] ?? $class->name;
        $alias = $defs->aliasFor($id) !== null ? $id : null;
        yield [$alias === null ? $id : $class->name, $class, $alias];
    }
}

function semi_generate(string $dir, array $workload, int $n, bool $dispatch, bool $indexed = false): Closure
{
    $defs = $workload['makeDefinitions']();
    $ns = (new ReflectionClass($workload['root']))->getNamespaceName();
    $name = $ns . ($dispatch ? '\\constructService' : '\\factoryDefinitions');
    $code = "<?php\n\ndeclare(strict_types=1);\n\nnamespace $ns;\n\nuse Kaly\\Di\\{Container, Definitions};\n\n";
    $known = [];
    $code .= $dispatch
        ? "function constructService(string \$class, Container \$c): ?object\n{\n    return match (\$class) {\n"
        : "function factoryDefinitions(): Definitions\n{\n    \$d = Definitions::create();\n";
    foreach (semi_services($workload['root'], $n, $defs) as [$id, $class, $alias]) {
        $expr = semi_expression($class);
        if ($dispatch) {
            if ($expr !== null) {
                $code .= "        \\{$class->name}::class => $expr,\n";
                $known[] = "    \\{$class->name}::class => true,";
            }
            continue;
        }
        if ($alias !== null) {
            $code .= "    \$d->alias(\\$alias::class, \\$id::class);\n";
        }
        $params = $defs->allParametersFor($class->name, $id);
        if ($params !== []) {
            $code .= "    \$d->parameters(\\$id::class, ..." . var_export($params, true) . ");\n";
        } elseif ($expr !== null) {
            $code .= "    \$d->factory(\\$id::class, static fn (Container \$c) => $expr);\n";
        }
    }
    $code .= $dispatch ? "        default => null,\n    };\n}\n" : "    return \$d;\n}\n";
    if ($indexed) {
        $code .= "\nconst CONSTRUCTIBLE = [\n" . implode("\n", $known) . "\n];\n";
    }
    semi_load($dir, str_replace('\\', '-', $name) . ($indexed ? '-indexed' : ''), $code);
    return $name(...);
}

function semi_symfony(string $dir, array $workload, int $n, bool $public): string
{
    $root = $workload['root'];
    $defs = $workload['makeDefinitions']();
    $builder = new ContainerBuilder();
    foreach (semi_services($root, $n, $defs) as [$id, $class, $alias]) {
        if ($alias !== null) {
            $builder->setAlias($alias, $id)->setPublic($public);
        }
        $params = $defs->allParametersFor($class->name, $id);
        $args = [];
        foreach ($class->getConstructor()?->getParameters() ?? [] as $param) {
            $args[] = $params[$param->name] ?? new Reference($param->getType()->getName());
        }
        $builder->register($id, $class->name)->setArguments($args)->setPublic($public || $id === $root);
    }
    $builder->compile();
    $name = 'Symfony' . ($public ? 'Public' : 'Private') . str_replace('\\', '', $root);
    semi_load($dir, $name, (new PhpDumper($builder))->dump(['class' => $name]));
    return $name;
}
