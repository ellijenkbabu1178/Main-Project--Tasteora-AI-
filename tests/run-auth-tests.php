<?php

// ==========================================
// TASTEORA AI AUTHENTICATION TEST RUNNER
// ==========================================

if (PHP_SAPI !== 'cli') {

    http_response_code(403);

    exit('CLI access only.');
}

$startTime = microtime(true);

$testFiles = [

    'test-password-security.php',

    'test-user-registration.php',

    'test-user-login.php',

    'test-session.php',

    'test-logout.php',

    'test-permissions.php',

    'test-auth-middleware.php',

    'test-profile.php',

    'test-password-change.php',

    'test-auth-integration.php'
];

$passedSuites = 0;
$failedSuites = 0;

$totalPassed = 0;
$totalFailed = 0;

$suiteResults = [];

echo PHP_EOL;

echo "==========================================" . PHP_EOL;
echo "    TASTEORA AI MASTER AUTH TEST RUNNER   " . PHP_EOL;
echo "==========================================" . PHP_EOL;

foreach ($testFiles as $testFile) {

    echo PHP_EOL;

    echo "------------------------------------------" .
        PHP_EOL;

    echo "Running: " . $testFile . PHP_EOL;

    echo "------------------------------------------" .
        PHP_EOL;

    $filePath = __DIR__ .
        DIRECTORY_SEPARATOR .
        $testFile;

    if (!is_file($filePath)) {

        $failedSuites++;

        $suiteResults[] = [
            'file' => $testFile,
            'status' => 'MISSING',
            'duration' => 0
        ];

        echo "[ERROR] Test file not found." .
            PHP_EOL;

        continue;
    }

    $suiteStart = microtime(true);

    $command =
        escapeshellarg(PHP_BINARY) .
        ' ' .
        escapeshellarg($filePath) .
        ' 2>&1';

    $output = [];
    $exitCode = 0;

    // Run each test in a separate PHP process.

    exec(
        $command,
        $output,
        $exitCode
    );

    foreach ($output as $line) {

        echo $line . PHP_EOL;
    }

    $outputText = implode(
        PHP_EOL,
        $output
    );

    // Extract test summary counts.

    $hasPassedCount = preg_match(
        '/^Passed:\s*(\d+)\s*$/mi',
        $outputText,
        $passedMatch
    ) === 1;

    $hasFailedCount = preg_match(
        '/^Failed:\s*(\d+)\s*$/mi',
        $outputText,
        $failedMatch
    ) === 1;

    $suitePassed = $hasPassedCount
        ? (int) $passedMatch[1]
        : 0;

    $suiteFailed = $hasFailedCount
        ? (int) $failedMatch[1]
        : 0;

    $totalPassed += $suitePassed;
    $totalFailed += $suiteFailed;

    $duration = round(
        microtime(true) - $suiteStart,
        2
    );

    $success =
        $exitCode === 0 &&
        $hasPassedCount &&
        $hasFailedCount &&
        $suitePassed > 0 &&
        $suiteFailed === 0;

    if ($success) {

        $passedSuites++;

        $status = 'PASSED';

    } else {

        $failedSuites++;

        $status = 'FAILED';
    }

    $suiteResults[] = [

        'file' => $testFile,

        'status' => $status,

        'duration' => $duration
    ];
}

// ==========================================
// FINAL TEST REPORT
// ==========================================

echo PHP_EOL;

echo "==========================================" . PHP_EOL;
echo "         AUTHENTICATION TEST REPORT       " . PHP_EOL;
echo "==========================================" . PHP_EOL;

foreach ($suiteResults as $result) {

    echo str_pad(
        $result['file'],
        35
    );

    echo str_pad(
        $result['status'],
        10
    );

    echo $result['duration'] .
        " seconds" .
        PHP_EOL;
}

$executionTime = round(
    microtime(true) - $startTime,
    2
);

echo PHP_EOL;

echo "==========================================" . PHP_EOL;
echo "               FINAL SUMMARY             " . PHP_EOL;
echo "==========================================" . PHP_EOL;

echo "Total test suites: " .
    count($testFiles) .
    PHP_EOL;

echo "Passed suites: " .
    $passedSuites .
    PHP_EOL;

echo "Failed suites: " .
    $failedSuites .
    PHP_EOL;

echo "Reported individual tests: " .
    ($totalPassed + $totalFailed) .
    PHP_EOL;

echo "Individual tests passed: " .
    $totalPassed .
    PHP_EOL;

echo "Individual tests failed: " .
    $totalFailed .
    PHP_EOL;

echo "Execution time: " .
    $executionTime .
    " seconds" .
    PHP_EOL;

echo PHP_EOL;

if (
    $failedSuites === 0 &&
    $passedSuites === count($testFiles)
) {

    echo "ALL AUTHENTICATION TEST SUITES PASSED!" .
        PHP_EOL;

    exit(0);
}

echo "AUTHENTICATION TESTING FAILED." .
    PHP_EOL;

echo "Review the failed test suites." .
    PHP_EOL;

exit(1);