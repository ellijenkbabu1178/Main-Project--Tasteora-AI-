<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../backend/config/database.php';

// TEST SUITE CONFIGURATION

$testSuites = [

    'Submission Validator' =>
        'test-submission-validator.php',

    'Submission Model' =>
        'test-submission-model.php',

    'Create Submission' =>
        'test-submission-create.php',

    'Read Submissions' =>
        'test-submission-read.php',

    'Update Submission' =>
        'test-submission-update.php',

    'Withdraw Submission' =>
        'test-submission-withdraw.php',

    'Administrator Moderation' =>
        'test-submission-moderation.php',

    'Approval Preparation' =>
        'test-submission-approval.php',

    'Recipe Rejection' =>
        'test-submission-rejection.php',

    'Recipe Publishing' =>
        'test-submission-publishing.php',

    'Submission Statistics' =>
        'test-submission-statistics.php',

    'Authenticated Submission Service' =>
        'test-submission-service.php'
];

// TEST RUNNER CONFIGURATION

$phpExecutable = PHP_BINARY;

$totalSuites = count($testSuites);

$passedSuites = 0;
$failedSuites = 0;
$skippedSuites = 0;

$totalPassed = 0;
$totalFailed = 0;

$results = [];

$startTime = microtime(true);

// DISPLAY SEPARATOR

function separator(): void
{
    echo str_repeat('=', 70) . PHP_EOL;
}

// DATABASE RECORD COUNTS

function getDatabaseCounts(PDO $pdo): array
{
    $tables = [
        'users',
        'recipes',
        'ingredients',
        'recipe_ingredients',
        'recipe_submissions',
        'favourites',
        'ratings_reviews'
    ];

    $counts = [];

    foreach ($tables as $table) {

        $counts[$table] = (int) $pdo
            ->query(
                "SELECT COUNT(*) FROM `$table`"
            )
            ->fetchColumn();
    }

    return $counts;
}

// EXTRACT TEST ASSERTION COUNTS

function extractTestCounts(
    array $output
): array {

    $text = implode(PHP_EOL, $output);

    $passed = 0;
    $failed = 0;

    $hasPassedSummary = preg_match_all(
        '/^\s*Passed\s*:\s*(\d+)\s*$/mi',
        $text,
        $passedMatches
    );

    $hasFailedSummary = preg_match_all(
        '/^\s*Failed\s*:\s*(\d+)\s*$/mi',
        $text,
        $failedMatches
    );

    if (
        $hasPassedSummary &&
        $hasFailedSummary
    ) {

        $passed = (int) end(
            $passedMatches[1]
        );

        $failed = (int) end(
            $failedMatches[1]
        );

    } else {

        // Support older test output formats.

        $passed = preg_match_all(
            '/^\s*\[PASS\]/mi',
            $text
        );

        $failed = preg_match_all(
            '/^\s*\[FAIL\]/mi',
            $text
        );
    }

    return [
        'passed' => $passed,
        'failed' => $failed,
        'total' => $passed + $failed
    ];
}

// EXECUTE PHP COMMAND

function executeCommand(
    string $command
): array {

    $output = [];

    $exitCode = 1;

    exec(
        $command . ' 2>&1',
        $output,
        $exitCode
    );

    return [
        'output' => $output,
        'exit_code' => $exitCode
    ];
}

// DISPLAY HEADER

separator();

echo " TASTEORA AI" . PHP_EOL;

echo " RECIPE SUBMISSION MASTER TEST RUNNER" .
    PHP_EOL;

separator();

echo "PHP version: " . PHP_VERSION . PHP_EOL;

echo "PHP executable: " .
    $phpExecutable . PHP_EOL;

echo "Total test suites: " .
    $totalSuites . PHP_EOL;

echo "Started: " .
    date('Y-m-d H:i:s') . PHP_EOL;

separator();

// CHECK TEST ENVIRONMENT

if (!function_exists('exec')) {

    echo "[ERROR] PHP exec() is unavailable." .
        PHP_EOL;

    exit(1);
}

try {

    $pdo = getDatabaseConnection();

    $originalCounts = getDatabaseCounts(
        $pdo
    );

    echo PHP_EOL .
        "Database connection successful." .
        PHP_EOL;

    echo PHP_EOL .
        "===== ORIGINAL DATABASE COUNTS =====" .
        PHP_EOL;

    foreach (
        $originalCounts as $table => $count
    ) {

        printf(
            "%-25s %d\n",
            $table,
            $count
        );
    }

} catch (Throwable $e) {

    echo "[ERROR] Database connection failed: " .
        $e->getMessage() . PHP_EOL;

    exit(1);
}

// EXECUTE ALL TEST SUITES

$suiteNumber = 0;

$integrityFailure = false;

foreach ($testSuites as $name => $filename) {

    $suiteNumber++;

    $file = __DIR__ .
        DIRECTORY_SEPARATOR .
        $filename;

    echo PHP_EOL;

    separator();

    echo "[$suiteNumber/$totalSuites] $name" .
        PHP_EOL;

    echo "File: $filename" . PHP_EOL;

    separator();

    $suiteStart = microtime(true);

    // CHECK FILE EXISTS

    if (!is_file($file)) {

        $failedSuites++;

        $results[] = [
            'name' => $name,
            'status' => 'FAIL',
            'passed' => 0,
            'failed' => 0,
            'duration' => 0,
            'reason' => 'Test file missing'
        ];

        echo "[ERROR] Test file missing." .
            PHP_EOL;

        continue;
    }

    // CHECK FILE IS NOT EMPTY

    if (
        filesize($file) === false ||
        filesize($file) === 0
    ) {

        $failedSuites++;

        $results[] = [
            'name' => $name,
            'status' => 'FAIL',
            'passed' => 0,
            'failed' => 0,
            'duration' => 0,
            'reason' => 'Test file empty'
        ];

        echo "[ERROR] Test file is empty." .
            PHP_EOL;

        continue;
    }

    // PHP SYNTAX VALIDATION

    $lintCommand =
        escapeshellarg($phpExecutable) .
        ' -l ' .
        escapeshellarg($file);

    $lintResult = executeCommand(
        $lintCommand
    );

    if ($lintResult['exit_code'] !== 0) {

        $failedSuites++;

        $results[] = [
            'name' => $name,
            'status' => 'FAIL',
            'passed' => 0,
            'failed' => 0,
            'duration' => round(
                microtime(true) - $suiteStart,
                2
            ),
            'reason' => 'PHP syntax error'
        ];

        foreach (
            $lintResult['output'] as $line
        ) {

            echo $line . PHP_EOL;
        }

        continue;
    }

    echo "[PASS] PHP syntax validation" .
        PHP_EOL;

    // RUN TEST IN SEPARATE PHP PROCESS

    $command =
        escapeshellarg($phpExecutable) .
        ' ' .
        escapeshellarg($file);

    $execution = executeCommand(
        $command
    );

    foreach (
        $execution['output'] as $line
    ) {

        echo $line . PHP_EOL;
    }

    // EXTRACT ASSERTION COUNTS

    $counts = extractTestCounts(
        $execution['output']
    );

    $totalPassed += $counts['passed'];

    $totalFailed += $counts['failed'];

    // VERIFY DATABASE AFTER EACH SUITE

    $databaseRestored = false;

    try {

        $currentCounts = getDatabaseCounts(
            $pdo
        );

        $databaseRestored =
            $currentCounts === $originalCounts;

    } catch (Throwable $e) {

        echo "[ERROR] Database verification failed: " .
            $e->getMessage() . PHP_EOL;
    }

    if (!$databaseRestored) {

        $integrityFailure = true;
    }

    // DETERMINE TEST SUITE RESULT

    $success =
        $execution['exit_code'] === 0 &&
        $counts['failed'] === 0 &&
        $counts['passed'] > 0 &&
        $databaseRestored;

    $duration = round(
        microtime(true) - $suiteStart,
        2
    );

    $reason = '';

    if ($success) {

        $passedSuites++;

        $status = 'PASS';

    } else {

        $failedSuites++;

        $status = 'FAIL';

        if (!$databaseRestored) {

            $reason = 'Database counts changed';

        } elseif (
            $execution['exit_code'] !== 0
        ) {

            $reason =
                'Non-zero process exit code: ' .
                $execution['exit_code'];

        } elseif ($counts['failed'] > 0) {

            $reason = 'Failed assertions';

        } elseif ($counts['passed'] === 0) {

            $reason = 'No successful assertions detected';
        }
    }

    $results[] = [
        'name' => $name,
        'status' => $status,
        'passed' => $counts['passed'],
        'failed' => $counts['failed'],
        'duration' => $duration,
        'reason' => $reason
    ];

    echo PHP_EOL;

    echo "Suite result: $status" . PHP_EOL;

    echo "Assertions passed: " .
        $counts['passed'] . PHP_EOL;

    echo "Assertions failed: " .
        $counts['failed'] . PHP_EOL;

    echo "Duration: $duration seconds" .
        PHP_EOL;

    echo "Database counts restored: " .
        ($databaseRestored ? 'YES' : 'NO') .
        PHP_EOL;

    if ($reason !== '') {

        echo "Reason: $reason" . PHP_EOL;
    }

    // STOP IF TEST DATA REMAINS

    if (!$databaseRestored) {

        echo PHP_EOL;

        echo "[ERROR] Database counts changed." .
            PHP_EOL;

        echo "Remaining tests stopped for safety." .
            PHP_EOL;

        $skippedSuites =
            $totalSuites - $suiteNumber;

        break;
    }
}

// FINAL DATABASE VERIFICATION

echo PHP_EOL;

separator();

echo " FINAL DATABASE VERIFICATION" .
    PHP_EOL;

separator();

$databasePassed = false;

try {

    $finalCounts = getDatabaseCounts($pdo);

    $databasePassed = true;

    printf(
        "%-23s %10s %10s %10s\n",
        'TABLE',
        'BEFORE',
        'AFTER',
        'STATUS'
    );

    echo str_repeat('-', 70) . PHP_EOL;

    foreach (
        $originalCounts as $table => $before
    ) {

        $after = $finalCounts[$table];

        $matches = $before === $after;

        if (!$matches) {

            $databasePassed = false;
        }

        printf(
            "%-23s %10d %10d %10s\n",
            $table,
            $before,
            $after,
            $matches ? 'PASS' : 'FAIL'
        );
    }

    echo str_repeat('-', 70) . PHP_EOL;

    printf(
        "%-23s %10d %10d\n",
        'TOTAL',
        array_sum($originalCounts),
        array_sum($finalCounts)
    );

} catch (Throwable $e) {

    echo "[ERROR] " .
        $e->getMessage() . PHP_EOL;
}

// FINAL TEST REPORT

echo PHP_EOL;

separator();

echo " COMPLETE TEST SUITE REPORT" .
    PHP_EOL;

separator();

printf(
    "%-34s %7s %7s %7s %8s\n",
    'TEST SUITE',
    'STATUS',
    'PASSED',
    'FAILED',
    'TIME'
);

echo str_repeat('-', 70) . PHP_EOL;

foreach ($results as $result) {

    printf(
        "%-34s %7s %7d %7d %7.2fs\n",
        $result['name'],
        $result['status'],
        $result['passed'],
        $result['failed'],
        $result['duration']
    );
}

echo str_repeat('-', 70) . PHP_EOL;

// DISPLAY FAILED SUITE DETAILS

foreach ($results as $result) {

    if ($result['status'] === 'FAIL') {

        echo "[FAIL] " .
            $result['name'] .
            ': ' .
            $result['reason'] .
            PHP_EOL;
    }
}

// CALCULATE FINAL STATISTICS

$totalDuration = round(
    microtime(true) - $startTime,
    2
);

$totalAssertions =
    $totalPassed + $totalFailed;

$assertionSuccessRate =
    $totalAssertions > 0
        ? round(
            ($totalPassed / $totalAssertions)
            * 100,
            2
        )
        : 0.0;

$suiteSuccessRate = round(
    ($passedSuites / $totalSuites) * 100,
    2
);

echo PHP_EOL;

separator();

echo " FINAL SUMMARY" . PHP_EOL;

separator();

echo "Total test suites: $totalSuites" .
    PHP_EOL;

echo "Suites passed: $passedSuites" .
    PHP_EOL;

echo "Suites failed: $failedSuites" .
    PHP_EOL;

echo "Suites skipped: $skippedSuites" .
    PHP_EOL;

echo PHP_EOL;

echo "Total assertions: $totalAssertions" .
    PHP_EOL;

echo "Assertions passed: $totalPassed" .
    PHP_EOL;

echo "Assertions failed: $totalFailed" .
    PHP_EOL;

echo PHP_EOL;

echo "Assertion success rate: " .
    $assertionSuccessRate . "%" . PHP_EOL;

echo "Suite success rate: " .
    $suiteSuccessRate . "%" . PHP_EOL;

echo "Total execution time: " .
    $totalDuration . " seconds" . PHP_EOL;

echo "Database integrity: " .
    (
        $databasePassed && !$integrityFailure
            ? 'PASS'
            : 'FAIL'
    ) .
    PHP_EOL;

// FINAL EXIT STATUS

$allPassed =
    $passedSuites === $totalSuites &&
    $failedSuites === 0 &&
    $skippedSuites === 0 &&
    $totalFailed === 0 &&
    $totalPassed > 0 &&
    $databasePassed &&
    !$integrityFailure;

echo PHP_EOL;

separator();

if ($allPassed) {

    echo " ALL RECIPE SUBMISSION TEST SUITES PASSED!" .
        PHP_EOL;

    echo " DATABASE RECORD COUNTS PRESERVED!" .
        PHP_EOL;

    separator();

    exit(0);
}

echo " RECIPE SUBMISSION TEST SUITES FAILED." .
    PHP_EOL;

echo " Review failed suites before proceeding." .
    PHP_EOL;

separator();

exit(1);
