<?php

declare(strict_types=1);

use Kaly\Di\Definitions;

require_once __DIR__ . '/autoload.php';
require __DIR__ . '/lib.php';

$options = getopt('', ['runs:', 'output:']);
$runs = max(1, (int) ($options['runs'] ?? 3));
$output = $options['output'] ?? bench_repo_root() . '/.tmp/autoload.json';
$directory = bench_repo_root() . '/.tmp/autoload-v1';
if (!is_dir($directory)) {
    mkdir($directory, 0777, true);
}

// A width-five tree and 1,000 unused leaves, one PHP file per class.
for ($i = 0; $i < 1500; $i++) {
    $args = [];
    for ($j = 5 * $i + 1; $j <= min(5 * $i + 5, 499); $j++) {
        $args[] = "public S$j \$s$j";
    }
    $body = $args ? 'public function __construct(' . implode(', ', $args) . ') {}' : '';
    $code = "<?php\nnamespace BenchLoad;\nfinal class S$i { $body }\n";
    $file = "$directory/S$i.php";
    if (!is_file($file) || file_get_contents($file) !== $code) {
        file_put_contents($file, $code);
    }
}

$data = ['meta' => bench_meta($runs, ['mode' => 'autoload', 'used' => 500])];
// Older versions only support the default registration policy.
$parameters = (new ReflectionMethod(Definitions::class, 'create'))->getParameters();
$supportsEager = ($parameters[0] ?? null)?->getName() === 'eagerAssertions';
$data['meta']['supports_eager_assertions'] = $supportsEager;
$policies = $supportsEager ? [[1, 1], [1, 0], [-1, 1], [-1, 0]] : [[1, 1], [-1, 1]];
foreach ($policies as [$assertions, $eager]) {
    foreach ([0, 1] as $opcache) {
        foreach ([0, 100, 500, 1000] as $unused) {
            foreach (['autoload', 'preloaded'] as $mode) {
                $key = "assert{$assertions}_eager{$eager}_opcache{$opcache}_{$mode}_unused{$unused}";
                $samples = [];
                for ($i = 0; $i < $runs; $i++) {
                    $child = bench_capture_process([
                        PHP_BINARY, '-d', "zend.assertions=$assertions", '-d', "opcache.enable_cli=$opcache",
                        '-d', 'opcache.file_update_protection=0',
                        __DIR__ . '/autoload-process.php', $directory, $mode, (string) $unused, (string) $eager,
                    ], ['KALY_SRC' => $data['meta']['kaly_src'] ?? '']);
                    if ($child['exit_code'] !== 0) {
                        throw new RuntimeException("$key: " . $child['stderr']);
                    }
                    $sample = json_decode($child['stdout'], true, flags: JSON_THROW_ON_ERROR);
                    if ($sample['opcache'] !== (bool) $opcache) {
                        throw new RuntimeException("OPcache configuration unavailable for $key");
                    }
                    $samples[] = $sample;
                }
                foreach (['fresh', 'reused'] as $cycle) {
                    $rows = array_column($samples, $cycle);
                    foreach (array_keys($rows[0]) as $metric) {
                        $data['medians'][$key][$cycle][$metric] = bench_median(array_column($rows, $metric));
                    }
                }
                $data['samples'][$key] = $samples;
            }
        }
    }
}
bench_write_json($output, $data);
$count = count($data['samples']);
echo "Verified $count configurations x $runs processes x 2 cycles. Wrote $output\n";
