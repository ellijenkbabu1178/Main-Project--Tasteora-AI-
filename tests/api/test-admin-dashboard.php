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
require_once $root . '/backend/models/RecipeSubmission.php';
require_once $root . '/backend/models/SubmissionStatistics.php';
require_once $root . '/backend/services/RecipeModerationService.php';
require_once $root . '/backend/services/RecipePublishingService.php';
require_once $root . '/backend/services/RecipeRejectionService.php';

$passed = 0;
$failed = 0;

$pdo = null;
$baseline = null;

$temporaryUsers = [];
$temporarySubmissions = [];

$contributorId = null;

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

function getExpectedStatistics(PDO $pdo): array
{
    $statement = $pdo->query(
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
    );

    $result = $statement->fetch(PDO::FETCH_ASSOC);

    return array_map('intval', $result);
}

function createTemporaryUser(
    PDO $pdo,
    string $role
): int {

    global $temporaryUsers;

    $statement = $pdo->prepare(
        'INSERT INTO users
            (name, email, password, role)
         VALUES
            (:name, :email, :password, :role)'
    );

    $statement->execute([

        'name' => 'Dashboard Test ' . $role,

        'email' => 'admin.dashboard.'
            . bin2hex(random_bytes(10))
            . '@example.com',

        'password' => password_hash(
            bin2hex(random_bytes(24)),
            PASSWORD_BCRYPT
        ),

        'role' => $role
    ]);

    $id = (int) $pdo->lastInsertId();

    $temporaryUsers[] = $id;

    return $id;
}

function loginAs(int $userId): void
{
    $user = (new User())->getById($userId);

    if ($user === null) {

        throw new RuntimeException(
            'Temporary user not found.'
        );
    }

    Session::login($user);
}

function createSubmission(
    int $userId,
    string $title,
    array $ingredients
): int {

    global $temporarySubmissions;

    $id = (new RecipeSubmission())->create([

        'user_id' => $userId,

        'title' => $title,

        'description' =>
            'Temporary administrator dashboard test.',

        'ingredients' => $ingredients,

        'instructions' =>
            'Combine ingredients and cook until ready.',

        'prep_time' => 10,

        'cooking_time' => 20,

        'servings' => 4,

        'difficulty' => 'Easy',

        'region' => 'Kerala',

        'category' => 'Main Course',

        'dietary_type' => 'Vegan',

        'image' => null
    ]);

    $temporarySubmissions[] = $id;

    return $id;
}

/*
|--------------------------------------------------------------------------
| Locate submission statistics within a dashboard response
|--------------------------------------------------------------------------
|
| The dashboard may return statistics directly or inside
| a nested summary object.
|
*/

function findStatistics(array $data): ?array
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

            $found = findStatistics($value);

            if ($found !== null) {

                return $found;
            }
        }
    }

    return null;
}

function verifyStatistics(
    string $label,
    array $response,
    array $expected
): void {

    $actual = findStatistics($response);

    check(
        "{$label}: statistics available",
        $actual !== null
    );

    if ($actual === null) {

        echo "  Available response:\n";

        echo json_encode(
            $response,
            JSON_PRETTY_PRINT
            | JSON_UNESCAPED_UNICODE
        ) . PHP_EOL;

        return;
    }

    foreach ($expected as $field => $value) {

        check(
            "{$label}: {$field} correct",
            ($actual[$field] ?? -1) === $value
        );

        echo "  Expected: {$value}";

        echo ' | Actual: '
            . ($actual[$field] ?? 'Missing')
            . PHP_EOL;
    }

    check(
        "{$label}: status totals are consistent",
        $actual['total_submissions']
            === (
                $actual['pending']
                + $actual['approved']
                + $actual['rejected']
            )
    );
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
        'stack_trace'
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

ob_start();

try {

    Session::start();

    echo str_repeat('=', 65) . PHP_EOL;

    echo "TASTEORA AI\n";

    echo "ADMINISTRATOR DASHBOARD TESTS\n";

    echo str_repeat('=', 65) . PHP_EOL;

    $pdo = getDatabaseConnection();

    $baseline = getTableCounts($pdo);

    $originalStatistics =
        getExpectedStatistics($pdo);

    /*
    |--------------------------------------------------------------------------
    | Existing ingredient fixtures
    |--------------------------------------------------------------------------
    */

    $existingIngredients = $pdo->query(
        'SELECT id, name
         FROM ingredients
         ORDER BY id ASC
         LIMIT 2'
    )->fetchAll(PDO::FETCH_ASSOC);

    if (count($existingIngredients) !== 2) {

        throw new RuntimeException(
            'At least two existing ingredients are required.'
        );
    }

    $ingredients = [

        [
            'name' => $existingIngredients[0]['name'],
            'quantity' => '2',
            'unit' => 'cups'
        ],

        [
            'name' => $existingIngredients[1]['name'],
            'quantity' => '1',
            'unit' => 'cup'
        ]
    ];

    /*
    |--------------------------------------------------------------------------
    | Temporary users
    |--------------------------------------------------------------------------
    */

    echo "\nTEMPORARY USER CREATION\n";

    $adminId = createTemporaryUser(
        $pdo,
        'admin'
    );

    $contributorId = createTemporaryUser(
        $pdo,
        'user'
    );

    check(
        'Temporary administrator created',
        $adminId > 0
    );

    check(
        'Temporary contributor created',
        $contributorId > 0
    );

    /*
    |--------------------------------------------------------------------------
    | Guest access protection
    |--------------------------------------------------------------------------
    */

    echo "\nGUEST SECURITY TESTS\n";

    Session::logout();

    expectException(
        'Guest cannot access administrator dashboard',
        static function (): void {

            (new RecipeModerationService())
                ->getDashboardSummary();
        },
        AuthenticationException::class
    );

    /*
    |--------------------------------------------------------------------------
    | Regular user access protection
    |--------------------------------------------------------------------------
    */

    echo "\nREGULAR USER SECURITY TESTS\n";

    loginAs($contributorId);

    expectException(
        'Regular user cannot access administrator dashboard',
        static function (): void {

            (new RecipeModerationService())
                ->getDashboardSummary();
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

    $service = new RecipeModerationService();

    $statistics = new SubmissionStatistics();

    /*
    |--------------------------------------------------------------------------
    | Baseline dashboard verification
    |--------------------------------------------------------------------------
    */

    echo "\nBASELINE DASHBOARD TESTS\n";

    $initialDashboard =
        $service->getDashboardSummary();

    $initialStatistics =
        $statistics->getGlobalStatistics();

    check(
        'Initial dashboard response available',
        is_array($initialDashboard)
        && $initialDashboard !== []
    );

    verifyStatistics(
        'Initial dashboard',
        $initialDashboard,
        $originalStatistics
    );

    verifyStatistics(
        'Initial global statistics',
        $initialStatistics,
        $originalStatistics
    );

    /*
    |--------------------------------------------------------------------------
    | Create four pending submissions
    |--------------------------------------------------------------------------
    */

    echo "\nPENDING SUBMISSION CREATION\n";

    loginAs($contributorId);

    $suffix = bin2hex(random_bytes(8));

    $pendingOne = createSubmission(
        $contributorId,
        'Dashboard Pending One ' . $suffix,
        $ingredients
    );

    $pendingTwo = createSubmission(
        $contributorId,
        'Dashboard Pending Two ' . $suffix,
        $ingredients
    );

    $approvalId = createSubmission(
        $contributorId,
        'Dashboard Approval ' . $suffix,
        $ingredients
    );

    $rejectionId = createSubmission(
        $contributorId,
        'Dashboard Rejection ' . $suffix,
        $ingredients
    );

    check(
        'Four temporary submissions created',
        count($temporarySubmissions) === 4
    );

    /*
    |--------------------------------------------------------------------------
    | Verify live pending statistics
    |--------------------------------------------------------------------------
    */

    echo "\nLIVE PENDING STATISTICS TESTS\n";

    loginAs($adminId);

    $expectedPending =
        getExpectedStatistics($pdo);

    check(
        'Total submissions increased by four',
        $expectedPending['total_submissions']
            === $originalStatistics['total_submissions'] + 4
    );

    check(
        'Pending submissions increased by four',
        $expectedPending['pending']
            === $originalStatistics['pending'] + 4
    );

    $pendingDashboard =
        $service->getDashboardSummary();

    verifyStatistics(
        'Dashboard after submissions',
        $pendingDashboard,
        $expectedPending
    );

    verifyStatistics(
        'Global statistics after submissions',
        $statistics->getGlobalStatistics(),
        $expectedPending
    );

    /*
    |--------------------------------------------------------------------------
    | Approve one submission
    |--------------------------------------------------------------------------
    */

    echo "\nAPPROVAL STATISTICS TESTS\n";

    $published = (new RecipePublishingService())
        ->publishSubmission(
            $approvalId,
            false,
            false
        );

    check(
        'Temporary recipe published',
        ($published['published'] ?? null) === true
    );

    $expectedApproved =
        getExpectedStatistics($pdo);

    check(
        'Approved count increased by one',
        $expectedApproved['approved']
            === $originalStatistics['approved'] + 1
    );

    check(
        'Pending count decreased after approval',
        $expectedApproved['pending']
            === $expectedPending['pending'] - 1
    );

    verifyStatistics(
        'Dashboard after approval',
        $service->getDashboardSummary(),
        $expectedApproved
    );

    /*
    |--------------------------------------------------------------------------
    | Reject one submission
    |--------------------------------------------------------------------------
    */

    echo "\nREJECTION STATISTICS TESTS\n";

    $rejected = (new RecipeRejectionService())
        ->rejectSubmission(
            $rejectionId,
            'Please improve the recipe instructions.'
        );

    check(
        'Temporary submission rejected',
        ($rejected['status'] ?? null) === 'Rejected'
    );

    $expectedFinal =
        getExpectedStatistics($pdo);

    check(
        'Rejected count increased by one',
        $expectedFinal['rejected']
            === $originalStatistics['rejected'] + 1
    );

    check(
        'Two additional pending submissions remain',
        $expectedFinal['pending']
            === $originalStatistics['pending'] + 2
    );

    check(
        'Total submissions remain unchanged by moderation',
        $expectedFinal['total_submissions']
            === $originalStatistics['total_submissions'] + 4
    );

    /*
    |--------------------------------------------------------------------------
    | Final dashboard statistics
    |--------------------------------------------------------------------------
    */

    echo "\nFINAL DASHBOARD STATISTICS\n";

    $beforeInspection = getTableCounts($pdo);

    $model = new RecipeSubmission();

    $originalRecords = [];

    foreach ($temporarySubmissions as $id) {

        $originalRecords[$id] = $model->getById($id);
    }

    $dashboard =
        $service->getDashboardSummary();

    $globalStatistics =
        $statistics->getGlobalStatistics();

    verifyStatistics(
        'Final administrator dashboard',
        $dashboard,
        $expectedFinal
    );

    verifyStatistics(
        'Final global statistics',
        $globalStatistics,
        $expectedFinal
    );

    /*
    |--------------------------------------------------------------------------
    | Pending moderation queue
    |--------------------------------------------------------------------------
    */

    echo "\nPENDING MODERATION QUEUE TESTS\n";

    $queue = $service->getModerationQueue(
        1,
        100
    );

    check(
        'Moderation queue records available',
        isset($queue['records'])
        && is_array($queue['records'])
    );

    $queueIds = array_map(
        'intval',
        array_column(
            $queue['records'] ?? [],
            'id'
        )
    );

    /*
     * Search additional pages if the existing
     * moderation queue contains over 100 records.
     */

    $totalPages = (int) (
        $queue['pagination']['total_pages'] ?? 1
    );

    for ($page = 2; $page <= $totalPages; $page++) {

        $nextPage = $service->getModerationQueue(
            $page,
            100
        );

        $queueIds = array_merge(
            $queueIds,
            array_map(
                'intval',
                array_column(
                    $nextPage['records'] ?? [],
                    'id'
                )
            )
        );
    }

    check(
        'First pending submission appears in queue',
        in_array($pendingOne, $queueIds, true)
    );

    check(
        'Second pending submission appears in queue',
        in_array($pendingTwo, $queueIds, true)
    );

    check(
        'Approved submission excluded from queue',
        !in_array($approvalId, $queueIds, true)
    );

    check(
        'Rejected submission excluded from queue',
        !in_array($rejectionId, $queueIds, true)
    );

    /*
    |--------------------------------------------------------------------------
    | Privacy verification
    |--------------------------------------------------------------------------
    */

    echo "\nRESPONSE PRIVACY TESTS\n";

    verifyPrivacy(
        'Administrator dashboard',
        $dashboard
    );

    verifyPrivacy(
        'Global statistics',
        $globalStatistics
    );

    verifyPrivacy(
        'Moderation queue',
        $queue
    );

    /*
    |--------------------------------------------------------------------------
    | Read-only verification
    |--------------------------------------------------------------------------
    */

    echo "\nREAD-ONLY OPERATION TESTS\n";

    $afterInspection = getTableCounts($pdo);

    foreach ($beforeInspection as $table => $count) {

        check(
            "{$table} unchanged during dashboard inspection",
            $afterInspection[$table] === $count
        );
    }

    foreach ($originalRecords as $id => $record) {

        check(
            "Submission {$id} remains unchanged",
            $model->getById($id) === $record
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Display actual dashboard responses
    |--------------------------------------------------------------------------
    */

    echo "\nACTUAL ADMINISTRATOR DASHBOARD\n";

    echo json_encode(
        $dashboard,
        JSON_PRETTY_PRINT
        | JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_THROW_ON_ERROR
    ) . PHP_EOL;

    echo "\nACTUAL GLOBAL STATISTICS\n";

    echo json_encode(
        $globalStatistics,
        JSON_PRETTY_PRINT
        | JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_THROW_ON_ERROR
    ) . PHP_EOL;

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

    echo "\nTEMPORARY DATA CLEANUP\n";

    try {

        Session::logout();

    } catch (Throwable $exception) {

        check('Session cleanup', false);
    }

    if ($pdo instanceof PDO) {

        /*
         * Remove temporary submissions.
         */

        foreach ($temporarySubmissions as $id) {

            try {

                $statement = $pdo->prepare(
                    'DELETE FROM recipe_submissions
                     WHERE id = :id'
                );

                $statement->execute([
                    'id' => $id
                ]);

                check(
                    "Temporary submission {$id} removed",
                    $statement->rowCount() === 1
                );

            } catch (Throwable $exception) {

                check(
                    "Temporary submission {$id} removed",
                    false
                );
            }
        }

        /*
         * Remove recipes belonging to the dedicated
         * temporary contributor.
         */

        if ($contributorId !== null) {

            try {

                $statement = $pdo->prepare(
                    'DELETE FROM recipes
                     WHERE created_by = :user_id'
                );

                $statement->execute([
                    'user_id' => $contributorId
                ]);

                echo 'Temporary published recipes removed: '
                    . $statement->rowCount()
                    . PHP_EOL;

            } catch (Throwable $exception) {

                check(
                    'Temporary published recipe cleanup',
                    false
                );
            }
        }

        /*
         * Remove temporary users.
         */

        foreach ($temporaryUsers as $id) {

            try {

                $statement = $pdo->prepare(
                    'DELETE FROM users
                     WHERE id = :id'
                );

                $statement->execute([
                    'id' => $id
                ]);

                check(
                    "Temporary user {$id} removed",
                    $statement->rowCount() === 1
                );

            } catch (Throwable $exception) {

                check(
                    "Temporary user {$id} removed",
                    false
                );
            }
        }

        /*
         * Verify database baseline restored.
         */

        if ($baseline !== null) {

            try {

                $finalCounts = getTableCounts($pdo);

                foreach ($baseline as $table => $count) {

                    check(
                        "{$table} restored to baseline",
                        $finalCounts[$table] === $count
                    );

                    echo "  Before: {$count}";

                    echo " | After: {$finalCounts[$table]}\n";
                }

                check(
                    'Original submission statistics restored',
                    getExpectedStatistics($pdo)
                        === $originalStatistics
                );

            } catch (Throwable $exception) {

                check(
                    'Final database verification',
                    false
                );
            }
        }
    }
}

echo PHP_EOL;

echo str_repeat('=', 65) . PHP_EOL;

echo "ADMINISTRATOR DASHBOARD TEST RESULTS\n";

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
