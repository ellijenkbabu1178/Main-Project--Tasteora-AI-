<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

/*
|--------------------------------------------------------------------------
| Tasteora AI - Favourite API Master Regression Runner
|--------------------------------------------------------------------------
*/

$startedAt = microtime(true);

$php = PHP_BINARY;

$testDirectory = __DIR__ . '/api';

$suites = [

    'Service contract' =>
        'test-favourite-service-contract.php',

    'Controller validation' =>
        'test-favourite-controller.php',

    'Add favourite' =>
        'test-add-favourite.php',

    'Remove favourite' =>
        'test-remove-favourite.php',

    'Toggle favourite' =>
        'test-toggle-favourite.php',

    'Retrieve favourites' =>
        'test-retrieve-favourites.php',

    'Favourite summary' =>
        'test-favourite-summary.php',

    'General API routes' =>
        'test-api-routes.php',

    'Favourite routes' =>
        'test-favourite-routes.php',

    'Security verification' =>
        'test-favourite-security.php',

    'HTTP integration' =>
        'test-favourite-api.php'
];

$results = [];

$passedSuites = 0;

$failedSuites = 0;

$totalPassed = 0;

$totalFailed = 0;

$unreportedSuites = 0;

echo "\n";
echo "====================================================\n";
echo "TASTEORA AI - FAVOURITE API MASTER REGRESSION\n";
echo "====================================================\n";

echo "PHP version : " . PHP_VERSION . PHP_EOL;

echo "Test suites : " . count($suites) . PHP_EOL;

echo "Started     : " . date(DATE_ATOM) . PHP_EOL;

/*
|--------------------------------------------------------------------------
| Execute each test in an independent PHP process
|--------------------------------------------------------------------------
*/

foreach ($suites as $label => $filename) {

    echo "\n";
    echo "----------------------------------------------------\n";
    echo "Running: {$label}\n";
    echo "----------------------------------------------------\n";

    $path = $testDirectory . '/' . $filename;

    $suiteStartedAt = microtime(true);

    if (!is_file($path)) {

        echo "[FAIL] Test file not found: {$filename}\n";

        $failedSuites++;

        $results[] = [

            'name' => $label,

            'status' => 'MISSING',

            'passed' => null,

            'failed' => null,

            'duration' => 0
        ];

        continue;
    }

    /*
    |--------------------------------------------------------------------------
    | Validate PHP syntax
    |--------------------------------------------------------------------------
    */

    $lintCommand =

        escapeshellarg($php) .

        ' -l ' .

        escapeshellarg($path) .

        ' 2>&1';

    $lintOutput = [];

    $lintExitCode = 0;

    exec(

        $lintCommand,

        $lintOutput,

        $lintExitCode
    );

    if ($lintExitCode !== 0) {

        echo "[FAIL] PHP syntax validation failed.\n";

        echo implode(PHP_EOL, $lintOutput);

        echo PHP_EOL;

        $failedSuites++;

        $results[] = [

            'name' => $label,

            'status' => 'SYNTAX ERROR',

            'passed' => null,

            'failed' => null,

            'duration' =>
                microtime(true) - $suiteStartedAt
        ];

        continue;
    }

    /*
    |--------------------------------------------------------------------------
    | Execute test suite
    |--------------------------------------------------------------------------
    */

    $command =

        escapeshellarg($php) .

        ' ' .

        escapeshellarg($path) .

        ' 2>&1';

    $output = [];

    $exitCode = 0;

    exec(

        $command,

        $output,

        $exitCode
    );

    $report = implode(PHP_EOL, $output);

    echo $report . PHP_EOL;

    /*
    |--------------------------------------------------------------------------
    | Extract assertion totals
    |--------------------------------------------------------------------------
    */

    $suitePassed = null;

    $suiteFailed = null;

    if (preg_match_all(

        '/^\s*Passed\s*:\s*(\d+)\s*$/mi',

        $report,

        $passedMatches

    )) {

        $suitePassed = (int) end(
            $passedMatches[1]
        );
    }

    if (preg_match_all(

        '/^\s*Failed\s*:\s*(\d+)\s*$/mi',

        $report,

        $failedMatches

    )) {

        $suiteFailed = (int) end(
            $failedMatches[1]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Determine suite result
    |--------------------------------------------------------------------------
    */

    $hasFailureMarker = preg_match(

        '/^\s*\[FAIL\]/mi',

        $report

    ) === 1;

    $hasFailedStatus = preg_match(

        '/^\s*Status\s*:\s*FAILED\s*$/mi',

        $report

    ) === 1;

    $hasAssertionTotals =

        $suitePassed !== null &&

        $suiteFailed !== null;

    $successful =

        $exitCode === 0 &&

        !$hasFailureMarker &&

        !$hasFailedStatus &&

        $hasAssertionTotals &&

        $suiteFailed === 0 &&

        $suitePassed > 0;

    if ($hasAssertionTotals) {

        $totalPassed += $suitePassed;

        $totalFailed += $suiteFailed;

    } else {

        $unreportedSuites++;
    }

    $duration =

        microtime(true) - $suiteStartedAt;

    if ($successful) {

        $passedSuites++;

        $status = 'PASSED';

        echo "\n[SUITE PASS] {$label}\n";

    } else {

        $failedSuites++;

        $status = 'FAILED';

        echo "\n[SUITE FAIL] {$label}\n";

        if (!$hasAssertionTotals) {

            echo "Assertion totals missing.\n";
        }

        echo "Exit code: {$exitCode}\n";
    }

    $results[] = [

        'name' => $label,

        'status' => $status,

        'passed' => $suitePassed,

        'failed' => $suiteFailed,

        'duration' => $duration
    ];
}

/*
|--------------------------------------------------------------------------
| Final regression summary
|--------------------------------------------------------------------------
*/

echo "\n";
echo "====================================================\n";
echo "FAVOURITE API MASTER REGRESSION RESULTS\n";
echo "====================================================\n";

printf(

    "%-26s %-14s %7s %7s %9s\n",

    'Test suite',

    'Status',

    'Passed',

    'Failed',

    'Time'
);

echo str_repeat('-', 69) . PHP_EOL;

foreach ($results as $result) {

    printf(

        "%-26s %-14s %7s %7s %8.2fs\n",

        $result['name'],

        $result['status'],

        $result['passed'] ?? '-',

        $result['failed'] ?? '-',

        $result['duration']
    );
}

echo str_repeat('-', 69) . PHP_EOL;

$duration = microtime(true) - $startedAt;

echo "Total suites          : " .
    count($suites) . PHP_EOL;

echo "Passed suites         : " .
    $passedSuites . PHP_EOL;

echo "Failed suites         : " .
    $failedSuites . PHP_EOL;

echo "Reported assertions   : " .
    ($totalPassed + $totalFailed) . PHP_EOL;

echo "Passed assertions     : " .
    $totalPassed . PHP_EOL;

echo "Failed assertions     : " .
    $totalFailed . PHP_EOL;

echo "Unreported suites     : " .
    $unreportedSuites . PHP_EOL;

echo "Execution time        : " .
    number_format($duration, 2) .
    " seconds\n";

$successful =

    $passedSuites === count($suites) &&

    $failedSuites === 0 &&

    $totalFailed === 0 &&

    $unreportedSuites === 0;

echo "Final status          : " .

    ($successful ? 'PASSED' : 'FAILED') .

    PHP_EOL;

echo "====================================================\n";

exit($successful ? 0 : 1);
