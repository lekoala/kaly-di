<?php

declare(strict_types=1);

/**
 * Creates experiment-local copies of src/ with one or more ReflectionCache
 * metadata families bypassed. Used only for controlled ablations; never
 * written into the working tree's src/.
 */

$root = dirname(__DIR__);
$family = $argv[1] ?? '';
if (!in_array($family, ['names', 'reflection', 'hierarchy', 'all'], true)) {
    fwrite(STDERR, "Usage: php bench/create-ablation.php <names|reflection|hierarchy|all>\n");
    exit(1);
}

$dir = $root . '/.tmp/investigation/ablations/' . $family;
if (is_dir($dir)) {
    // Refresh from source on every invocation.
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($dir);
}
mkdir($dir, 0777, true);
$srcDir = $root . '/src';
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($srcDir, FilesystemIterator::SKIP_DOTS),
);
foreach ($iterator as $file) {
    $relative = substr($file->getPathname(), strlen($srcDir) + 1);
    $target = $dir . '/' . $relative;
    if ($file->isDir()) {
        mkdir($target, 0777, true);
    } else {
        copy($file->getPathname(), $target);
    }
}

$path = $dir . '/ReflectionCache.php';
$code = file_get_contents($path);
if ($code === false) {
    fwrite(STDERR, "Unable to read {$path}\n");
    exit(1);
}

$families = $family === 'all' ? ['names', 'reflection', 'hierarchy'] : [$family];

if (in_array('names', $families, true)) {
    $old = <<<'PHP'
        $key = self::key($name);
        if (array_key_exists($key, self::$names)) {
            return self::$names[$key];
        }
        $trimmed = ltrim($name, '\\');
        if (!class_exists($trimmed) && !interface_exists($trimmed)) {
            return null;
        }
        /** @var class-string $canonical */
        $canonical = (new ReflectionClass($trimmed))->getName();
        return self::$names[$key] = $canonical;
PHP;
    $new = <<<'PHP'
        // ABLATION: names cache bypassed.
        $trimmed = ltrim($name, '\\');
        if (!class_exists($trimmed) && !interface_exists($trimmed)) {
            return null;
        }
        /** @var class-string $canonical */
        return (new ReflectionClass($trimmed))->getName();
PHP;
    $code = str_replace($old, $new, $code, $replaced);
    if ($replaced !== 1) {
        fwrite(STDERR, "Failed to patch names cache\n");
        exit(1);
    }
}

if (in_array('reflection', $families, true)) {
    $old = <<<'PHP'
        $key = self::key($class);
        if (!array_key_exists($key, self::$reflection)) {
            $refl = new ReflectionClass($class);
            $constructor = $refl->getConstructor();
            $params = $constructor ? $constructor->getParameters() : [];
            self::$reflection[$key] = [$refl, $params];
        }

        /** @var array{ReflectionClass<T>, ReflectionParameter[]} */
        return self::$reflection[$key];
PHP;
    $new = <<<'PHP'
        // ABLATION: reflection cache bypassed.
        $refl = new ReflectionClass($class);
        $constructor = $refl->getConstructor();
        $params = $constructor ? $constructor->getParameters() : [];
        /** @var array{ReflectionClass<T>, ReflectionParameter[]} */
        return [$refl, $params];
PHP;
    $code = str_replace($old, $new, $code, $replaced);
    if ($replaced !== 1) {
        fwrite(STDERR, "Failed to patch reflection cache\n");
        exit(1);
    }
}

if (in_array('hierarchy', $families, true)) {
    $oldCheck = <<<'PHP'
        $key = self::key($class);
        if (array_key_exists($key, self::$hierarchy)) {
            return self::$hierarchy[$key];
        }
PHP;
    $code = str_replace($oldCheck, "        // ABLATION: hierarchy cache bypassed.\n", $code, $replaced);
    if ($replaced !== 1) {
        fwrite(STDERR, "Failed to patch hierarchy cache hit\n");
        exit(1);
    }
    $oldReturn = <<<'PHP'
        return self::$hierarchy[$key] = [
            'interfaces' => array_values($interfaces),
            'parents' => array_values($parents),
        ];
PHP;
    $newReturn = <<<'PHP'
        return [
            'interfaces' => array_values($interfaces),
            'parents' => array_values($parents),
        ];
PHP;
    $code = str_replace($oldReturn, $newReturn, $code, $replaced);
    if ($replaced !== 1) {
        fwrite(STDERR, "Failed to patch hierarchy cache store\n");
        exit(1);
    }
}

file_put_contents($path, $code);
echo $dir . "\n";
