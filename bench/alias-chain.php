<?php

declare(strict_types=1);

use Kaly\Di\Definitions;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/lib.php';

foreach ([0, 8, 16, 32, 64, 128] as $length) {
    $target = new stdClass();
    $definitions = Definitions::create()->instance('alias0', $target);
    for ($i = 1; $i <= $length; $i++) {
        $definitions->alias("alias$i", 'alias' . ($i - 1));
    }
    $id = "alias$length";
    if ($definitions->createContainer()->get($id) !== $target) {
        throw new RuntimeException("Unexpected target at length $length");
    }
    $metric = bench_run(static function () use ($definitions, $id): int {
        $start = hrtime(true);
        for ($i = 0; $i < 20; $i++) {
            $definitions->createContainer()->get($id);
        }
        return hrtime(true) - $start;
    }, 20);
    printf("%3d aliases  %s\n", $length, bench_format_ns(bench_metric_ns($metric)));
}
