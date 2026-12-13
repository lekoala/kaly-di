<?php

declare(strict_types=1);

use Kaly\Di\CircularReferenceException;
use Kaly\Di\Definitions;
use Kaly\Tests\Mocks\TestObject;

require dirname(__DIR__) . '/_bootstrap.php';

if (ini_get('zend.assertions') !== '-1') {
    throw new RuntimeException('Assertions must be disabled');
}

// Load the class first: PHP class names are case-insensitive, while the
// Composer PSR-4 path lookup is case-sensitive on this filesystem.
class_exists(TestObject::class);

// Assertions reject this non-canonical namespaced target spelling during
// development. Production must still guard resolution unconditionally instead
// of recursing without bound when the spelling canonicalizes back to the alias.
$definitions = Definitions::create()->alias(TestObject::class, strtolower(TestObject::class));
$container = $definitions->createContainer();

if (!$container->has(TestObject::class) || !$container->has(strtolower(TestObject::class))) {
    throw new RuntimeException('Canonical spellings do not expose the same alias availability');
}

try {
    $container->get(TestObject::class);
    throw new RuntimeException('Expected a circular reference');
} catch (CircularReferenceException) {
    echo 'ok
';
}
