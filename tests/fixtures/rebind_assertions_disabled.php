<?php

declare(strict_types=1);

use Kaly\Di\Definitions;

require dirname(__DIR__) . '/_bootstrap.php';

if (ini_get('zend.assertions') !== '-1') {
    throw new RuntimeException('Assertions must be disabled');
}

$cases = [
    'string' => static fn(Definitions $definitions, string $id, object $replacement) => $definitions->rebind(
        $id,
        'AutoloadProbe\Replacement',
    ),
    'object' => static fn(Definitions $definitions, string $id, object $replacement) => $definitions->rebind(
        $id,
        $replacement,
    ),
    'closure' => static fn(Definitions $definitions, string $id, object $replacement) => $definitions->rebind(
        $id,
        static fn(): stdClass => new stdClass(),
    ),
];

foreach ($cases as $label => $rebind) {
    $id = 'AutoloadProbe\Service_' . $label;
    $definitions = Definitions::create()->instance($id, new stdClass());

    $attempts = [];
    $spy = static function (string $class) use (&$attempts): void {
        if (!str_starts_with($class, 'Kaly\\')) {
            $attempts[] = $class;
        }
    };

    // Prepend the spy so it observes even classes Composer could load.
    spl_autoload_register($spy, true, true);

    try {
        $rebind($definitions, $id, new stdClass());
    } finally {
        spl_autoload_unregister($spy);
    }

    if ($attempts !== []) {
        throw new RuntimeException("{$label} triggered autoload: " . implode(', ', $attempts));
    }
}

echo 'ok
';
