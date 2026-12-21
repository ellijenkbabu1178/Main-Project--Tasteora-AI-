<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__, 2);

require_once $root . '/backend/config/database.php';
require_once $root . '/backend/config/session.php';
require_once $root . '/backend/middleware/AuthMiddleware.php';
require_once $root . '/backend/models/User.php';
require_once $root . '/backend/models/SubmissionStatistics.php';
require_once $root . '/backend/services/RecipeSubmissionService.php';

$passed = 0;
$failed = 0;

$pdo = null;
$baseline = null;

function check(string $label, bool $condition): void
{
    global $passed, $failed;

    if ($condition) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

function expectException(
    string $label,
    callable $callback,
    string $expectedClass
): void {

    try {

        $callback();

        check($label, false);

    } catch (Throwable $exception) {

        check(
            $label,
            $exception instanceof $expectedClass
        );

        echo '  Exception: '
            . get_class($exception)
            . PHP_EOL;
    }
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

function getExistingUserId(
    PDO $pdo,
    string $role
): int {

    $statement = $pdo->prepare(
        'SELECT id
         FROM users
         WHERE role = :role
         ORDER BY id ASC
         LIMIT 1'
    );

    $statement->execute([
        'role' => $role
    ]);

    $id = $statement->fetchColumn();

    if ($id === false) {

        throw new RuntimeException(
            "No existing {$role} account found."
        );
    }

    return (int) $id;
}

function loginAs(int $userId): void
{
    $user = (new User())->getById($userId);

    if ($user === null) {

        throw new RuntimeException(
            'Test account not found.'
        );
    }

    Session::login($user);
}

function verifyPrivacy(
    string $label,
    array $data
): void {

    $protected = [
        'password',
        'password_hash',
        'session_id',
        'csrf_token',
        'stack_trace',
        'database_password'
    ];

    $found = [];

    $iterator = new RecursiveIteratorIterator(
        new RecursiveArrayIterator($data),
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($iterator as $key => $value) {

        if (in_array($key, $protected, true)) {

            $found[] = $key;
        }
    }

    foreach ($protected as $field) {

        check(
            "{$label}: excludes {$field}",
            !in_array($field, $found, true)
        );
    }
}

function inspectAnalytics(
    string $label,
    callable $callback
): array {

    echo "\n{$label}\n";

    try {

        $result = $callback();

        check(
            "{$label}: returns an array",
            is_array($result)
        );

        if (!is_array($result)) {
            return [];
        }

        check(
            "{$label}: JSON serialisation successful",
            json_encode(
                $result,
                JSON_UNESCAPED_UNICODE
                | JSON_THROW_ON_ERROR
            ) !== false
        );

        verifyPrivacy($label, $result);

        echo json_encode(
            $result,
            JSON_PRETTY_PRINT
            | JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES
            | JSON_THROW_ON_ERROR
        ) . PHP_EOL;

        return $result;

    } catch (Throwable $exception) {

        check(
            "{$label}: execution successful",
            false
        );

        echo '  Exception: '
            . get_class($exception)
            . PHP_EOL;

        return [];
    }
}

function findSubmissionCounts(array $data): ?array
{
    $aliases = [
        'total_submissions' => [
            'total_submissions'
        ],

        'pending' => [
            'pending',
            'pending_submissions'
        ],

        'approved' => [
            'approved',
            'approved_submissions'
        ],

        'rejected' => [
            'rejected',
            'rejected_submissions'
        ]
    ];

    $result = [];

    foreach ($aliases as $field => $keys) {

        foreach ($keys as $key) {

            if (
                array_key_exists($key, $data)
                && is_numeric($data[$key])
            ) {

                $result[$field] = (int) $data[$key];

                break;
            }
        }
    }

    if (count($result) === count($aliases)) {
        return $result;
    }

    foreach ($data as $value) {

        if (is_array($value)) {

            $found = findSubmissionCounts($value);

            if ($found !== null) {
                return $found;
            }
        }
    }

    return null;
}

function verifyGlobalCounts(
    PDO $pdo,
    array $response
): void {

    $expected = $pdo->query(
        "SELECT
            COUNT(*) AS total_submissions,
            COALESCE(
                SUM(status = 'Pending'), 0
            ) AS pending,
            COALESCE(
                SUM(status = 'Approved'), 0
            ) AS approved,
            COALESCE(
                SUM(status = 'Rejected'), 0
            ) AS rejected
         FROM recipe_submissions"
    )->fetch(PDO::FETCH_ASSOC);

    $expected = array_map('intval', $expected);

    $actual = findSubmissionCounts($response);

    check(
        'Global submission counts available',
        $actual !== null
    );

    if ($actual === null) {
        return;
    }

    foreach ($expected as $field => $value) {

        check(
            "Global {$field} matches database",
            ($actual[$field] ?? -1) === $value
        );
    }

    check(
        'Global status totals are consistent',
        $actual['total_submissions'] === (
            $actual['pending']
            + $actual['approved']
            + $actual['rejected']
        )
    );
}

ob_start();

try {

    Session::start();

    echo str_repeat('=', 65) . PHP_EOL;

    echo "TASTEORA AI\n";

    echo "ADVANCED ADMINISTRATOR ANALYTICS TESTS\n";

    echo str_repeat('=', 65) . PHP_EOL;

    $pdo = getDatabaseConnection();

    $baseline = getTableCounts($pdo);

    /*
    |--------------------------------------------------------------------------
    | Existing development accounts
    |--------------------------------------------------------------------------
    */

    $adminId = getExistingUserId(
        $pdo,
        'admin'
    );

    $userId = getExistingUserId(
        $pdo,
        'user'
    );

    check(
        'Existing administrator account available',
        $adminId > 0
    );

    check(
        'Existing regular user account available',
        $userId > 0
    );

    /*
    |--------------------------------------------------------------------------
    | Guest security
    |--------------------------------------------------------------------------
    */

    echo "\nGUEST SECURITY TESTS\n";

    Session::logout();

    expectException(
        'Guest cannot access administrator analytics',
        static function (): void {

            (new RecipeSubmissionService())
                ->getAdminAnalytics(6);
        },
        AuthenticationException::class
    );

    /*
    |--------------------------------------------------------------------------
    | Regular user security
    |--------------------------------------------------------------------------
    */

    echo "\nREGULAR USER SECURITY TESTS\n";

    loginAs($userId);

    expectException(
        'Regular user cannot access administrator analytics',
        static function (): void {

            (new RecipeSubmissionService())
                ->getAdminAnalytics(6);
        },
        AuthorizationException::class
    );

    /*
    |--------------------------------------------------------------------------
    | Administrator authentication
    |--------------------------------------------------------------------------
    */

    echo "\nADMINISTRATOR AUTHENTICATION\n";

    loginAs($adminId);

    check(
        'Administrator role verified',
        AuthMiddleware::isAdmin()
    );

    check(
        'Administrator dashboard permission granted',
        AuthMiddleware::hasPermission(
            'admin.dashboard'
        )
    );

    $statistics = new SubmissionStatistics();

    $service = new RecipeSubmissionService();

    /*
    |--------------------------------------------------------------------------
    | Global statistics
    |--------------------------------------------------------------------------
    */

    $global = inspectAnalytics(
        'GLOBAL STATISTICS',
        static fn() =>
            $statistics->getGlobalStatistics()
    );

    verifyGlobalCounts($pdo, $global);

    /*
    |--------------------------------------------------------------------------
    | Contributor statistics
    |--------------------------------------------------------------------------
    */

    inspectAnalytics(
        'CONTRIBUTOR STATISTICS',
        static fn() =>
            $statistics->getContributorStatistics(
                $userId
            )
    );

    /*
    |--------------------------------------------------------------------------
    | Moderation processing time
    |--------------------------------------------------------------------------
    */

    inspectAnalytics(
        'MODERATION PROCESSING TIME',
        static fn() =>
            $statistics->getModerationTime()
    );

    /*
    |--------------------------------------------------------------------------
    | Top contributors
    |--------------------------------------------------------------------------
    */

    inspectAnalytics(
        'TOP CONTRIBUTORS',
        static fn() =>
            $statistics->getTopContributors(
                10,
                1
            )
    );

    /*
    |--------------------------------------------------------------------------
    | Regional analytics
    |--------------------------------------------------------------------------
    */

    inspectAnalytics(
        'REGIONAL STATISTICS',
        static fn() =>
            $statistics->getRegionalStatistics(20)
    );

    /*
    |--------------------------------------------------------------------------
    | Category analytics
    |--------------------------------------------------------------------------
    */

    inspectAnalytics(
        'CATEGORY STATISTICS',
        static fn() =>
            $statistics->getCategoryStatistics(20)
    );

    /*
    |--------------------------------------------------------------------------
    | Dietary analytics
    |--------------------------------------------------------------------------
    */

    inspectAnalytics(
        'DIETARY STATISTICS',
        static fn() =>
            $statistics->getDietaryStatistics(20)
    );

    /*
    |--------------------------------------------------------------------------
    | Difficulty analytics
    |--------------------------------------------------------------------------
    */

    inspectAnalytics(
        'DIFFICULTY STATISTICS',
        static fn() =>
            $statistics->getDifficultyStatistics(20)
    );

    /*
    |--------------------------------------------------------------------------
    | Monthly trends
    |--------------------------------------------------------------------------
    */

    foreach ([1, 3, 6, 12, 24] as $months) {

        inspectAnalytics(
            "MONTHLY TRENDS: {$months} MONTHS",
            static fn() =>
                $statistics->getMonthlyTrends(
                    $months
                )
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Reviewer analytics
    |--------------------------------------------------------------------------
    */

    inspectAnalytics(
        'REVIEWER STATISTICS',
        static fn() =>
            $statistics->getReviewerStatistics(10)
    );

    /*
    |--------------------------------------------------------------------------
    | Pending queue analytics
    |--------------------------------------------------------------------------
    */

    inspectAnalytics(
        'PENDING QUEUE STATISTICS',
        static fn() =>
            $statistics->getPendingQueueStatistics()
    );

    /*
    |--------------------------------------------------------------------------
    | Combined dashboard analytics
    |--------------------------------------------------------------------------
    */

    inspectAnalytics(
        'COMBINED DASHBOARD ANALYTICS',
        static fn() =>
            $statistics->getDashboardAnalytics(6)
    );

    /*
    |--------------------------------------------------------------------------
    | Administrator service integration
    |--------------------------------------------------------------------------
    */

    inspectAnalytics(
        'ADMINISTRATOR ANALYTICS SERVICE',
        static fn() =>
            $service->getAdminAnalytics(6)
    );

    /*
    |--------------------------------------------------------------------------
    | Repeatability
    |--------------------------------------------------------------------------
    */

    echo "\nANALYTICS REPEATABILITY TESTS\n";

    $secondGlobal =
        $statistics->getGlobalStatistics();

    $firstCounts = findSubmissionCounts($global);

    $secondCounts =
        findSubmissionCounts($secondGlobal);

    check(
        'Repeated global statistics remain consistent',
        $firstCounts !== null
        && $firstCounts === $secondCounts
    );

    /*
    |--------------------------------------------------------------------------
    | Read-only database verification
    |--------------------------------------------------------------------------
    */

    echo "\nDATABASE INTEGRITY TESTS\n";

    $finalCounts = getTableCounts($pdo);

    foreach ($baseline as $table => $count) {

        check(
            "{$table} row count unchanged",
            $finalCounts[$table] === $count
        );

        echo "  Before: {$count}";

        echo " | After: {$finalCounts[$table]}\n";
    }

} catch (Throwable $exception) {

    $failed++;

    echo "\n[FAIL] Unexpected test exception\n";

    echo 'Type: '
        . get_class($exception)
        . PHP_EOL;

    echo 'Message: '
        . $exception->getMessage()
        . PHP_EOL;

    echo 'Line: '
        . $exception->getLine()
        . PHP_EOL;

} finally {

    try {

        Session::logout();

        check(
            'Test session cleaned up',
            true
        );

    } catch (Throwable $exception) {

        check(
            'Test session cleaned up',
            false
        );
    }
}

echo PHP_EOL;

echo str_repeat('=', 65) . PHP_EOL;

echo "ADVANCED ANALYTICS TEST RESULTS\n";

echo str_repeat('=', 65) . PHP_EOL;

echo 'Total tests : '
    . ($passed + $failed)
    . PHP_EOL;

echo "Passed      : {$passed}\n";

echo "Failed      : {$failed}\n";

echo 'Status      : '
    . ($failed === 0 && $passed > 0
        ? 'PASSED'
        : 'FAILED')
    . PHP_EOL;

echo str_repeat('=', 65) . PHP_EOL;

ob_end_flush();

exit(
    $failed === 0 && $passed > 0
        ? 0
        : 1
);
