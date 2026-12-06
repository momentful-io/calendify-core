<?php

declare(strict_types=1);

// Explicit release-only command. The operator supplies one isolated disposable engine.
if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
    fwrite(
        \STDERR,
        "Set CALENDIFY_TEST_SQL=1 only in the isolated synthetic SQL environment described in docs/contributing.md.\n",
    );
    exit(2);
}
chdir(\dirname(__DIR__));
$directory = '.phpunit.cache/release-sql';
if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
    throw new RuntimeException('Cannot create release results directory.');
}
$tests = [];
foreach (
    new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator('tests/Integration', FilesystemIterator::SKIP_DOTS),
    ) as $file
) {
    if ($file->isFile() && str_ends_with($file->getFilename(), 'Test.php')) {
        $tests[] = $file->getPathname();
    }
}
sort($tests, \SORT_STRING);
if ([] === $tests) {
    throw new RuntimeException('No integration tests were selected.');
}
foreach ($tests as $test) {
    $result = $directory . '/' . str_replace(['/', '.php'],
        ['-', '.xml'],
        substr($test, \strlen('tests/Integration/')),
    );
    $process = proc_open(
        [\PHP_BINARY, '-d', 'memory_limit=512M', 'vendor/bin/phpunit', '--no-progress', '--log-junit', $result, $test],
        [\STDIN, \STDOUT, \STDERR],
        $pipes,
    );
    $exit = \is_resource($process) ? proc_close($process) : 1;
    if (0 !== $exit) {
        exit($exit);
    }
}
