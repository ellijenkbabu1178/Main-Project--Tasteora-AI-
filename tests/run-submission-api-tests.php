<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../backend/config/database.php';


/*
|--------------------------------------------------------------------------
| Configuration
|--------------------------------------------------------------------------
*/

$projectRoot = dirname(__DIR__);

$phpExecutable = PHP_BINARY;

$startTime = microtime(true);

$passedSuites = 0;
$failedSuites = 0;

$totalPassed = 0;
$totalFailed = 0;

$results = [];

$pdo = null;
$baseline = null;

$tables = [
    'users',
    'recipes',
    'ingredients',
    'recipe_ingredients',
    'favourites',
    'ratings_reviews',
    'recipe_submissions'
];


/*
|--------------------------------------------------------------------------
| Submission test suites
|--------------------------------------------------------------------------
*/

$suites = [

    'Submission service contract' =>
        'tests/api/test-submission-service-contract.php',

    'Submission controller' =>
        'tests/api/test-submission-controller.php',

    'Create submission' =>
        'tests/api/test-create-submission.php',

    'Retrieve submissions' =>
        'tests/api/test-retrieve-submissions.php',

    'Update submission' =>
        'tests/api/test-update-submission.php',

    'Withdraw submission' =>
        'tests/api/test-withdraw-submission.php',

    'Submission feedback and actions' =>
        'tests/api/test-submission-feedback.php',

    'Contributor dashboard' =>
        'tests/api/test-submission-dashboard.php',

    'Submission route registration' =>
        'tests/api/test-submission-routes.php',

    'Submission API security' =>
        'tests/api/test-submission-security.php',

    'Submission HTTP integration' =>
        'tests/api/test-submission-api.php'
];


/*
|--------------------------------------------------------------------------
| Display helpers
|--------------------------------------------------------------------------
*/

function divider(): void
{
    echo str_repeat('=', 72) . PHP_EOL;
}

function section(string $title): void
{
    echo PHP_EOL;

    divider();

    echo $title . PHP_EOL;

    divider();
}


/*
|--------------------------------------------------------------------------
| Database snapshot
|--------------------------------------------------------------------------
*/

function getTableCounts(
    PDO $pdo,
    array $tables
): array {

    $counts = [];

    foreach ($tables as $table) {

        $counts[$table] = (int) $pdo
            ->query(
                "SELECT COUNT(*) FROM `{$table}`"
            )
            ->fetchColumn();
    }

    return $counts;
}


/*
|--------------------------------------------------------------------------
| Execute isolated PHP process
|--------------------------------------------------------------------------
*/

function executeCommand(string $command): array
{
    $output = [];
    $exitCode = 0;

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


/*
|--------------------------------------------------------------------------
| Extract assertion counts
|--------------------------------------------------------------------------
*/

function extractTestCounts(array $output): array
{
    $text = implode(PHP_EOL, $output);

    $passed = null;
    $failed = null;

    if (
        preg_match_all(
            '/^\s*Passed\s*:\s*(\d+)\s*$/mi',
            $text,
            $matches
        )
    ) {

        $passed = (int) end($matches[1]);
    }

    if (
        preg_match_all(
            '/^\s*Failed\s*:\s*(\d+)\s*$/mi',
            $text,
            $matches
        )
    ) {

        $failed = (int) end($matches[1]);
    }

    return [
        'passed' => $passed,
        'failed' => $failed
    ];
}


/*
|--------------------------------------------------------------------------
| Execute individual test suite
|--------------------------------------------------------------------------
*/

function runSuite(
    string $name,
    string $file,
    string $phpExecutable
): array {

    $start = microtime(true);

    section($name);

    if (!is_file($file)) {

        echo "[FAIL] Test file not found.\n";
        echo $file . PHP_EOL;

        return [
            'name' => $name,
            'status' => 'FAILED',
            'passed' => null,
            'failed' => null,
            'duration' => 0,
            'reason' => 'Missing test file'
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | PHP syntax validation
    |--------------------------------------------------------------------------
    */

    $lintCommand =
        escapeshellarg($phpExecutable)
        . ' -l '
        . escapeshellarg($file);

    $lint = executeCommand($lintCommand);

    if ($lint['exit_code'] !== 0) {

        echo "[FAIL] PHP syntax validation failed.\n";

        foreach ($lint['output'] as $line) {

            echo $line . PHP_EOL;
        }

        return [
            'name' => $name,
            'status' => 'FAILED',
            'passed' => null,
            'failed' => null,
            'duration' => microtime(true) - $start,
            'reason' => 'PHP syntax error'
        ];
    }

    echo "[PASS] PHP syntax validation\n";


    /*
    |--------------------------------------------------------------------------
    | Run test
    |--------------------------------------------------------------------------
    */

    $command =
        escapeshellarg($phpExecutable)
        . ' -d zend.exception_ignore_args=1'
        . ' -d xdebug.mode=off '
        . escapeshellarg($file);

    $execution = executeCommand($command);

    foreach ($execution['output'] as $line) {

        echo $line . PHP_EOL;
    }

    $counts = extractTestCounts(
        $execution['output']
    );

    $duration = microtime(true) - $start;

    $validReport =
        $counts['passed'] !== null &&
        $counts['failed'] !== null &&
        ($counts['passed'] + $counts['failed']) > 0;

    $success =
        $execution['exit_code'] === 0 &&
        $validReport &&
        $counts['failed'] === 0;

    echo PHP_EOL;

    echo 'Suite status: '
        . ($success ? 'PASSED' : 'FAILED')
        . PHP_EOL;

    echo 'Execution time: '
        . number_format($duration, 3)
        . " seconds\n";

    if (!$validReport) {

        echo "[FAIL] Missing or empty assertion report.\n";
    }

    return [
        'name' => $name,

        'status' =>
            $success ? 'PASSED' : 'FAILED',

        'passed' => $counts['passed'],

        'failed' => $counts['failed'],

        'duration' => $duration,

        'reason' =>
            $success
                ? null
                : 'Test execution or report validation failed'
    ];
}


/*
|--------------------------------------------------------------------------
| Database integrity validation
|--------------------------------------------------------------------------
*/

function verifyDatabaseIntegrity(
    PDO $pdo,
    array $baseline,
    array $tables
): array {

    $passed = 0;
    $failed = 0;

    $check = static function (
        string $label,
        bool $condition
    ) use (&$passed, &$failed): void {

        echo ($condition ? '[PASS] ' : '[FAIL] ')
            . $label
            . PHP_EOL;

        if ($condition) {

            $passed++;

        } else {

            $failed++;
        }
    };

    $current = getTableCounts(
        $pdo,
        $tables
    );

    echo "\nDATABASE TABLE COUNTS\n";

    foreach ($tables as $table) {

        $check(
            "{$table} restored to baseline",

            $current[$table] === $baseline[$table]
        );

        echo "  Before: {$baseline[$table]}"
            . " | After: {$current[$table]}"
            . PHP_EOL;
    }


    /*
    |--------------------------------------------------------------------------
    | Referential integrity checks
    |--------------------------------------------------------------------------
    */

    $integrityQueries = [

        'No orphan submission owners' =>

            "SELECT COUNT(*)
             FROM recipe_submissions s
             LEFT JOIN users u
                 ON u.id = s.user_id
             WHERE u.id IS NULL",


        'No orphan submission reviewers' =>

            "SELECT COUNT(*)
             FROM recipe_submissions s
             LEFT JOIN users u
                 ON u.id = s.reviewed_by
             WHERE s.reviewed_by IS NOT NULL
               AND u.id IS NULL",


        'No orphan published recipe references' =>

            "SELECT COUNT(*)
             FROM recipe_submissions s
             LEFT JOIN recipes r
                 ON r.id = s.published_recipe_id
             WHERE s.published_recipe_id IS NOT NULL
               AND r.id IS NULL",


        'No orphan recipe ingredient recipes' =>

            "SELECT COUNT(*)
             FROM recipe_ingredients ri
             LEFT JOIN recipes r
                 ON r.id = ri.recipe_id
             WHERE r.id IS NULL",


        'No orphan recipe ingredient references' =>

            "SELECT COUNT(*)
             FROM recipe_ingredients ri
             LEFT JOIN ingredients i
                 ON i.id = ri.ingredient_id
             WHERE i.id IS NULL",


        'No orphan favourite users' =>

            "SELECT COUNT(*)
             FROM favourites f
             LEFT JOIN users u
                 ON u.id = f.user_id
             WHERE u.id IS NULL",


        'No orphan favourite recipes' =>

            "SELECT COUNT(*)
             FROM favourites f
             LEFT JOIN recipes r
                 ON r.id = f.recipe_id
             WHERE r.id IS NULL",


        'No orphan rating users' =>

            "SELECT COUNT(*)
             FROM ratings_reviews rr
             LEFT JOIN users u
                 ON u.id = rr.user_id
             WHERE u.id IS NULL",


        'No orphan rating recipes' =>

            "SELECT COUNT(*)
             FROM ratings_reviews rr
             LEFT JOIN recipes r
                 ON r.id = rr.recipe_id
             WHERE r.id IS NULL",


        'No orphan recipe contributors' =>

            "SELECT COUNT(*)
             FROM recipes r
             LEFT JOIN users u
                 ON u.id = r.created_by
             WHERE r.created_by IS NOT NULL
               AND u.id IS NULL"
    ];

    echo "\nREFERENTIAL INTEGRITY\n";

    foreach ($integrityQueries as $label => $sql) {

        $count = (int) $pdo
            ->query($sql)
            ->fetchColumn();

        $check(
            $label,
            $count === 0
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Submission state consistency
    |--------------------------------------------------------------------------
    */

    echo "\nSUBMISSION STATE CONSISTENCY\n";

    $stateQueries = [

        'Pending submissions have no moderation results' =>

            "SELECT COUNT(*)
             FROM recipe_submissions
             WHERE status = 'Pending'
               AND (
                   reviewed_by IS NOT NULL
                   OR reviewed_at IS NOT NULL
                   OR rejection_reason IS NOT NULL
                   OR published_recipe_id IS NOT NULL
               )",


        'Approved submissions reference published recipes' =>

            "SELECT COUNT(*)
             FROM recipe_submissions
             WHERE status = 'Approved'
               AND (
                   published_recipe_id IS NULL
                   OR reviewed_at IS NULL
                   OR rejection_reason IS NOT NULL
               )",


        'Rejected submissions contain rejection feedback' =>

            "SELECT COUNT(*)
             FROM recipe_submissions
             WHERE status = 'Rejected'
               AND (
                   rejection_reason IS NULL
                   OR TRIM(rejection_reason) = ''
                   OR reviewed_at IS NULL
                   OR published_recipe_id IS NOT NULL
               )",


        'Submission ingredients contain valid JSON' =>

            "SELECT COUNT(*)
             FROM recipe_submissions
             WHERE JSON_VALID(ingredients) = 0"
    ];

    foreach ($stateQueries as $label => $sql) {

        $count = (int) $pdo
            ->query($sql)
            ->fetchColumn();

        $check(
            $label,
            $count === 0
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Duplicate relationship checks
    |--------------------------------------------------------------------------
    */

    echo "\nDUPLICATE RECORD CHECKS\n";

    $duplicateQueries = [

        'No duplicate favourites' =>

            "SELECT COUNT(*)
             FROM (
                 SELECT user_id, recipe_id
                 FROM favourites
                 GROUP BY user_id, recipe_id
                 HAVING COUNT(*) > 1
             ) duplicates",


        'No duplicate ratings' =>

            "SELECT COUNT(*)
             FROM (
                 SELECT user_id, recipe_id
                 FROM ratings_reviews
                 GROUP BY user_id, recipe_id
                 HAVING COUNT(*) > 1
             ) duplicates",


        'No duplicate recipe ingredient relationships' =>

            "SELECT COUNT(*)
             FROM (
                 SELECT recipe_id, ingredient_id
                 FROM recipe_ingredients
                 GROUP BY recipe_id, ingredient_id
                 HAVING COUNT(*) > 1
             ) duplicates",


        'All ratings are within range' =>

            "SELECT COUNT(*)
             FROM ratings_reviews
             WHERE rating < 1 OR rating > 5"
    ];

    foreach ($duplicateQueries as $label => $sql) {

        $count = (int) $pdo
            ->query($sql)
            ->fetchColumn();

        $check(
            $label,
            $count === 0
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Leftover test accounts
    |--------------------------------------------------------------------------
    */

    echo "\nTEMPORARY RECORD CHECKS\n";

    $statement = $pdo->query(
        "SELECT COUNT(*)
         FROM users
         WHERE email LIKE
             'submission.%@example.com'"
    );

    $check(
        'No temporary submission test accounts remain',

        (int) $statement->fetchColumn() === 0
    );

    return [
        'passed' => $passed,
        'failed' => $failed
    ];
}


/*
|--------------------------------------------------------------------------
| Start master regression
|--------------------------------------------------------------------------
*/

section('TASTEORA AI - SUBMISSION API MASTER REGRESSION');

echo "PHP version: " . PHP_VERSION . PHP_EOL;

echo "PHP executable: "
    . $phpExecutable
    . PHP_EOL;

echo "Planned test suites: "
    . (count($suites) + 1)
    . PHP_EOL;

try {

    if (!extension_loaded('curl')) {

        throw new RuntimeException(
            'PHP cURL extension is unavailable.'
        );
    }

    $pdo = getDatabaseConnection();

    if (
        $pdo->query(
            'SELECT DATABASE()'
        )->fetchColumn() !== 'tasteora_ai'
    ) {

        throw new RuntimeException(
            'Unexpected database selected.'
        );
    }

    $baseline = getTableCounts(
        $pdo,
        $tables
    );


    /*
    |--------------------------------------------------------------------------
    | Verify every test file exists
    |--------------------------------------------------------------------------
    */

    section('PRE-FLIGHT VALIDATION');

    foreach ($suites as $name => $relativePath) {

        $file = $projectRoot
            . DIRECTORY_SEPARATOR
            . $relativePath;

        if (!is_file($file)) {

            throw new RuntimeException(
                'Required test file missing: '
                . $relativePath
            );
        }

        echo "[PASS] {$relativePath}\n";
    }


    /*
    |--------------------------------------------------------------------------
    | Verify live API availability
    |--------------------------------------------------------------------------
    */

    $curl = curl_init(
        'http://tasteora.local/api/v1/submissions'
    );

    if ($curl === false) {

        throw new RuntimeException(
            'Unable to initialise HTTP preflight.'
        );
    }

    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_PROXY => ''
    ]);

    $response = curl_exec($curl);

    $status = (int) curl_getinfo(
        $curl,
        CURLINFO_HTTP_CODE
    );

    unset($curl);

    if ($response === false || $status !== 401) {

        throw new RuntimeException(
            'Submission API preflight failed. HTTP '
            . $status
        );
    }

    echo "[PASS] Submission API returns HTTP 401\n";


    /*
    |--------------------------------------------------------------------------
    | Execute all test suites
    |--------------------------------------------------------------------------
    */

    foreach ($suites as $name => $relativePath) {

        $file = $projectRoot
            . DIRECTORY_SEPARATOR
            . $relativePath;

        $result = runSuite(
            $name,
            $file,
            $phpExecutable
        );

        $results[] = $result;

        $totalPassed += $result['passed'] ?? 0;

        $totalFailed += $result['failed'] ?? 0;

        if ($result['status'] === 'PASSED') {

            $passedSuites++;

        } else {

            $failedSuites++;

            echo "\nRegression stopped after failed suite.\n";

            break;
        }
    }

} catch (Throwable $exception) {

    $failedSuites++;

    $results[] = [
        'name' => 'Regression execution',
        'status' => 'FAILED',
        'passed' => null,
        'failed' => null,
        'duration' => 0,
        'reason' => get_class($exception)
    ];

    echo "\n[FAIL] Regression execution error.\n";

    echo $exception->getMessage()
        . PHP_EOL;

} finally {

    /*
    |--------------------------------------------------------------------------
    | Always verify database integrity
    |--------------------------------------------------------------------------
    */

    if ($pdo instanceof PDO && $baseline !== null) {

        section('DATABASE INTEGRITY VERIFICATION');

        $integrityStart = microtime(true);

        try {

            $integrity = verifyDatabaseIntegrity(
                $pdo,
                $baseline,
                $tables
            );

            $totalPassed += $integrity['passed'];

            $totalFailed += $integrity['failed'];

            $success = $integrity['failed'] === 0;

            $results[] = [
                'name' => 'Database integrity',
                'status' =>
                    $success ? 'PASSED' : 'FAILED',
                'passed' => $integrity['passed'],
                'failed' => $integrity['failed'],
                'duration' =>
                    microtime(true) - $integrityStart,
                'reason' =>
                    $success ? null : 'Integrity check failed'
            ];

            if ($success) {

                $passedSuites++;

            } else {

                $failedSuites++;
            }

        } catch (Throwable $exception) {

            $failedSuites++;

            $results[] = [
                'name' => 'Database integrity',
                'status' => 'FAILED',
                'passed' => null,
                'failed' => null,
                'duration' =>
                    microtime(true) - $integrityStart,
                'reason' => get_class($exception)
            ];

            echo "[FAIL] Database integrity execution failed.\n";
        }
    }
}


/*
|--------------------------------------------------------------------------
| Final regression report
|--------------------------------------------------------------------------
*/

section('FINAL SUBMISSION API REGRESSION REPORT');

foreach ($results as $index => $result) {

    echo ($index + 1)
        . '. '
        . $result['name']
        . PHP_EOL;

    echo '   Status: '
        . $result['status']
        . PHP_EOL;

    echo '   Passed: '
        . ($result['passed'] ?? 'N/A')
        . PHP_EOL;

    echo '   Failed: '
        . ($result['failed'] ?? 'N/A')
        . PHP_EOL;

    echo '   Duration: '
        . number_format($result['duration'], 3)
        . " seconds\n";

    if ($result['reason'] !== null) {

        echo '   Reason: '
            . $result['reason']
            . PHP_EOL;
    }

    echo PHP_EOL;
}

$expectedSuites = count($suites) + 1;

$complete =
    $passedSuites === $expectedSuites &&
    $failedSuites === 0 &&
    $totalFailed === 0;

divider();

echo "Expected suites : {$expectedSuites}\n";

echo "Passed suites   : {$passedSuites}\n";

echo "Failed suites   : {$failedSuites}\n";

echo "Total assertions: "
    . ($totalPassed + $totalFailed)
    . PHP_EOL;

echo "Passed          : {$totalPassed}\n";

echo "Failed          : {$totalFailed}\n";

echo "Total duration  : "
    . number_format(
        microtime(true) - $startTime,
        3
    )
    . " seconds\n";

echo "Status          : "
    . ($complete ? 'PASSED' : 'INCOMPLETE OR FAILED')
    . PHP_EOL;

divider();

exit($complete ? 0 : 1);
