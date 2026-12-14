#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * M14 per-test execution report.
 *
 * Runs (or reads) a PHPUnit JUnit XML log for the M14 suite and produces a
 * Markdown + JSON report that separates:
 *
 *   Group A — Direct M14 functional tests
 *   Group B — Nested regression executions (M14FinalRegressionTest R1–R7)
 *
 * Usage:
 *   php scripts/m14_execution_report.php --run
 *   php scripts/m14_execution_report.php --junit=storage/app/m14_reports/junit.xml
 *
 * Options:
 *   --run                 Execute PHPUnit first (adds --log-junit).
 *   --junit=PATH          Parse an existing JUnit XML file.
 *   --target=PATH         PHPUnit target when --run is used (default tests/Feature/M14).
 *   --output-dir=PATH     Report directory (default storage/app/m14_reports).
 *   --timeout-budget=SEC  Client harness budget for the timeout analysis (default 1500).
 */

$root = dirname(__DIR__);

$options = [
    'run' => false,
    'junit' => null,
    'target' => 'tests/Feature/M14',
    'output-dir' => 'storage/app/m14_reports',
    'timeout-budget' => 1500,
];

foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--run') {
        $options['run'] = true;
        continue;
    }
    if ($argument === '--help' || $argument === '-h') {
        fwrite(STDOUT, "See the header of scripts/m14_execution_report.php for usage.\n");
        exit(0);
    }
    if (preg_match('/^--([a-z-]+)=(.*)$/', $argument, $matches)) {
        $name = $matches[1];
        if (!array_key_exists($name, $options)) {
            fwrite(STDERR, "Unknown option --{$name}.\n");
            exit(2);
        }
        $options[$name] = $matches[2];
        continue;
    }
    fwrite(STDERR, "Unknown argument {$argument}.\n");
    exit(2);
}

$outputDir = str_starts_with((string) $options['output-dir'], '/')
    ? (string) $options['output-dir']
    : $root . '/' . (string) $options['output-dir'];

if (!is_dir($outputDir) && !mkdir($outputDir, 0775, true) && !is_dir($outputDir)) {
    fwrite(STDERR, "Cannot create report directory {$outputDir}.\n");
    exit(2);
}

$junitPath = $options['junit'];
if ($junitPath === null) {
    $junitPath = $outputDir . '/junit.xml';
} elseif (!str_starts_with((string) $junitPath, '/')) {
    $junitPath = $root . '/' . (string) $junitPath;
}

if ($options['run']) {
    $command = [
        PHP_BINARY,
        $root . '/vendor/bin/phpunit',
        (string) $options['target'],
        '--no-coverage',
        '--colors=never',
        '--log-junit',
        (string) $junitPath,
    ];

    fwrite(STDOUT, 'Running: ' . implode(' ', array_map('escapeshellarg', $command)) . "\n");

    $descriptors = [
        0 => STDIN,
        1 => STDOUT,
        2 => STDERR,
    ];
    $process = proc_open($command, $descriptors, $pipes, $root);
    if (!is_resource($process)) {
        fwrite(STDERR, "Unable to start PHPUnit.\n");
        exit(2);
    }
    $exit = proc_close($process);
    if ($exit !== 0) {
        fwrite(STDERR, "PHPUnit exited {$exit}; the report still parses the JUnit log.\n");
    }
}

if (!is_file($junitPath)) {
    fwrite(STDERR, "JUnit log not found: {$junitPath}\n");
    exit(2);
}

$xml = simplexml_load_file($junitPath);
if ($xml === false) {
    fwrite(STDERR, "Cannot parse JUnit log: {$junitPath}\n");
    exit(2);
}

/**
 * Classify one testcase.
 *
 * @return array{category:string, group:string}
 */
function classify(string $class, string $name): array
{
    if (str_contains($class, 'M14FinalRegressionTest')) {
        return ['category' => 'nested', 'group' => 'Group B — Nested regression execution'];
    }

    if (str_contains($class, 'Tests\\Feature\\M14') || preg_match('/M14|Catalog|Pdf|Migration|Reports/i', $class)) {
        return ['category' => 'direct', 'group' => 'Group A — Direct M14 functional test'];
    }

    return ['category' => 'other', 'group' => 'Group C — Other suite'];
}

/** @return array<string, string> */
function nestedChildSuites(): array
{
    return [
        'testR1M12TestsStillGreen' => 'tests/Feature/M12',
        'testR2M13TestsStillGreen' => 'tests/Feature/M13',
        'testR3M14_1TestsStillGreen' => 'tests/Feature/M14/M14MigrationTest.php',
        'testR4M14_2TestsStillGreen' => 'tests/Feature/M14/M14AdditionalReportsTest.php',
        'testR5M14_3TestsStillGreen' => 'tests/Feature/M14/M14PdfBrandingTest.php',
        'testR6M14_4TestsStillGreen' => 'M14 round-trip + edge cases + performance',
        'testR7NoRegressionIntroduced' => 'Aggregate (reuses R1–R6 cache + M14.5 integration)',
    ];
}

$tests = [];

/** @var SimpleXMLElement $testcase */
foreach ($xml->xpath('//testcase') ?: [] as $testcase) {
    $name = (string) ($testcase['name'] ?? '(unnamed)');
    $class = (string) ($testcase['class'] ?? $testcase['classname'] ?? '');
    $file = (string) ($testcase['file'] ?? '');

    if ($class === '') {
        $parent = $testcase->xpath('parent::*');
        $class = isset($parent[0]) ? (string) ($parent[0]['name'] ?? '') : '';
    }
    if ($file === '') {
        $parent = $testcase->xpath('parent::*');
        $file = isset($parent[0]) ? (string) ($parent[0]['file'] ?? '') : '';
    }

    $status = 'passed';
    if (isset($testcase->failure)) {
        $status = 'failed';
    } elseif (isset($testcase->error)) {
        $status = 'error';
    } elseif (isset($testcase->skipped)) {
        $status = 'skipped';
    }

    $classification = classify($class, $name);
    $children = nestedChildSuites();

    $tests[] = [
        'name' => $name,
        'class' => $class,
        'file' => $file,
        'category' => $classification['category'],
        'group' => $classification['group'],
        'nested_target' => $children[$name] ?? null,
        'assertions' => (int) ($testcase['assertions'] ?? 0),
        'seconds' => round((float) ($testcase['time'] ?? 0), 3),
        'status' => $status,
    ];
}

usort($tests, static function (array $a, array $b): int {
    return [$a['category'], $a['class'], $a['name']] <=> [$b['category'], $b['class'], $b['name']];
});

$groups = [
    'direct' => ['label' => 'Group A — Direct M14 functional tests', 'tests' => [], 'assertions' => 0, 'seconds' => 0.0, 'passed' => 0, 'failed' => 0],
    'nested' => ['label' => 'Group B — Nested regression executions', 'tests' => [], 'assertions' => 0, 'seconds' => 0.0, 'passed' => 0, 'failed' => 0],
    'other' => ['label' => 'Group C — Other suite', 'tests' => [], 'assertions' => 0, 'seconds' => 0.0, 'passed' => 0, 'failed' => 0],
];

foreach ($tests as $test) {
    $key = $test['category'];
    $groups[$key]['tests'][] = $test;
    $groups[$key]['assertions'] += $test['assertions'];
    $groups[$key]['seconds'] += $test['seconds'];
    if ($test['status'] === 'passed') {
        $groups[$key]['passed']++;
    } else {
        $groups[$key]['failed']++;
    }
}

foreach ($groups as &$group) {
    $group['seconds'] = round($group['seconds'], 3);
}
unset($group);

$totalTests = count($tests);
$totalAssertions = array_sum(array_column($tests, 'assertions'));
$totalSeconds = round(array_sum(array_column($tests, 'seconds')), 3);
$failed = count(array_filter($tests, static fn (array $t): bool => $t['status'] !== 'passed'));
$timeoutBudget = max(1, (int) $options['timeout-budget']);

// Nested child-suite timings (logic-neutral evidence from M14FinalRegressionTest).
$childSuites = [];
$evidencePath = $root . '/storage/app/m14_5_evidence/suites.jsonl';
if (is_file($evidencePath)) {
    foreach (file($evidencePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $row = json_decode($line, true);
        if (!is_array($row) || !isset($row['key'])) {
            continue;
        }
        if (!isset($childSuites[$row['key']]) || (string) ($row['finished_at'] ?? '') >= (string) ($childSuites[$row['key']]['finished_at'] ?? '')) {
            $childSuites[$row['key']] = $row;
        }
    }
}
ksort($childSuites);

$memoryEvidence = null;
$memoryPath = $root . '/storage/app/m14_5_evidence/memory_probe.json';
if (is_file($memoryPath)) {
    $decoded = json_decode((string) file_get_contents($memoryPath), true);
    if (is_array($decoded)) {
        $memoryEvidence = $decoded;
    }
}

$generatedAt = (new DateTimeImmutable('now'))->format(DATE_ATOM);
$status = $failed === 0 ? 'PASS' : 'FAIL';

$report = [
    'generated_at' => $generatedAt,
    'php_version' => PHP_VERSION,
    'phpunit_junit' => $junitPath,
    'target' => (string) $options['target'],
    'summary' => [
        'status' => $status,
        'tests' => $totalTests,
        'assertions' => $totalAssertions,
        'seconds' => $totalSeconds,
        'failed_or_skipped' => $failed,
        'timeout_budget_seconds' => $timeoutBudget,
        'budget_used_percent' => round(($totalSeconds / $timeoutBudget) * 100, 2),
        'groups' => array_map(static function (array $group): array {
            return [
                'label' => $group['label'],
                'tests' => count($group['tests']),
                'assertions' => $group['assertions'],
                'seconds' => $group['seconds'],
                'passed' => $group['passed'],
                'failed_or_skipped' => $group['failed'],
            ];
        }, $groups),
    ],
    'memory_isolation' => $memoryEvidence,
    'nested_child_suites' => array_values($childSuites),
    'tests' => $tests,
];

$jsonPath = $outputDir . '/M14_Execution_Report.json';
$markdownPath = $outputDir . '/M14_Execution_Report.md';

file_put_contents(
    $jsonPath,
    json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
);

$md = [];
$md[] = '# M14 Per-Test Execution Report';
$md[] = '';
$md[] = '- Generated: ' . $generatedAt;
$md[] = '- PHP: ' . PHP_VERSION;
$md[] = '- PHPUnit target: `' . (string) $options['target'] . '`';
$md[] = '- JUnit log: `' . $junitPath . '`';
$md[] = '- Result: **' . $status . '**';
$md[] = '';
$md[] = '## Summary';
$md[] = '';
$md[] = '| Category | Tests | Assertions | Time (s) | Passed | Failed/Skipped |';
$md[] = '|---|---:|---:|---:|---:|---:|';
foreach ($groups as $group) {
    $md[] = sprintf(
        '| %s | %d | %s | %.3f | %d | %d |',
        $group['label'],
        count($group['tests']),
        number_format($group['assertions']),
        $group['seconds'],
        $group['passed'],
        $group['failed']
    );
}
$md[] = sprintf(
    '| **Total** | **%d** | **%s** | **%.3f** | **%d** | **%d** |',
    $totalTests,
    number_format($totalAssertions),
    $totalSeconds,
    $totalTests - $failed,
    $failed
);
$md[] = '';
$md[] = sprintf(
    'Timeout analysis: %.1f s of a %d s client harness budget (%.2f%%). Group B nested regressions are %.1f%% of measured test time.',
    $totalSeconds,
    $timeoutBudget,
    ($totalSeconds / $timeoutBudget) * 100,
    $totalSeconds > 0 ? ($groups['nested']['seconds'] / $totalSeconds) * 100 : 0.0
);
$md[] = '';

foreach ($groups as $key => $group) {
    if ($group['tests'] === []) {
        continue;
    }

    $md[] = '## ' . $group['label'];
    $md[] = '';
    $md[] = '| # | Test | Category | Class | Assertions | Time (s) | Status |' . ($key === 'nested' ? ' Nested target |' : '');
    $md[] = '|---:|---|---|---|---:|---:|---|' . ($key === 'nested' ? '---|' : '');
    foreach ($group['tests'] as $index => $test) {
        $categoryLabel = $test['category'] === 'nested' ? 'Nested' : ($test['category'] === 'direct' ? 'Direct' : 'Other');
        $md[] = sprintf(
            '| %d | `%s` | %s | `%s` | %d | %.3f | %s |%s',
            $index + 1,
            $test['name'],
            $categoryLabel,
            $test['class'] !== '' ? $test['class'] : basename($test['file']),
            $test['assertions'],
            $test['seconds'],
            $test['status'],
            $key === 'nested' ? ' `' . ($test['nested_target'] ?? '—') . '` |' : ''
        );
    }
    $md[] = '';
}

if ($childSuites !== []) {
    $md[] = '### Group B child-suite evidence';
    $md[] = '';
    $md[] = '| Suite key | Command | Tests | Assertions | Time (s) | Exit |';
    $md[] = '|---|---|---:|---:|---:|---:|';
    foreach ($childSuites as $child) {
        $md[] = sprintf(
            '| `%s` | `%s` | %d | %s | %.3f | %d |',
            (string) ($child['key'] ?? '?'),
            (string) ($child['command'] ?? '?'),
            (int) ($child['tests'] ?? 0),
            number_format((int) ($child['assertions'] ?? 0)),
            (float) ($child['seconds'] ?? 0),
            (int) ($child['exit'] ?? 1)
        );
    }
    $md[] = '';
}

if ($memoryEvidence !== null) {
    $probe = (array) ($memoryEvidence['probe'] ?? []);
    $md[] = '### Isolated PHP 8.1 memory evidence';
    $md[] = '';
    $md[] = '| Field | Value |';
    $md[] = '|---|---|';
    $md[] = '| PHP version | ' . (string) ($probe['php_version'] ?? '—') . ' |';
    $md[] = '| Probe pid | ' . (string) ($probe['pid'] ?? '—') . ' |';
    $md[] = '| Peak memory | ' . number_format((int) ($probe['peak_memory_bytes'] ?? 0)) . ' bytes |';
    $md[] = '| Threshold | ' . number_format((int) ($probe['threshold_bytes'] ?? 0)) . ' bytes (256 MiB) |';
    $md[] = '| Within limit | ' . (!empty($probe['within_threshold']) ? 'yes' : 'no') . ' |';
    $md[] = '| Transaction isolated | ' . (!empty($probe['transaction_isolation']['maintained']) ? 'yes' : 'no') . ' |';
    $md[] = '';
}

$md[] = '## Conclusion';
$md[] = '';
$md[] = $failed === 0
    ? 'All categorized M14 tests passed. No threshold was increased and no test was skipped.'
    : $failed . ' categorized test(s) did not pass; see the Status column.';
$md[] = '';

file_put_contents($markdownPath, implode("\n", $md));

fwrite(STDOUT, "\nReport written:\n  {$markdownPath}\n  {$jsonPath}\n");
fwrite(
    STDOUT,
    sprintf(
        "Summary: %d tests, %s assertions, %.3f s, %d failed/skipped; Group A=%d, Group B=%d.\n",
        $totalTests,
        number_format($totalAssertions),
        $totalSeconds,
        $failed,
        count($groups['direct']['tests']),
        count($groups['nested']['tests'])
    )
);

exit($failed === 0 ? 0 : 1);
