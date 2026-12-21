<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);

require_once $root . '/backend/config/database.php';

$startTime = microtime(true);

$results = [];

$totalPassed = 0;
$totalFailed = 0;

$pdo = null;
$baseline = null;

function heading(string $title): void
{
    echo PHP_EOL;
    echo str_repeat('=', 70) . PHP_EOL;
    echo $title . PHP_EOL;
    echo str_repeat('=', 70) . PHP_EOL;
}

function getTableCounts(PDO $pdo): array
{
    $tables = [
        'users',
        'recipes',
        'ingredients',
        'recipe_ingredients',
        'favourites',
        'ratings_reviews',
        'recipe_submissions'
    ];

    $counts = [];

    foreach ($tables as $table) {

        $counts[$table] = (int) $pdo
            ->query("SELECT COUNT(*) FROM `{$table}`")
            ->fetchColumn();
    }

    return $counts;
}

function resolveTestFile(
    string $root,
    array $candidates
): string {

    foreach ($candidates as $candidate) {

        $path = $root . '/' . $candidate;

        if (is_file($path) && filesize($path) > 0) {
            return $path;
        }
    }

    throw new RuntimeException(
        'Missing test file. Expected one of: '
        . implode(', ', $candidates)
    );
}

function runTestSuite(
    string $name,
    string $file
): array {

    heading($name);

    $started = microtime(true);

    $command = escapeshellarg(PHP_BINARY)
        . ' -d zend.exception_ignore_args=1'
        . ' -d xdebug.mode=off '
        . escapeshellarg($file)
        . ' 2>&1';

    $output = [];

    $exitCode = 1;

    exec($command, $output, $exitCode);

    foreach ($output as $line) {
        echo $line . PHP_EOL;
    }

    $text = implode(PHP_EOL, $output);

    preg_match_all(
        '/^\s*Passed\s*:\s*(\d+)\s*$/mi',
        $text,
        $passedMatches
    );

    preg_match_all(
        '/^\s*Failed\s*:\s*(\d+)\s*$/mi',
        $text,
        $failedMatches
    );

    $hasSummary =
        !empty($passedMatches[1])
        && !empty($failedMatches[1]);

    $passed = $hasSummary
        ? (int) end($passedMatches[1])
        : 0;

    $failed = $hasSummary
        ? (int) end($failedMatches[1])
        : 0;

    $success =
        $exitCode === 0
        && $hasSummary
        && $passed > 0
        && $failed === 0;

    if (!$success && $failed === 0) {
        $failed = 1;
    }

    $duration = round(
        microtime(true) - $started,
        3
    );

    echo PHP_EOL;

    echo 'Suite status: '
        . ($success ? 'PASSED' : 'FAILED')
        . PHP_EOL;

    echo "Execution time: {$duration} seconds\n";

    return [
        'name' => $name,
        'passed' => $passed,
        'failed' => $failed,
        'success' => $success,
        'duration' => $duration,
        'exit_code' => $exitCode
    ];
}

function verifyDatabaseIntegrity(
    PDO $pdo,
    array $baseline
): array {

    heading('FINAL DATABASE INTEGRITY');

    $started = microtime(true);

    $passed = 0;
    $failed = 0;

    $check = static function (
        string $label,
        bool $condition
    ) use (&$passed, &$failed): void {

        if ($condition) {

            $passed++;

            echo "[PASS] {$label}\n";

        } else {

            $failed++;

            echo "[FAIL] {$label}\n";
        }
    };

    /*
    |--------------------------------------------------------------------------
    | Table count restoration
    |--------------------------------------------------------------------------
    */

    $current = getTableCounts($pdo);

    foreach ($baseline as $table => $count) {

        $check(
            "{$table} restored to baseline",
            $current[$table] === $count
        );

        echo "  Before: {$count}";

        echo " | After: {$current[$table]}\n";
    }

    /*
    |--------------------------------------------------------------------------
    | Foreign key integrity
    |--------------------------------------------------------------------------
    */

    $foreignKeys = [
        ['favourites', 'user_id', 'users'],
        ['favourites', 'recipe_id', 'recipes'],
        ['ratings_reviews', 'user_id', 'users'],
        ['ratings_reviews', 'recipe_id', 'recipes'],
        ['recipe_ingredients', 'recipe_id', 'recipes'],
        ['recipe_ingredients', 'ingredient_id', 'ingredients'],
        ['recipe_submissions', 'user_id', 'users'],
        ['recipe_submissions', 'reviewed_by', 'users'],
        ['recipe_submissions', 'published_recipe_id', 'recipes'],
        ['recipes', 'created_by', 'users']
    ];

    foreach ($foreignKeys as [
        $table,
        $column,
        $parent
    ]) {

        $sql = "
            SELECT COUNT(*)
            FROM `{$table}` child
            LEFT JOIN `{$parent}` parent
                ON child.`{$column}` = parent.id
            WHERE child.`{$column}` IS NOT NULL
                AND parent.id IS NULL
        ";

        $orphans = (int) $pdo
            ->query($sql)
            ->fetchColumn();

        $check(
            "No orphan records: {$table}.{$column}",
            $orphans === 0
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Moderation state integrity
    |--------------------------------------------------------------------------
    */

    $stateChecks = [

        'Pending submissions have no moderation data' => "
            SELECT COUNT(*)
            FROM recipe_submissions
            WHERE status = 'Pending'
              AND (
                reviewed_by IS NOT NULL
                OR reviewed_at IS NOT NULL
                OR rejection_reason IS NOT NULL
                OR published_recipe_id IS NOT NULL
              )
        ",

        'Approved submissions have publishing data' => "
            SELECT COUNT(*)
            FROM recipe_submissions
            WHERE status = 'Approved'
              AND (
                reviewed_by IS NULL
                OR reviewed_at IS NULL
                OR published_recipe_id IS NULL
                OR rejection_reason IS NOT NULL
              )
        ",

        'Rejected submissions have rejection feedback' => "
            SELECT COUNT(*)
            FROM recipe_submissions
            WHERE status = 'Rejected'
              AND (
                reviewed_by IS NULL
                OR reviewed_at IS NULL
                OR rejection_reason IS NULL
                OR TRIM(rejection_reason) = ''
                OR published_recipe_id IS NOT NULL
              )
        ",

        'Submission ingredient JSON is valid' => "
            SELECT COUNT(*)
            FROM recipe_submissions
            WHERE JSON_VALID(ingredients) = 0
        ",

        'Published recipe attribution is consistent' => "
            SELECT COUNT(*)
            FROM recipe_submissions s
            INNER JOIN recipes r
                ON r.id = s.published_recipe_id
            WHERE s.status = 'Approved'
              AND (
                r.created_by IS NULL
                OR r.created_by <> s.user_id
              )
        "
    ];

    foreach ($stateChecks as $label => $sql) {

        $invalid = (int) $pdo
            ->query($sql)
            ->fetchColumn();

        $check($label, $invalid === 0);
    }

    /*
    |--------------------------------------------------------------------------
    | Duplicate relationship protection
    |--------------------------------------------------------------------------
    */

    $duplicateChecks = [

        'No duplicate favourites' => "
            SELECT COUNT(*)
            FROM (
                SELECT user_id, recipe_id
                FROM favourites
                GROUP BY user_id, recipe_id
                HAVING COUNT(*) > 1
            ) duplicates
        ",

        'No duplicate ratings' => "
            SELECT COUNT(*)
            FROM (
                SELECT user_id, recipe_id
                FROM ratings_reviews
                GROUP BY user_id, recipe_id
                HAVING COUNT(*) > 1
            ) duplicates
        ",

        'No duplicate recipe ingredient relationships' => "
            SELECT COUNT(*)
            FROM (
                SELECT recipe_id, ingredient_id
                FROM recipe_ingredients
                GROUP BY recipe_id, ingredient_id
                HAVING COUNT(*) > 1
            ) duplicates
        ",

        'All ratings are between one and five' => "
            SELECT COUNT(*)
            FROM ratings_reviews
            WHERE rating < 1 OR rating > 5
        ",

        'No duplicate user email addresses' => "
            SELECT COUNT(*)
            FROM (
                SELECT email
                FROM users
                GROUP BY email
                HAVING COUNT(*) > 1
            ) duplicates
        ",

        'No duplicate ingredient names' => "
            SELECT COUNT(*)
            FROM (
                SELECT name
                FROM ingredients
                GROUP BY name
                HAVING COUNT(*) > 1
            ) duplicates
        "
    ];

    foreach ($duplicateChecks as $label => $sql) {

        $invalid = (int) $pdo
            ->query($sql)
            ->fetchColumn();

        $check($label, $invalid === 0);
    }

    /*
    |--------------------------------------------------------------------------
    | Database summary
    |--------------------------------------------------------------------------
    */

    echo PHP_EOL;

    printf(
        "%-25s %10s %10s\n",
        'Table',
        'Before',
        'After'
    );

    echo str_repeat('-', 48) . PHP_EOL;

    foreach ($baseline as $table => $count) {

        printf(
            "%-25s %10d %10d\n",
            $table,
            $count,
            $current[$table]
        );
    }

    echo str_repeat('-', 48) . PHP_EOL;

    printf(
        "%-25s %10d %10d\n",
        'TOTAL',
        array_sum($baseline),
        array_sum($current)
    );

    return [
        'name' => 'Database integrity',
        'passed' => $passed,
        'failed' => $failed,
        'success' => $failed === 0,
        'duration' => round(
            microtime(true) - $started,
            3
        ),
        'exit_code' => $failed === 0 ? 0 : 1
    ];
}

/*
|--------------------------------------------------------------------------
| Administrator test suite configuration
|--------------------------------------------------------------------------
*/

$suites = [

    'Administrator service contracts' => [
        'tests/api/test-admin-service-contract.php'
    ],

    'Administrator controllers' => [
        'tests/api/test-admin-controllers.php'
    ],

    'Moderation queue' => [
        'tests/api/test-admin-moderation-queue.php'
    ],

    'Submission inspection' => [
        'tests/api/test-admin-submission-inspection.php'
    ],

    'Approval preview' => [
        'tests/api/test-admin-approval-preview.php',
        'tests/api/test-approval-preview.php'
    ],

    'Recipe publishing' => [
        'tests/api/test-admin-publishing.php',
        'tests/api/test-admin-recipe-publishing.php',
        'tests/api/test-admin-approval-publishing.php'
    ],

    'Recipe rejection' => [
        'tests/api/test-admin-rejection.php',
        'tests/api/test-admin-recipe-rejection.php'
    ],

    'Contributor management' => [
        'tests/api/test-admin-contributors.php',
        'tests/api/test-admin-contributor-management.php',
        'tests/api/test-admin-contributor-statistics.php'
    ],

    'Administrator dashboard' => [
        'tests/api/test-admin-dashboard.php'
    ],

    'Advanced analytics' => [
        'tests/api/test-admin-analytics.php'
    ],

    'REST API routes' => [
        'tests/api/test-admin-routes.php'
    ],

    'Security and authorisation' => [
        'tests/api/test-admin-security.php'
    ],

    'HTTP integration' => [
        'tests/api/test-admin-api.php'
    ]
];

$expectedSuites = count($suites) + 1;

$resolved = [];

$preflightSuccessful = false;

$interrupted = false;

heading('TASTEORA AI - ADMINISTRATOR API REGRESSION');

echo 'PHP version: ' . PHP_VERSION . PHP_EOL;

echo 'Expected suites: ' . $expectedSuites . PHP_EOL;

try {

    /*
    |--------------------------------------------------------------------------
    | Preflight verification
    |--------------------------------------------------------------------------
    */

    heading('PREFLIGHT VERIFICATION');

    if (!extension_loaded('curl')) {

        throw new RuntimeException(
            'PHP cURL extension is required.'
        );
    }

    if (!function_exists('exec')) {

        throw new RuntimeException(
            'PHP exec function is unavailable.'
        );
    }

    $pdo = getDatabaseConnection();

    $baseline = getTableCounts($pdo);

    echo "[PASS] Database connection successful\n";

    foreach ($suites as $name => $candidates) {

        $resolved[$name] = resolveTestFile(
            $root,
            $candidates
        );

        echo "[PASS] {$name}: ";

        echo basename($resolved[$name]) . PHP_EOL;
    }

    /*
    |--------------------------------------------------------------------------
    | Live administrator endpoint verification
    |--------------------------------------------------------------------------
    */

    $curl = curl_init(
        'http://tasteora.local/api/v1/admin/dashboard'
    );

    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json'
        ]
    ]);

    $body = curl_exec($curl);

    $status = (int) curl_getinfo(
        $curl,
        CURLINFO_HTTP_CODE
    );

    unset($curl);

    $response = is_string($body)
        ? json_decode($body, true)
        : null;

    if (
        $status !== 401
        || ($response['success'] ?? null) !== false
    ) {

        throw new RuntimeException(
            'Administrator API preflight failed. HTTP '
            . $status
        );
    }

    echo "[PASS] Live administrator endpoint protected\n";

    $preflightSuccessful = true;

    /*
    |--------------------------------------------------------------------------
    | Execute each test suite
    |--------------------------------------------------------------------------
    */

    foreach ($resolved as $name => $file) {

        $result = runTestSuite($name, $file);

        $results[] = $result;

        if (!$result['success']) {

            $interrupted = true;

            echo PHP_EOL;

            echo "Regression stopped after failed suite.\n";

            echo "Remaining suites will not be executed.\n";

            break;
        }

        /*
         * Stop if a test suite leaves temporary
         * database records behind.
         */

        if (getTableCounts($pdo) !== $baseline) {

            $interrupted = true;

            echo "\n[FAIL] Database baseline changed after ";

            echo $name . PHP_EOL;

            break;
        }
    }

} catch (Throwable $exception) {

    $interrupted = true;

    echo PHP_EOL;

    echo "[FAIL] Regression execution interrupted\n";

    echo 'Type: '
        . get_class($exception)
        . PHP_EOL;

    echo 'Message: '
        . $exception->getMessage()
        . PHP_EOL;

} finally {

    /*
     * Database verification runs even if an
     * earlier test suite fails.
     */

    if (
        $pdo instanceof PDO
        && $baseline !== null
    ) {

        try {

            $results[] = verifyDatabaseIntegrity(
                $pdo,
                $baseline
            );

        } catch (Throwable $exception) {

            $results[] = [
                'name' => 'Database integrity',
                'passed' => 0,
                'failed' => 1,
                'success' => false,
                'duration' => 0,
                'exit_code' => 1
            ];

            echo "[FAIL] Database integrity verification\n";

            echo $exception->getMessage() . PHP_EOL;
        }
    }
}

/*
|--------------------------------------------------------------------------
| Consolidated regression report
|--------------------------------------------------------------------------
*/

heading('CONSOLIDATED ADMINISTRATOR REGRESSION REPORT');

printf(
    "%-36s %8s %8s %10s\n",
    'Test suite',
    'Passed',
    'Failed',
    'Status'
);

echo str_repeat('-', 70) . PHP_EOL;

$successfulSuites = 0;

foreach ($results as $result) {

    $totalPassed += $result['passed'];

    $totalFailed += $result['failed'];

    if ($result['success']) {
        $successfulSuites++;
    }

    printf(
        "%-36s %8d %8d %10s\n",
        $result['name'],
        $result['passed'],
        $result['failed'],
        $result['success']
            ? 'PASSED'
            : 'FAILED'
    );
}

$executedNames = array_column(
    $results,
    'name'
);

foreach (array_keys($suites) as $name) {

    if (!in_array($name, $executedNames, true)) {

        printf(
            "%-36s %8s %8s %10s\n",
            $name,
            '-',
            '-',
            'SKIPPED'
        );
    }
}

if (
    !in_array(
        'Database integrity',
        $executedNames,
        true
    )
) {

    printf(
        "%-36s %8s %8s %10s\n",
        'Database integrity',
        '-',
        '-',
        'SKIPPED'
    );
}

$duration = round(
    microtime(true) - $startTime,
    3
);

$overallSuccess =
    $preflightSuccessful
    && !$interrupted
    && count($results) === $expectedSuites
    && $successfulSuites === $expectedSuites
    && $totalFailed === 0;

echo str_repeat('=', 70) . PHP_EOL;

echo "Expected suites : {$expectedSuites}\n";

echo 'Executed suites : '
    . count($results)
    . PHP_EOL;

echo "Passed suites   : {$successfulSuites}\n";

echo 'Total assertions: '
    . ($totalPassed + $totalFailed)
    . PHP_EOL;

echo "Passed          : {$totalPassed}\n";

echo "Failed          : {$totalFailed}\n";

echo "Execution time  : {$duration} seconds\n";

echo 'Overall status  : '
    . ($overallSuccess ? 'PASSED' : 'FAILED')
    . PHP_EOL;

echo str_repeat('=', 70) . PHP_EOL;

exit($overallSuccess ? 0 : 1);
