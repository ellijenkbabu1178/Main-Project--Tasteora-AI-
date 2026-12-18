<?php

if (PHP_SAPI !== 'cli') {

    http_response_code(403);

    exit('CLI access only.');
}

// ==========================================
// TASTEORA AI FAVOURITE MASTER TEST RUNNER
// ==========================================

$startTime = microtime(true);

$testSuites = [

    'Favourite Validator' =>
        'test-favourite-validator.php',

    'Favourite Model' =>
        'test-favourite-model.php',

    'Favourite Creation' =>
        'test-favourite-add.php',

    'Favourite Retrieval' =>
        'test-favourite-read.php',

    'Favourite Removal' =>
        'test-favourite-remove.php',

    'Favourite Toggle' =>
        'test-favourite-toggle.php',

    'Favourite Service' =>
        'test-favourite-service.php',

    'Favourite Integration' =>
        'test-favourite-integration.php'
];

$results = [];

$totalPassed = 0;

$totalFailed = 0;

$successfulSuites = 0;

$failedSuites = 0;

echo PHP_EOL;

echo "==========================================" .
    PHP_EOL;

echo "  TASTEORA AI FAVOURITE MASTER TEST RUNNER " .
    PHP_EOL;

echo "==========================================" .
    PHP_EOL;

echo "PHP version: " .
    PHP_VERSION . PHP_EOL;

echo "Test suites: " .
    count($testSuites) . PHP_EOL;

// ==========================================
// EXECUTE EACH TEST SUITE
// ==========================================

foreach ($testSuites as $name => $file) {

    echo PHP_EOL;

    echo "==========================================" .
        PHP_EOL;

    echo "RUNNING: " .
        $name . PHP_EOL;

    echo "==========================================" .
        PHP_EOL;

    $filePath = __DIR__ . '/' . $file;

    if (!is_file($filePath)) {

        echo '[ERROR] Test file not found: ' .
            $file . PHP_EOL;

        $failedSuites++;

        $results[] = [
            'name' => $name,
            'passed' => 0,
            'failed' => 0,
            'status' => 'MISSING',
            'duration' => 0
        ];

        continue;
    }

    $suiteStart = microtime(true);

    $command =
        escapeshellarg(PHP_BINARY) .
        ' ' .
        escapeshellarg($filePath) .
        ' 2>&1';

    $output = [];

    $exitCode = 1;

    exec(
        $command,
        $output,
        $exitCode
    );

    $outputText = implode(
        PHP_EOL,
        $output
    );

    echo $outputText . PHP_EOL;

    // Extract test results.

    $hasPassedCount = preg_match(
        '/^Passed:\s*(\d+)\s*$/m',
        $outputText,
        $passedMatches
    ) === 1;

    $hasFailedCount = preg_match(
        '/^Failed:\s*(\d+)\s*$/m',
        $outputText,
        $failedMatches
    ) === 1;

    $passed = $hasPassedCount
        ? (int) $passedMatches[1]
        : 0;

    $failed = $hasFailedCount
        ? (int) $failedMatches[1]
        : 0;

    $duration =
        microtime(true) - $suiteStart;

    $success =
        $exitCode === 0 &&
        $hasPassedCount &&
        $hasFailedCount &&
        $failed === 0 &&
        $passed > 0;

    if ($success) {

        $successfulSuites++;

        $status = 'PASSED';

    } else {

        $failedSuites++;

        $status = 'FAILED';
    }

    $totalPassed += $passed;

    $totalFailed += $failed;

    $results[] = [
        'name' => $name,
        'passed' => $passed,
        'failed' => $failed,
        'status' => $status,
        'duration' => $duration
    ];
}

// ==========================================
// FINAL SUMMARY
// ==========================================

echo PHP_EOL;

echo "==========================================" .
    PHP_EOL;

echo "         FAVOURITE TEST SUMMARY          " .
    PHP_EOL;

echo "==========================================" .
    PHP_EOL;

printf(
    "%-25s %7s %7s %10s %10s\n",
    'Test Suite',
    'Passed',
    'Failed',
    'Status',
    'Time'
);

echo str_repeat('-', 65) . PHP_EOL;

foreach ($results as $result) {

    printf(
        "%-25s %7d %7d %10s %9.2fs\n",
        $result['name'],
        $result['passed'],
        $result['failed'],
        $result['status'],
        $result['duration']
    );
}

echo str_repeat('-', 65) . PHP_EOL;

$executionTime =
    microtime(true) - $startTime;

echo PHP_EOL;

echo "Total test suites: " .
    count($testSuites) . PHP_EOL;

echo "Successful suites: " .
    $successfulSuites . PHP_EOL;

echo "Failed suites: " .
    $failedSuites . PHP_EOL;

echo "Total assertions: " .
    ($totalPassed + $totalFailed) . PHP_EOL;

echo "Passed: " .
    $totalPassed . PHP_EOL;

echo "Failed: " .
    $totalFailed . PHP_EOL;

echo "Execution time: " .
    number_format($executionTime, 2) .
    " seconds" . PHP_EOL;

echo PHP_EOL;

if (
    $failedSuites === 0 &&
    $successfulSuites === count($testSuites) &&
    $totalFailed === 0
) {

    echo "ALL FAVOURITE TEST SUITES PASSED!" .
        PHP_EOL;

    exit(0);
}

echo "ONE OR MORE FAVOURITE TEST SUITES FAILED." .
    PHP_EOL;

exit(1);