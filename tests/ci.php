<?php

declare(strict_types=1);

// One measured invocation of each fast check; no release/integration/install command.
chdir(\dirname(__DIR__));
$directory = '.phpunit.cache/ci';
if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
    throw new RuntimeException('Cannot create CI results directory.');
}
$commands = [
    'lint' => ['composer', 'lint'],
    'unit-smoke' => ['composer', 'test:ci'],
    'types' => ['composer', 'analyse'],
    'design' => ['composer', 'design:static'],
    'style' => ['composer', 'format-check'],
    'manifest' => ['composer', 'validate', '--strict'],
    'advisories' => ['composer', 'audit', '--locked'],
];
$report = [
    'php' => PHP_VERSION,
    'scope' => 'Database-free selected unit/smoke and static checks; no integration or installation.',
    'steps' => [],
];
$exit = 0;
foreach ($commands as $name => $command) {
    $log = $directory . '/' . $name . '.log';
    $stream = fopen($log, 'w');
    if (false === $stream) {
        throw new RuntimeException('Cannot open CI step log.');
    }
    $started = hrtime(true);
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => $stream, 2 => $stream], $pipes);
    $exit = \is_resource($process) ? proc_close($process) : 1;
    fclose($stream);
    $seconds = round((hrtime(true) - $started) / 1000000000, 3);
    $report['steps'][$name] = ['seconds' => $seconds, 'exit' => $exit, 'command' => $command];
    file_put_contents(
        $directory . '/timings.json',
        json_encode($report, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT) . "\n",
    );
    printf("%s: %.3f s (%s)\n", $name, $seconds, 0 === $exit ? 'pass' : 'fail');
    if (0 !== $exit) {
        echo file_get_contents($log);
        break;
    }
}
exit($exit);
