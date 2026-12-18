<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI access only.');
}

$testFiles = [

    'Input Validation' =>
        'test-rating-review-validator.php',

    'Basic Model' =>
        'test-rating-review-model.php',

    'Rating Creation' =>
        'test-rating-review-create.php',

    'Rating Retrieval' =>
        'test-rating-review-read.php',

    'Rating Update' =>
        'test-rating-review-update.php',

    'Rating Deletion' =>
        'test-rating-review-delete.php',

    'Rating Statistics' =>
        'test-rating-review-statistics.php',

    'Authenticated Service Integration' =>
        'test-rating-review-service.php'
];

$passedSuites = 0;
$failedSuites = 0;

$totalPassed = 0;
$totalFailed = 0;

$results = [];

$startTime = microtime(true);

echo "==========================================" . PHP_EOL;
echo " TASTEORA AI RATING REVIEW MASTER TEST " . PHP_EOL;
echo "==========================================" . PHP_EOL;

foreach ($testFiles as $name => $file) {

    echo PHP_EOL;
    echo "Running: " . $name . PHP_EOL;

    $path = __DIR__ . DIRECTORY_SEPARATOR . $file;

    if (!is_file($path)) {

        $failedSuites++;

        $results[] = [
            'name' => $name,
            'status' => 'MISSING',
            'passed' => 0,
            'failed' => 0
        ];

        echo '[ERROR] Test file missing.' . PHP_EOL;

        continue;
    }

    $command =
        escapeshellarg(PHP_BINARY)
        . ' '
        . escapeshellarg($path)
        . ' 2>&1';

    $output = [];
    $exitCode = 1;

    exec(
        $command,
        $output,
        $exitCode
    );

    $text = implode(PHP_EOL, $output);

    echo $text . PHP_EOL;

    $hasPassed = preg_match(
        '/^Passed:\s*(\d+)\s*$/m',
        $text,
        $passedMatches
    ) === 1;

    $hasFailed = preg_match(
        '/^Failed:\s*(\d+)\s*$/m',
        $text,
        $failedMatches
    ) === 1;

    $passed = $hasPassed
        ? (int) $passedMatches[1]
        : 0;

    $failed = $hasFailed
        ? (int) $failedMatches[1]
        : 0;

    $totalPassed += $passed;

    $totalFailed += $failed;

    $success =
        $exitCode === 0 &&
        $hasPassed &&
        $hasFailed &&
        $passed > 0 &&
        $failed === 0;

    if ($success) {

        $passedSuites++;

    } else {

        $failedSuites++;
    }

    $results[] = [
        'name' => $name,
        'status' => $success ? 'PASS' : 'FAIL',
        'passed' => $passed,
        'failed' => $failed
    ];
}

echo PHP_EOL;
echo "==========================================" . PHP_EOL;
echo "            MASTER TEST SUMMARY          " . PHP_EOL;
echo "==========================================" . PHP_EOL;

foreach ($results as $result) {

    printf(
        "%-36s %-8s %d passed, %d failed\n",
        $result['name'],
        $result['status'],
        $result['passed'],
        $result['failed']
    );
}

echo PHP_EOL;

echo "Total suites: "
    . count($testFiles) . PHP_EOL;

echo "Passed suites: "
    . $passedSuites . PHP_EOL;

echo "Failed suites: "
    . $failedSuites . PHP_EOL;

echo "Total passed assertions: "
    . $totalPassed . PHP_EOL;

echo "Total failed assertions: "
    . $totalFailed . PHP_EOL;

echo "Execution time: "
    . round(microtime(true) - $startTime, 2)
    . " seconds" . PHP_EOL;

$success =
    $failedSuites === 0 &&
    $passedSuites === count($testFiles);

echo PHP_EOL;

echo $success
    ? "ALL RATING REVIEW TEST SUITES PASSED!"
    : "ONE OR MORE TEST SUITES FAILED.";

echo PHP_EOL;

exit($success ? 0 : 1);