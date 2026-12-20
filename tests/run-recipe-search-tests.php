<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);

$passed = 0;
$failed = 0;

$results = [];

$tests = [

    'Search validator' =>
        'tests/test-recipe-search-validator.php',

    'Search model' =>
        'tests/test-recipe-search-model.php',

    'Keyword search' =>
        'tests/test-recipe-keyword-search.php',

    'Category, region and dietary filters' =>
        'tests/test-recipe-category-region-dietary.php',

    'Difficulty, time and servings' =>
        'tests/test-recipe-difficulty-time-servings.php',

    'Ingredient matching' =>
        'tests/test-recipe-ingredient-matching.php',

    'Combined filters' =>
        'tests/test-recipe-combined-filters.php',

    'Sorting and pagination' =>
        'tests/test-recipe-sorting-pagination.php',

    'Dynamic metadata' =>
        'tests/test-recipe-search-metadata.php',

    'Autocomplete suggestions' =>
        'tests/test-recipe-search-suggestions.php',

    'REST API controller' =>
        'tests/api/test-recipe-search-controller.php',

    'API route registration' =>
        'tests/api/test-api-routes.php',

    'Performance benchmark' =>
        'tests/test-recipe-search-performance.php',

    'Security and HTTP integration' =>
        'tests/api/test-recipe-search-api.php'
];

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "TASTEORA AI - SEARCH REGRESSION TESTS" . PHP_EOL;
echo "========================================" . PHP_EOL;

$startTime = hrtime(true);

foreach ($tests as $name => $relativePath) {

    echo PHP_EOL;
    echo "----------------------------------------" . PHP_EOL;
    echo "Running: {$name}" . PHP_EOL;
    echo "----------------------------------------" . PHP_EOL;

    $path = $root . DIRECTORY_SEPARATOR . $relativePath;

    if (!is_file($path) || filesize($path) === 0) {

        echo "[FAIL] Missing or empty test file: {$relativePath}"
            . PHP_EOL;

        $results[$name] = 'FAILED';
        $failed++;

        continue;
    }

    /*
    |--------------------------------------------------------------------------
    | PHP syntax verification
    |--------------------------------------------------------------------------
    */

    $lintCommand =
        escapeshellarg(PHP_BINARY) .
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

        echo implode(PHP_EOL, $lintOutput) . PHP_EOL;

        $results[$name] = 'SYNTAX FAILED';
        $failed++;

        continue;
    }

    /*
    |--------------------------------------------------------------------------
    | Execute test in a separate PHP process
    |--------------------------------------------------------------------------
    */

    $command =
        escapeshellarg(PHP_BINARY) .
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

    $hasPassedStatus = preg_match(
        '/^\s*Status\s*:\s*PASSED\s*$/mi',
        $report
    ) === 1;

    $hasFailure = preg_match(
        '/^\s*\[FAIL\]/mi',
        $report
    ) === 1;

    $success =
        $exitCode === 0 &&
        $hasPassedStatus &&
        !$hasFailure;

    if ($success) {

        $results[$name] = 'PASSED';
        $passed++;

    } else {

        $results[$name] = 'FAILED';
        $failed++;
    }
}

/*
|--------------------------------------------------------------------------
| Final regression summary
|--------------------------------------------------------------------------
*/

$duration = round(
    (hrtime(true) - $startTime) / 1000000000,
    3
);

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "MASTER REGRESSION SUMMARY" . PHP_EOL;
echo "========================================" . PHP_EOL;

foreach ($results as $name => $status) {

    printf(
        "%-38s %s\n",
        $name,
        $status
    );
}

echo "----------------------------------------" . PHP_EOL;

echo "Total suites : " . count($tests) . PHP_EOL;
echo "Passed       : {$passed}" . PHP_EOL;
echo "Failed       : {$failed}" . PHP_EOL;
echo "Duration     : {$duration} seconds" . PHP_EOL;

echo "Status       : " .
    ($failed === 0 ? 'PASSED' : 'FAILED') .
    PHP_EOL;

echo "========================================" . PHP_EOL;

exit($failed === 0 ? 0 : 1);