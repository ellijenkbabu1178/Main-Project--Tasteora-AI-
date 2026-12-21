<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

/*
|--------------------------------------------------------------------------
| Tasteora AI
| Ratings and Reviews REST API
| Master Regression Test Runner
|--------------------------------------------------------------------------
*/

$projectRoot = dirname(__DIR__);

$startTime = microtime(true);

/*
|--------------------------------------------------------------------------
| Test suite configuration
|--------------------------------------------------------------------------
*/

$suites = [

    'Service contract' =>
        'tests/api/test-rating-review-service-contract.php',

    'Controller implementation' =>
        'tests/api/test-rating-review-controller.php',

    'Create rating' =>
        'tests/api/test-create-rating.php',

    'Update rating' =>
        'tests/api/test-update-rating.php',

    'Delete rating' =>
        'tests/api/test-delete-rating.php',

    'Public reviews' =>
        'tests/api/test-public-reviews.php',

    'Personal ratings' =>
        'tests/api/test-personal-ratings.php',

    'Rating statistics' =>
        'tests/api/test-rating-statistics.php',

    'Recipe rankings' =>
        'tests/api/test-recipe-rankings.php',

    'Route registration' =>
        'tests/api/test-rating-review-routes.php',

    'Authentication and security' =>
        'tests/api/test-rating-review-security.php',

    'HTTP integration' =>
        'tests/api/test-rating-review-api.php'
];

$results = [];

$passedSuites = 0;
$failedSuites = 0;

$totalPassedAssertions = 0;
$totalFailedAssertions = 0;

/*
|--------------------------------------------------------------------------
| Environment verification
|--------------------------------------------------------------------------
*/

echo "========================================\n";
echo "TASTEORA AI\n";
echo "RATING API MASTER REGRESSION TESTS\n";
echo "========================================\n";

echo "PHP version: " . PHP_VERSION . PHP_EOL;

echo "PHP executable: " .
    PHP_BINARY . PHP_EOL;

echo "Expected suites: " .
    count($suites) . PHP_EOL;

echo "Started: " .
    date(DATE_ATOM) . PHP_EOL;

if (!extension_loaded('pdo_mysql')) {

    echo "[FAIL] PDO MySQL extension missing.\n";

    exit(1);
}

if (!extension_loaded('curl')) {

    echo "[FAIL] PHP cURL extension missing.\n";

    exit(1);
}

if (!function_exists('exec')) {

    echo "[FAIL] PHP exec function unavailable.\n";

    exit(1);
}

/*
|--------------------------------------------------------------------------
| Verify all test files before execution
|--------------------------------------------------------------------------
*/

echo "\nVERIFYING TEST FILES\n";
echo "----------------------------------------\n";

$missingFiles = [];

foreach ($suites as $name => $relativePath) {

    $path = $projectRoot .
        DIRECTORY_SEPARATOR .
        $relativePath;

    if (!is_file($path)) {

        echo "[FAIL] Missing: {$relativePath}\n";

        $missingFiles[] = $relativePath;

    } else {

        echo "[PASS] Found: {$relativePath}\n";
    }
}

if ($missingFiles !== []) {

    echo "\nMissing test files: " .
        count($missingFiles) . PHP_EOL;

    echo "Regression testing stopped.\n";

    exit(1);
}

/*
|--------------------------------------------------------------------------
| Syntax validation
|--------------------------------------------------------------------------
*/

echo "\nPHP SYNTAX VALIDATION\n";
echo "----------------------------------------\n";

$sourceFiles = [

    'backend/api/controllers/RatingReviewController.php',

    'backend/api/routes/api.php',

    'backend/services/RatingReviewService.php',

    'backend/models/RatingReview.php',

    'backend/models/RatingStatistics.php',

    'backend/validators/RatingReviewValidator.php',

    'public/api/v1/index.php'
];

$lintFiles = array_unique(
    array_merge(
        $sourceFiles,
        array_values($suites)
    )
);

foreach ($lintFiles as $relativePath) {

    $path = $projectRoot .
        DIRECTORY_SEPARATOR .
        $relativePath;

    if (!is_file($path)) {

        echo "[FAIL] Missing: {$relativePath}\n";

        exit(1);
    }

    $command = escapeshellarg(PHP_BINARY) .
        ' -l ' .
        escapeshellarg($path) .
        ' 2>&1';

    $output = [];
    $exitCode = 0;

    exec(
        $command,
        $output,
        $exitCode
    );

    if ($exitCode !== 0) {

        echo "[FAIL] {$relativePath}\n";

        echo implode(
            PHP_EOL,
            $output
        ) . PHP_EOL;

        exit(1);
    }

    echo "[PASS] {$relativePath}\n";
}

/*
|--------------------------------------------------------------------------
| Execute each test suite in an isolated PHP process
|--------------------------------------------------------------------------
*/

foreach ($suites as $name => $relativePath) {

    echo "\n========================================\n";

    echo "SUITE: {$name}\n";

    echo "========================================\n";

    $suiteStart = microtime(true);

    $path = $projectRoot .
        DIRECTORY_SEPARATOR .
        $relativePath;

    $command = escapeshellarg(PHP_BINARY) .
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

    $report = implode(
        PHP_EOL,
        $output
    );

    echo $report . PHP_EOL;

    /*
    |--------------------------------------------------------------------------
    | Extract assertion totals
    |--------------------------------------------------------------------------
    */

    $passed = null;
    $failed = null;

    if (
        preg_match_all(
            '/^\s*Passed\s*:\s*(\d+)\s*$/mi',
            $report,
            $matches
        )
    ) {

        $passed = (int) end($matches[1]);
    }

    if (
        preg_match_all(
            '/^\s*Failed\s*:\s*(\d+)\s*$/mi',
            $report,
            $matches
        )
    ) {

        $failed = (int) end($matches[1]);
    }

    $duration = round(
        microtime(true) - $suiteStart,
        3
    );

    $validReport =

        $passed !== null &&

        $failed !== null &&

        ($passed + $failed) > 0;

    $suitePassed =

        $exitCode === 0 &&

        $validReport &&

        $failed === 0;

    $totalPassedAssertions += $passed ?? 0;

    $totalFailedAssertions += $failed ?? 0;

    if ($suitePassed) {

        $passedSuites++;

    } else {

        $failedSuites++;
    }

    $results[] = [

        'suite' => $name,

        'passed' => $passed,

        'failed' => $failed,

        'duration' => $duration,

        'exit_code' => $exitCode,

        'status' => $suitePassed
            ? 'PASSED'
            : 'FAILED'
    ];

    echo "\nSuite status: " .
        ($suitePassed ? 'PASSED' : 'FAILED') .
        PHP_EOL;

    echo "Duration: {$duration} seconds\n";

    if (!$validReport) {

        echo "Missing or invalid assertion totals.\n";
    }

    /*
     * Stop after a failed suite.
     * This prevents later tests from running
     * against a potentially inconsistent database.
     */

    if (!$suitePassed) {

        echo "Regression stopped after failure.\n";

        break;
    }
}

/*
|--------------------------------------------------------------------------
| Final summary
|--------------------------------------------------------------------------
*/

echo "\n========================================\n";
echo "MASTER REGRESSION SUMMARY\n";
echo "========================================\n";

foreach ($results as $result) {

    printf(
        "%-32s %-8s %8s sec\n",
        $result['suite'],
        $result['status'],
        $result['duration']
    );
}

$executedSuites = count($results);

$expectedSuites = count($suites);

$duration = round(
    microtime(true) - $startTime,
    3
);

$allPassed =

    $executedSuites === $expectedSuites &&

    $passedSuites === $expectedSuites &&

    $failedSuites === 0 &&

    $totalFailedAssertions === 0;

echo "\nExpected suites   : {$expectedSuites}\n";

echo "Executed suites   : {$executedSuites}\n";

echo "Passed suites     : {$passedSuites}\n";

echo "Failed suites     : {$failedSuites}\n";

echo "Passed assertions : {$totalPassedAssertions}\n";

echo "Failed assertions : {$totalFailedAssertions}\n";

echo "Execution time    : {$duration} seconds\n";

echo "Status            : " .
    ($allPassed ? 'PASSED' : 'INCOMPLETE OR FAILED') .
    PHP_EOL;

echo "========================================\n";

exit($allPassed ? 0 : 1);
