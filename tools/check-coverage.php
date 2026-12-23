<?php

declare(strict_types=1);

/*
 * Fails unless every executable line and method is covered.
 *
 * PHPUnit reports coverage but cannot enforce a minimum.
 *
 * Usage: php tools/check-coverage.php var/clover.xml
 */

$file = $argv[1] ?? 'var/clover.xml';
$report = is_file($file) ? simplexml_load_file($file) : false;

if (false === $report) {
    fwrite(\STDERR, sprintf("Cannot read the coverage report \"%s\".\n", $file));
    exit(2);
}

$statements = 0;
$missed = [];

foreach ($report->xpath('//file') ?? [] as $source) {
    foreach ($source->line as $line) {
        ++$statements;

        if (0 === (int) $line['count']) {
            $missed[] = sprintf('%s:%d', $source['name'], (int) $line['num']);
        }
    }
}

if (0 === $statements) {
    fwrite(\STDERR, "The coverage report is empty.\n");
    exit(2);
}

if ([] !== $missed) {
    fwrite(\STDERR, sprintf("Not covered (%d of %d):\n  %s\n", count($missed), $statements, implode("\n  ", $missed)));
    exit(1);
}

printf("Coverage is 100%% (%d lines and methods).\n", $statements);
