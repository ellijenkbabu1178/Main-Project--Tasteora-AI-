<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../../backend/config/database.php';

require_once __DIR__ .
    '/../../backend/config/session.php';

require_once __DIR__ .
    '/../../backend/middleware/AuthMiddleware.php';

require_once __DIR__ .
    '/../../backend/services/RecipeSubmissionService.php';

$passed = 0;
$failed = 0;

$pdo = null;
$baseline = null;

$temporaryUsers = [];
$temporaryRecipes = [];

$token = bin2hex(random_bytes(12));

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
| Assertion helper
|--------------------------------------------------------------------------
*/

function check(
    string $label,
    bool $condition
): void {

    global $passed, $failed;

    echo ($condition ? '[PASS] ' : '[FAIL] ')
        . $label . PHP_EOL;

    if ($condition) {
        $passed++;
    } else {
        $failed++;
    }
}

/*
|--------------------------------------------------------------------------
| Expected rejection helper
|--------------------------------------------------------------------------
*/

function expectRejection(
    string $label,
    callable $operation,
    string $expectedException
): void {

    try {

        $operation();

        check($label, false);

    } catch (Throwable $exception) {

        check(
            $label,
            $exception instanceof $expectedException
        );

        echo "Exception: "
            . get_class($exception)
            . PHP_EOL;
    }
}

/*
|--------------------------------------------------------------------------
| Database count snapshot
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
| Create temporary user
|--------------------------------------------------------------------------
*/

function createTestUser(
    PDO $pdo,
    string $email,
    string $name,
    string $role = 'user'
): array {

    $statement = $pdo->prepare(
        "INSERT INTO users
            (name, email, password, role)
         VALUES
            (:name, :email, :password, :role)"
    );

    $statement->execute([
        'name' => $name,
        'email' => $email,
        'password' => password_hash(
            bin2hex(random_bytes(24)),
            PASSWORD_BCRYPT
        ),
        'role' => $role
    ]);

    return [
        'id' => (int) $pdo->lastInsertId(),
        'name' => $name,
        'email' => $email,
        'role' => $role
    ];
}

/*
|--------------------------------------------------------------------------
| Authenticate temporary user
|--------------------------------------------------------------------------
*/

function loginAs(array $user): void
{
    Session::start();

    Session::logout();

    Session::login($user);
}

/*
|--------------------------------------------------------------------------
| Create temporary submission
|--------------------------------------------------------------------------
*/

function createSubmission(
    RecipeSubmissionService $service,
    string $title
): int {

    $result = $service->submitRecipe([

        'title' => $title,

        'description' =>
            'Temporary contributor dashboard recipe.',

        'ingredients' => [
            [
                'name' => 'Coconut',
                'quantity' => '1',
                'unit' => 'cup'
            ],
            [
                'name' => 'Rice Flour',
                'quantity' => '2',
                'unit' => 'cups'
            ]
        ],

        'instructions' =>
            'Prepare and cook the ingredients.',

        'prep_time' => 15,
        'cooking_time' => 25,
        'servings' => 4,
        'difficulty' => 'Easy',
        'region' => 'Kerala',
        'category' => 'Breakfast',
        'dietary_type' => 'Vegan',
        'image' => null
    ]);

    $id = (int) (
        $result['submission_id'] ?? 0
    );

    if ($id <= 0) {

        throw new RuntimeException(
            'Submission identifier missing.'
        );
    }

    return $id;
}

/*
|--------------------------------------------------------------------------
| Create approved fixture
|--------------------------------------------------------------------------
*/

function approveFixture(
    PDO $pdo,
    int $submissionId,
    int $ownerId,
    int $reviewerId,
    string $recipeTitle
): array {

    $pdo->beginTransaction();

    try {

        $statement = $pdo->prepare(
            "INSERT INTO recipes
                (
                    title,
                    description,
                    instructions,
                    difficulty,
                    created_by
                )
             VALUES
                (
                    :title,
                    :description,
                    :instructions,
                    'Easy',
                    :created_by
                )"
        );

        $statement->execute([
            'title' => $recipeTitle,
            'description' =>
                'Temporary dashboard fixture.',
            'instructions' =>
                'Temporary cooking instructions.',
            'created_by' => $ownerId
        ]);

        $recipeId = (int) $pdo->lastInsertId();

        $statement = $pdo->prepare(
            "UPDATE recipe_submissions

             SET status = 'Approved',
                 reviewed_by = :reviewer,
                 reviewed_at = NOW(),
                 published_recipe_id = :recipe

             WHERE id = :id
               AND user_id = :owner
               AND status = 'Pending'"
        );

        $statement->execute([
            'reviewer' => $reviewerId,
            'recipe' => $recipeId,
            'id' => $submissionId,
            'owner' => $ownerId
        ]);

        if ($statement->rowCount() !== 1) {

            throw new RuntimeException(
                'Approved fixture creation failed.'
            );
        }

        $pdo->commit();

        return [
            'id' => $recipeId,
            'title' => $recipeTitle
        ];

    } catch (Throwable $exception) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $exception;
    }
}

/*
|--------------------------------------------------------------------------
| Create rejected fixture
|--------------------------------------------------------------------------
*/

function rejectFixture(
    PDO $pdo,
    int $submissionId,
    int $ownerId,
    int $reviewerId
): void {

    $statement = $pdo->prepare(
        "UPDATE recipe_submissions

         SET status = 'Rejected',
             reviewed_by = :reviewer,
             reviewed_at = NOW(),
             rejection_reason = :reason

         WHERE id = :id
           AND user_id = :owner
           AND status = 'Pending'"
    );

    $statement->execute([
        'reviewer' => $reviewerId,
        'reason' =>
            'Please improve the cooking instructions.',
        'id' => $submissionId,
        'owner' => $ownerId
    ]);

    if ($statement->rowCount() !== 1) {

        throw new RuntimeException(
            'Rejected fixture creation failed.'
        );
    }
}

/*
|--------------------------------------------------------------------------
| Read independent statistics from database
|--------------------------------------------------------------------------
*/

function getExpectedStatistics(
    PDO $pdo,
    int $userId
): array {

    $statement = $pdo->prepare(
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

         FROM recipe_submissions

         WHERE user_id = :user_id"
    );

    $statement->execute([
        'user_id' => $userId
    ]);

    $record = $statement->fetch(
        PDO::FETCH_ASSOC
    );

    return array_map(
        fn($value): int => (int) $value,
        $record
    );
}

/*
|--------------------------------------------------------------------------
| Find fields inside nested response arrays
|--------------------------------------------------------------------------
*/

function findFields(
    array $data,
    string $key
): array {

    $values = [];

    foreach ($data as $field => $value) {

        if ($field === $key) {
            $values[] = $value;
        }

        if (is_array($value)) {

            $values = array_merge(
                $values,
                findFields($value, $key)
            );
        }
    }

    return $values;
}

/*
|--------------------------------------------------------------------------
| Verify statistics fields
|--------------------------------------------------------------------------
*/

function checkStatistics(
    string $label,
    array $actual,
    array $expected
): void {

    foreach ($expected as $field => $value) {

        $values = findFields(
            $actual,
            $field
        );

        $valid = count($values) > 0;

        foreach ($values as $actualValue) {

            if (
                !is_numeric($actualValue) ||

                (float) $actualValue
                    !== (float) $value
            ) {

                $valid = false;
            }
        }

        check(
            "{$label}: {$field} equals {$value}",
            $valid
        );

        if (!$valid) {

            echo "Expected statistics field: "
                . $field . PHP_EOL;
        }
    }
}

/*
|--------------------------------------------------------------------------
| Extract recent submission records
|--------------------------------------------------------------------------
*/

function getRecentRecords(
    array $dashboard
): array {

    $matches = findFields(
        $dashboard,
        'recent_submissions'
    );

    if (
        count($matches) !== 1 ||

        !is_array($matches[0])
    ) {

        throw new RuntimeException(
            'Expected recent_submissions array missing.'
        );
    }

    $records = $matches[0];

    if (
        isset($records['records']) &&

        is_array($records['records'])
    ) {

        $records = $records['records'];
    }

    if (!array_is_list($records)) {

        throw new RuntimeException(
            'Recent submissions must be a list.'
        );
    }

    return $records;
}

/*
|--------------------------------------------------------------------------
| Extract submission identifiers
|--------------------------------------------------------------------------
*/

function getRecordIds(
    array $records
): array {

    return array_map(

        fn(array $record): int =>
            (int) (
                $record['id']
                ?? $record['submission_id']
                ?? 0
            ),

        $records
    );
}

/*
|--------------------------------------------------------------------------
| Privacy verification
|--------------------------------------------------------------------------
*/

function checkPrivacy(
    string $label,
    array $response
): void {

    foreach ([
        'password',
        'password_hash',
        'csrf_token',
        'session_id',
        'admin_notes'
    ] as $field) {

        check(
            "{$label} excludes {$field}",

            findFields(
                $response,
                $field
            ) === []
        );
    }
}

/*
|--------------------------------------------------------------------------
| Capture complete submission records
|--------------------------------------------------------------------------
*/

function getSubmissionSnapshot(
    PDO $pdo,
    array $userIds
): array {

    $placeholders = implode(
        ',',
        array_fill(
            0,
            count($userIds),
            '?'
        )
    );

    $statement = $pdo->prepare(
        "SELECT *
         FROM recipe_submissions
         WHERE user_id IN ({$placeholders})
         ORDER BY id"
    );

    $statement->execute($userIds);

    return $statement->fetchAll(
        PDO::FETCH_ASSOC
    );
}

/*
|--------------------------------------------------------------------------
| Start test execution
|--------------------------------------------------------------------------
*/

ob_start();

echo "========================================\n";
echo "TASTEORA AI\n";
echo "CONTRIBUTOR DASHBOARD TESTS\n";
echo "========================================\n";

try {

    /*
    |--------------------------------------------------------------------------
    | 1. Database baseline
    |--------------------------------------------------------------------------
    */

    $pdo = getDatabaseConnection();

    if (
        $pdo->query(
            "SELECT DATABASE()"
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

    echo "\nDATABASE BASELINE\n";

    echo json_encode(
        $baseline,
        JSON_PRETTY_PRINT |
        JSON_THROW_ON_ERROR
    ) . PHP_EOL;

    /*
    |--------------------------------------------------------------------------
    | 2. Create temporary accounts
    |--------------------------------------------------------------------------
    */

    $userA = createTestUser(
        $pdo,
        "submission.dashboard.a.{$token}@example.com",
        'Dashboard Test User A'
    );

    $temporaryUsers[] = $userA;

    $userB = createTestUser(
        $pdo,
        "submission.dashboard.b.{$token}@example.com",
        'Dashboard Test User B'
    );

    $temporaryUsers[] = $userB;

    $emptyUser = createTestUser(
        $pdo,
        "submission.dashboard.empty.{$token}@example.com",
        'Dashboard Empty User'
    );

    $temporaryUsers[] = $emptyUser;

    $admin = createTestUser(
        $pdo,
        "submission.dashboard.admin.{$token}@example.com",
        'Dashboard Test Administrator',
        'admin'
    );

    $temporaryUsers[] = $admin;

    check(
        'Four temporary accounts created',
        count($temporaryUsers) === 4
    );

    /*
    |--------------------------------------------------------------------------
    | 3. Create User A submissions
    |--------------------------------------------------------------------------
    */

    loginAs($userA);

    $service = new RecipeSubmissionService();

    $userAIds = [];

    for ($i = 1; $i <= 8; $i++) {

        $userAIds[] = createSubmission(
            $service,
            "Temporary Dashboard A {$i} {$token}"
        );
    }

    check(
        'Eight User A submissions created',

        count(array_unique($userAIds)) === 8
    );

    /*
    |--------------------------------------------------------------------------
    | 4. Approve five User A submissions
    |--------------------------------------------------------------------------
    */

    for ($i = 0; $i < 5; $i++) {

        $temporaryRecipes[] = approveFixture(
            $pdo,
            $userAIds[$i],
            $userA['id'],
            $admin['id'],
            "Temporary Dashboard Published {$i} {$token}"
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 5. Reject one User A submission
    |--------------------------------------------------------------------------
    */

    rejectFixture(
        $pdo,
        $userAIds[5],
        $userA['id'],
        $admin['id']
    );

    /*
    |--------------------------------------------------------------------------
    | 6. Create User B submissions
    |--------------------------------------------------------------------------
    */

    loginAs($userB);

    $service = new RecipeSubmissionService();

    $userBIds = [];

    for ($i = 1; $i <= 3; $i++) {

        $userBIds[] = createSubmission(
            $service,
            "Temporary Dashboard B {$i} {$token}"
        );
    }

    rejectFixture(
        $pdo,
        $userBIds[0],
        $userB['id'],
        $admin['id']
    );

    /*
    |--------------------------------------------------------------------------
    | 7. Create administrator personal submission
    |--------------------------------------------------------------------------
    */

    loginAs($admin);

    $service = new RecipeSubmissionService();

    $adminSubmissionId = createSubmission(
        $service,
        "Temporary Dashboard Admin {$token}"
    );

    /*
    |--------------------------------------------------------------------------
    | 8. Verify fixture statistics
    |--------------------------------------------------------------------------
    */

    $expectedA = getExpectedStatistics(
        $pdo,
        $userA['id']
    );

    $expectedB = getExpectedStatistics(
        $pdo,
        $userB['id']
    );

    $expectedEmpty = getExpectedStatistics(
        $pdo,
        $emptyUser['id']
    );

    $expectedAdmin = getExpectedStatistics(
        $pdo,
        $admin['id']
    );

    check(
        'User A fixture distribution correct',

        $expectedA === [
            'total_submissions' => 8,
            'pending' => 2,
            'approved' => 5,
            'rejected' => 1
        ]
    );

    check(
        'User B fixture distribution correct',

        $expectedB === [
            'total_submissions' => 3,
            'pending' => 2,
            'approved' => 0,
            'rejected' => 1
        ]
    );

    check(
        'Empty user has no submissions',

        $expectedEmpty === [
            'total_submissions' => 0,
            'pending' => 0,
            'approved' => 0,
            'rejected' => 0
        ]
    );

    check(
        'Administrator has one personal submission',

        $expectedAdmin === [
            'total_submissions' => 1,
            'pending' => 1,
            'approved' => 0,
            'rejected' => 0
        ]
    );

    /*
    |--------------------------------------------------------------------------
    | 9. Capture records before read operations
    |--------------------------------------------------------------------------
    */

    $testUserIds = [
        $userA['id'],
        $userB['id'],
        $emptyUser['id'],
        $admin['id']
    ];

    $originalSubmissions =
        getSubmissionSnapshot(
            $pdo,
            $testUserIds
        );

    $beforeReads = getTableCounts(
        $pdo,
        $tables
    );

    /*
    |--------------------------------------------------------------------------
    | 10. User A statistics
    |--------------------------------------------------------------------------
    */

    echo "\nUSER A STATISTICS TESTS\n";

    loginAs($userA);

    $service = new RecipeSubmissionService();

    $statistics = $service->getMyStatistics();

    check(
        'Statistics returned as array',
        is_array($statistics)
    );

    checkStatistics(
        'User A statistics',
        $statistics,
        $expectedA
    );

    checkPrivacy(
        'User A statistics',
        $statistics
    );

    /*
    |--------------------------------------------------------------------------
    | 11. User A dashboard
    |--------------------------------------------------------------------------
    */

    echo "\nUSER A DASHBOARD TESTS\n";

    $dashboard = $service->getMyDashboard(5);

    check(
        'Dashboard returned as array',
        is_array($dashboard)
    );

    checkStatistics(
        'User A dashboard',
        $dashboard,
        $expectedA
    );

    checkPrivacy(
        'User A dashboard',
        $dashboard
    );

    $recent = getRecentRecords(
        $dashboard
    );

    check(
        'Dashboard returns five recent submissions',

        count($recent) === 5
    );

    $recentIds = getRecordIds(
        $recent
    );

    foreach ($recentIds as $id) {

        check(
            "Recent submission {$id} belongs to User A",

            in_array(
                $id,
                $userAIds,
                true
            )
        );
    }

    check(
        'Recent submissions contain no duplicate IDs',

        count(array_unique($recentIds))
            === count($recentIds)
    );

    /*
    |--------------------------------------------------------------------------
    | 12. Recent submission limits
    |--------------------------------------------------------------------------
    */

    echo "\nRECENT SUBMISSION LIMIT TESTS\n";

    foreach ([1, 2, 3, 5, 8, 10] as $limit) {

        $dashboard =
            $service->getMyDashboard(
                $limit
            );

        $records = getRecentRecords(
            $dashboard
        );

        check(
            "Recent limit {$limit} respected",

            count($records)
                === min($limit, 8)
        );

        checkStatistics(
            "Limit {$limit} preserves total statistics",
            $dashboard,
            $expectedA
        );

        foreach (
            getRecordIds($records) as $id
        ) {

            check(
                "Limit {$limit}: ownership verified for {$id}",

                in_array(
                    $id,
                    $userAIds,
                    true
                )
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 13. Default dashboard limit
    |--------------------------------------------------------------------------
    */

    $defaultDashboard =
        $service->getMyDashboard();

    check(
        'Default dashboard returns five recent submissions',

        count(
            getRecentRecords(
                $defaultDashboard
            )
        ) === 5
    );

    /*
    |--------------------------------------------------------------------------
    | 14. Recent submission ordering
    |--------------------------------------------------------------------------
    */

    $statement = $pdo->prepare(
        "SELECT id
         FROM recipe_submissions
         WHERE user_id = :user_id
         ORDER BY submitted_at DESC, id DESC
         LIMIT 5"
    );

    $statement->execute([
        'user_id' => $userA['id']
    ]);

    $expectedRecentIds = array_map(
        'intval',
        $statement->fetchAll(
            PDO::FETCH_COLUMN
        )
    );

    check(
        'Recent submissions sorted newest first',

        getRecordIds(
            getRecentRecords(
                $defaultDashboard
            )
        ) === $expectedRecentIds
    );

    /*
    |--------------------------------------------------------------------------
    | 15. User B isolation
    |--------------------------------------------------------------------------
    */

    echo "\nUSER B ISOLATION TESTS\n";

    loginAs($userB);

    $service = new RecipeSubmissionService();

    $statisticsB =
        $service->getMyStatistics();

    checkStatistics(
        'User B statistics',
        $statisticsB,
        $expectedB
    );

    $dashboardB =
        $service->getMyDashboard(5);

    checkStatistics(
        'User B dashboard',
        $dashboardB,
        $expectedB
    );

    $recentB = getRecentRecords(
        $dashboardB
    );

    check(
        'User B dashboard contains three submissions',

        count($recentB) === 3
    );

    foreach (
        getRecordIds($recentB) as $id
    ) {

        check(
            "User B owns submission {$id}",

            in_array(
                $id,
                $userBIds,
                true
            )
        );

        check(
            "Submission {$id} does not belong to User A",

            !in_array(
                $id,
                $userAIds,
                true
            )
        );
    }

    checkPrivacy(
        'User B dashboard',
        $dashboardB
    );

    /*
    |--------------------------------------------------------------------------
    | 16. Empty contributor dashboard
    |--------------------------------------------------------------------------
    */

    echo "\nEMPTY CONTRIBUTOR TESTS\n";

    loginAs($emptyUser);

    $service = new RecipeSubmissionService();

    $emptyStatistics =
        $service->getMyStatistics();

    checkStatistics(
        'Empty user statistics',
        $emptyStatistics,
        $expectedEmpty
    );

    $emptyDashboard =
        $service->getMyDashboard();

    checkStatistics(
        'Empty user dashboard',
        $emptyDashboard,
        $expectedEmpty
    );

    check(
        'Empty dashboard returns no recent submissions',

        getRecentRecords(
            $emptyDashboard
        ) === []
    );

    checkPrivacy(
        'Empty dashboard',
        $emptyDashboard
    );

    /*
    |--------------------------------------------------------------------------
    | 17. Administrator personal dashboard
    |--------------------------------------------------------------------------
    */

    echo "\nADMINISTRATOR ISOLATION TESTS\n";

    loginAs($admin);

    $service = new RecipeSubmissionService();

    $adminStatistics =
        $service->getMyStatistics();

    checkStatistics(
        'Administrator personal statistics',
        $adminStatistics,
        $expectedAdmin
    );

    $adminDashboard =
        $service->getMyDashboard();

    checkStatistics(
        'Administrator personal dashboard',
        $adminDashboard,
        $expectedAdmin
    );

    check(
        'Administrator personal dashboard contains only own submission',

        getRecordIds(
            getRecentRecords(
                $adminDashboard
            )
        ) === [$adminSubmissionId]
    );

    /*
    |--------------------------------------------------------------------------
    | 18. Guest access restrictions
    |--------------------------------------------------------------------------
    */

    echo "\nGUEST ACCESS TESTS\n";

    Session::logout();

    $service = new RecipeSubmissionService();

    expectRejection(
        'Guest cannot access personal statistics',

        fn() =>
            $service->getMyStatistics(),

        AuthenticationException::class
    );

    expectRejection(
        'Guest cannot access personal dashboard',

        fn() =>
            $service->getMyDashboard(),

        AuthenticationException::class
    );

    /*
    |--------------------------------------------------------------------------
    | 19. Session switching verification
    |--------------------------------------------------------------------------
    */

    loginAs($userA);

    $service = new RecipeSubmissionService();

    checkStatistics(
        'User A statistics restored after session switch',

        $service->getMyStatistics(),

        $expectedA
    );

    /*
    |--------------------------------------------------------------------------
    | 20. Read-only database verification
    |--------------------------------------------------------------------------
    */

    echo "\nREAD-ONLY DATABASE TESTS\n";

    check(
        'Dashboard operations preserve submission records',

        getSubmissionSnapshot(
            $pdo,
            $testUserIds
        ) === $originalSubmissions
    );

    check(
        'Dashboard operations preserve all table counts',

        getTableCounts(
            $pdo,
            $tables
        ) === $beforeReads
    );

    check(
        'Exactly twelve temporary submissions created',

        $beforeReads['recipe_submissions']
            === $baseline['recipe_submissions'] + 12
    );

    check(
        'Exactly five temporary recipes created',

        $beforeReads['recipes']
            === $baseline['recipes'] + 5
    );

    check(
        'Exactly four temporary users created',

        $beforeReads['users']
            === $baseline['users'] + 4
    );

    foreach ([
        'ingredients',
        'recipe_ingredients',
        'favourites',
        'ratings_reviews'
    ] as $table) {

        check(
            "{$table} count unchanged",

            $beforeReads[$table]
                === $baseline[$table]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 21. Verify statistics after withdrawal
    |--------------------------------------------------------------------------
    */

    echo "\nDYNAMIC STATISTICS TESTS\n";

    $withdrawId = $userAIds[7];

    $service->withdrawSubmission(
        $withdrawId
    );

    $updatedExpected =
        getExpectedStatistics(
            $pdo,
            $userA['id']
        );

    check(
        'Database statistics updated after withdrawal',

        $updatedExpected === [
            'total_submissions' => 7,
            'pending' => 1,
            'approved' => 5,
            'rejected' => 1
        ]
    );

    checkStatistics(
        'Service statistics updated after withdrawal',

        $service->getMyStatistics(),

        $updatedExpected
    );

    $updatedDashboard =
        $service->getMyDashboard(10);

    checkStatistics(
        'Dashboard updated after withdrawal',

        $updatedDashboard,

        $updatedExpected
    );

    $updatedRecords = getRecentRecords(
        $updatedDashboard
    );

    check(
        'Dashboard now contains seven submissions',

        count($updatedRecords) === 7
    );

    check(
        'Withdrawn submission excluded from dashboard',

        !in_array(
            $withdrawId,
            getRecordIds($updatedRecords),
            true
        )
    );

} catch (Throwable $exception) {

    check(
        'Test execution completed successfully',
        false
    );

    echo "Exception: "
        . get_class($exception)
        . PHP_EOL;

    echo "Message: "
        . $exception->getMessage()
        . PHP_EOL;

} finally {

    /*
    |--------------------------------------------------------------------------
    | 22. Temporary data cleanup
    |--------------------------------------------------------------------------
    */

    echo "\nTEMPORARY DATA CLEANUP\n";

    try {

        if (
            session_status()
                === PHP_SESSION_ACTIVE
        ) {

            Session::logout();
        }

    } catch (Throwable $exception) {

        check(
            'Temporary session cleanup',
            false
        );
    }

    if ($pdo instanceof PDO) {

        foreach ($temporaryUsers as $user) {

            try {

                $statement = $pdo->prepare(
                    "DELETE FROM users

                     WHERE id = :id
                       AND email = :email"
                );

                $statement->execute([
                    'id' => $user['id'],
                    'email' => $user['email']
                ]);

                check(
                    "Temporary user {$user['id']} removed",

                    $statement->rowCount() === 1
                );

            } catch (Throwable $exception) {

                check(
                    "Cleanup user {$user['id']}",
                    false
                );
            }
        }

        foreach ($temporaryRecipes as $recipe) {

            try {

                $statement = $pdo->prepare(
                    "DELETE FROM recipes

                     WHERE id = :id
                       AND title = :title"
                );

                $statement->execute([
                    'id' => $recipe['id'],
                    'title' => $recipe['title']
                ]);

                check(
                    "Temporary recipe {$recipe['id']} removed",

                    $statement->rowCount() === 1
                );

            } catch (Throwable $exception) {

                check(
                    "Cleanup recipe {$recipe['id']}",
                    false
                );
            }
        }

        if ($baseline !== null) {

            try {

                $finalCounts = getTableCounts(
                    $pdo,
                    $tables
                );

                echo "\nFINAL DATABASE COUNTS\n";

                echo json_encode(
                    $finalCounts,
                    JSON_PRETTY_PRINT |
                    JSON_THROW_ON_ERROR
                ) . PHP_EOL;

                foreach ($tables as $table) {

                    check(
                        "{$table} restored to baseline",

                        $finalCounts[$table]
                            === $baseline[$table]
                    );
                }

            } catch (Throwable $exception) {

                check(
                    'Final database verification',
                    false
                );
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| Final test report
|--------------------------------------------------------------------------
*/

echo "\n========================================\n";

echo "CONTRIBUTOR DASHBOARD TEST RESULTS\n";

echo "========================================\n";

echo "Total tests : "
    . ($passed + $failed)
    . PHP_EOL;

echo "Passed      : {$passed}\n";

echo "Failed      : {$failed}\n";

echo "Status      : "
    . ($failed === 0 ? 'PASSED' : 'FAILED')
    . PHP_EOL;

echo "========================================\n";

ob_end_flush();

exit($failed === 0 ? 0 : 1);
