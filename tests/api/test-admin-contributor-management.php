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
require_once $root . '/backend/services/RecipeModerationService.php';
require_once $root . '/backend/services/RecipePublishingService.php';
require_once $root . '/backend/services/RecipeRejectionService.php';

$passed = 0;
$failed = 0;

$temporaryUsers = [];
$temporarySubmissions = [];

$pdo = null;
$baseline = null;
$contributorA = null;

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

function createTemporaryUser(
    PDO $pdo,
    string $role,
    string $name
): int {

    global $temporaryUsers;

    $statement = $pdo->prepare(
        'INSERT INTO users
            (name, email, password, role)
         VALUES
            (:name, :email, :password, :role)'
    );

    $statement->execute([

        'name' => $name,

        'email' => 'admin.contributor.'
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
            'Temporary contributor management test.',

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

function getRecordIds(array $result): array
{
    return array_map(
        'intval',
        array_column(
            $result['records'] ?? [],
            'id'
        )
    );
}

function verifyRecords(
    string $label,
    array $result,
    int $userId,
    int $expectedCount,
    ?string $expectedStatus = null
): void {

    check(
        "{$label}: records array exists",
        isset($result['records'])
        && is_array($result['records'])
    );

    check(
        "{$label}: pagination exists",
        isset($result['pagination'])
        && is_array($result['pagination'])
    );

    $records = $result['records'] ?? [];

    check(
        "{$label}: correct record count",
        count($records) === $expectedCount
    );

    foreach ($records as $record) {

        check(
            "{$label}: correct contributor",
            (int) ($record['user_id'] ?? 0)
                === $userId
        );

        if ($expectedStatus !== null) {

            check(
                "{$label}: correct submission status",
                ($record['status'] ?? null)
                    === $expectedStatus
            );
        }
    }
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

    echo "ADMINISTRATOR CONTRIBUTOR MANAGEMENT TESTS\n";

    echo str_repeat('=', 65) . PHP_EOL;

    $pdo = getDatabaseConnection();

    $baseline = getTableCounts($pdo);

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
        'admin',
        'Contributor Test Administrator'
    );

    $contributorA = createTemporaryUser(
        $pdo,
        'user',
        'Contributor Test A'
    );

    $contributorB = createTemporaryUser(
        $pdo,
        'user',
        'Contributor Test B'
    );

    check('Administrator created', $adminId > 0);

    check('Contributor A created', $contributorA > 0);

    check('Contributor B created', $contributorB > 0);

    /*
    |--------------------------------------------------------------------------
    | Create contributor submissions
    |--------------------------------------------------------------------------
    */

    echo "\nTEMPORARY SUBMISSION CREATION\n";

    $suffix = bin2hex(random_bytes(8));

    loginAs($contributorA);

    $pendingA = createSubmission(
        $contributorA,
        'Contributor A Pending ' . $suffix,
        $ingredients
    );

    $approvedA = createSubmission(
        $contributorA,
        'Contributor A Approved ' . $suffix,
        $ingredients
    );

    $rejectedA = createSubmission(
        $contributorA,
        'Contributor A Rejected ' . $suffix,
        $ingredients
    );

    loginAs($contributorB);

    $pendingB = createSubmission(
        $contributorB,
        'Contributor B Pending ' . $suffix,
        $ingredients
    );

    $rejectedB = createSubmission(
        $contributorB,
        'Contributor B Rejected ' . $suffix,
        $ingredients
    );

    check(
        'Five temporary submissions created',
        count($temporarySubmissions) === 5
    );

    /*
    |--------------------------------------------------------------------------
    | Guest security
    |--------------------------------------------------------------------------
    */

    echo "\nGUEST SECURITY TESTS\n";

    Session::logout();

    expectException(
        'Guest cannot access contributor history',
        static function () use ($contributorA): void {

            (new RecipeModerationService())
                ->getContributorSubmissions(
                    $contributorA
                );
        },
        AuthenticationException::class
    );

    expectException(
        'Guest cannot access contributor summary',
        static function () use ($contributorA): void {

            (new RecipeModerationService())
                ->getContributorSummary(
                    $contributorA
                );
        },
        AuthenticationException::class
    );

    /*
    |--------------------------------------------------------------------------
    | Regular user security
    |--------------------------------------------------------------------------
    */

    echo "\nREGULAR USER SECURITY TESTS\n";

    loginAs($contributorA);

    expectException(
        'Regular user cannot access admin history',
        static function () use ($contributorA): void {

            (new RecipeModerationService())
                ->getContributorSubmissions(
                    $contributorA
                );
        },
        AuthorizationException::class
    );

    expectException(
        'Regular user cannot access admin summary',
        static function () use ($contributorB): void {

            (new RecipeModerationService())
                ->getContributorSummary(
                    $contributorB
                );
        },
        AuthorizationException::class
    );

    /*
    |--------------------------------------------------------------------------
    | Administrator moderation
    |--------------------------------------------------------------------------
    */

    echo "\nADMINISTRATOR MODERATION\n";

    loginAs($adminId);

    check(
        'Administrator authenticated',
        AuthMiddleware::isAdmin()
    );

    $publishing = new RecipePublishingService();

    $published = $publishing->publishSubmission(
        $approvedA,
        false,
        false
    );

    check(
        'Contributor A recipe published',
        ($published['published'] ?? null) === true
    );

    $rejection = new RecipeRejectionService();

    $resultA = $rejection->rejectSubmission(
        $rejectedA,
        'Please improve the cooking instructions.'
    );

    $resultB = $rejection->rejectSubmission(
        $rejectedB,
        'Please provide accurate ingredient measurements.'
    );

    check(
        'Contributor A rejection successful',
        ($resultA['status'] ?? null) === 'Rejected'
    );

    check(
        'Contributor B rejection successful',
        ($resultB['status'] ?? null) === 'Rejected'
    );

    $service = new RecipeModerationService();

    $beforeInspection = getTableCounts($pdo);

    $model = new RecipeSubmission();

    $originalRecords = [];

    foreach ($temporarySubmissions as $id) {

        $originalRecords[$id] = $model->getById($id);
    }

    /*
    |--------------------------------------------------------------------------
    | Contributor submission history
    |--------------------------------------------------------------------------
    */

    echo "\nCONTRIBUTOR HISTORY TESTS\n";

    $historyA = $service->getContributorSubmissions(
        $contributorA,
        1,
        100,
        null,
        'newest'
    );

    $historyB = $service->getContributorSubmissions(
        $contributorB,
        1,
        100,
        null,
        'newest'
    );

    verifyRecords(
        'Contributor A history',
        $historyA,
        $contributorA,
        3
    );

    verifyRecords(
        'Contributor B history',
        $historyB,
        $contributorB,
        2
    );

    $idsA = getRecordIds($historyA);

    $idsB = getRecordIds($historyB);

    check(
        'Contributor A contains correct submissions',
        count(array_diff(
            [$pendingA, $approvedA, $rejectedA],
            $idsA
        )) === 0
    );

    check(
        'Contributor B contains correct submissions',
        count(array_diff(
            [$pendingB, $rejectedB],
            $idsB
        )) === 0
    );

    check(
        'Contributor histories do not overlap',
        array_intersect($idsA, $idsB) === []
    );

    /*
    |--------------------------------------------------------------------------
    | Status filtering
    |--------------------------------------------------------------------------
    */

    echo "\nSTATUS FILTERING TESTS\n";

    $expectedA = [
        'Pending' => $pendingA,
        'Approved' => $approvedA,
        'Rejected' => $rejectedA
    ];

    foreach ($expectedA as $status => $expectedId) {

        $result = $service->getContributorSubmissions(
            $contributorA,
            1,
            100,
            $status,
            'newest'
        );

        verifyRecords(
            "Contributor A {$status}",
            $result,
            $contributorA,
            1,
            $status
        );

        check(
            "Contributor A {$status}: correct ID",
            getRecordIds($result) === [$expectedId]
        );
    }

    $approvedB = $service->getContributorSubmissions(
        $contributorB,
        1,
        100,
        'Approved',
        'newest'
    );

    verifyRecords(
        'Contributor B Approved',
        $approvedB,
        $contributorB,
        0,
        'Approved'
    );

    /*
    |--------------------------------------------------------------------------
    | Pagination
    |--------------------------------------------------------------------------
    */

    echo "\nPAGINATION TESTS\n";

    $pageIds = [];

    for ($page = 1; $page <= 3; $page++) {

        $result = $service->getContributorSubmissions(
            $contributorA,
            $page,
            1,
            null,
            'newest'
        );

        verifyRecords(
            "Page {$page}",
            $result,
            $contributorA,
            1
        );

        check(
            "Page {$page}: page number correct",
            (int) ($result['pagination']['page'] ?? 0)
                === $page
        );

        check(
            "Page {$page}: limit correct",
            (int) ($result['pagination']['limit'] ?? 0)
                === 1
        );

        $pageIds = array_merge(
            $pageIds,
            getRecordIds($result)
        );
    }

    check(
        'Pagination returns three distinct submissions',
        count(array_unique($pageIds)) === 3
    );

    check(
        'Pagination returns complete contributor history',
        count(array_diff(
            [$pendingA, $approvedA, $rejectedA],
            $pageIds
        )) === 0
    );

    /*
    |--------------------------------------------------------------------------
    | Sorting
    |--------------------------------------------------------------------------
    */

    echo "\nSORTING TESTS\n";

    $newest = $service->getContributorSubmissions(
        $contributorA,
        1,
        100,
        null,
        'newest'
    );

    $oldest = $service->getContributorSubmissions(
        $contributorA,
        1,
        100,
        null,
        'oldest'
    );

    check(
        'Newest and oldest sorting are consistent',
        getRecordIds($newest)
            === array_reverse(getRecordIds($oldest))
    );

    /*
    |--------------------------------------------------------------------------
    | Contributor summary
    |--------------------------------------------------------------------------
    */

    echo "\nCONTRIBUTOR SUMMARY TESTS\n";

    $summaryA = $service->getContributorSummary(
        $contributorA
    );

    $summaryB = $service->getContributorSummary(
        $contributorB
    );

    check(
        'Contributor A summary returned',
        is_array($summaryA)
        && $summaryA !== []
    );

    check(
        'Contributor B summary returned',
        is_array($summaryB)
        && $summaryB !== []
    );

    /*
     * Support direct summary records and
     * common response wrappers.
     */

    $statisticsA = $summaryA['summary']
        ?? $summaryA['statistics']
        ?? $summaryA;

    $statisticsB = $summaryB['summary']
        ?? $summaryB['statistics']
        ?? $summaryB;

    $expectedSummaryA = [
        'total_submissions' => 3,
        'pending' => 1,
        'approved' => 1,
        'rejected' => 1
    ];

    $expectedSummaryB = [
        'total_submissions' => 2,
        'pending' => 1,
        'approved' => 0,
        'rejected' => 1
    ];

    foreach ($expectedSummaryA as $field => $value) {

        check(
            "Contributor A {$field} correct",
            array_key_exists($field, $statisticsA)
            && (int) $statisticsA[$field] === $value
        );
    }

    foreach ($expectedSummaryB as $field => $value) {

        check(
            "Contributor B {$field} correct",
            array_key_exists($field, $statisticsB)
            && (int) $statisticsB[$field] === $value
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Privacy verification
    |--------------------------------------------------------------------------
    */

    echo "\nRESPONSE PRIVACY TESTS\n";

    verifyPrivacy('Contributor A history', $historyA);

    verifyPrivacy('Contributor B history', $historyB);

    verifyPrivacy('Contributor A summary', $summaryA);

    verifyPrivacy('Contributor B summary', $summaryB);

    /*
    |--------------------------------------------------------------------------
    | Read-only verification
    |--------------------------------------------------------------------------
    */

    echo "\nREAD-ONLY OPERATION TESTS\n";

    $afterInspection = getTableCounts($pdo);

    foreach ($beforeInspection as $table => $count) {

        check(
            "{$table} unchanged during inspection",
            $afterInspection[$table] === $count
        );
    }

    foreach ($originalRecords as $id => $original) {

        check(
            "Submission {$id} remains unchanged",
            $model->getById($id) === $original
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Print actual summary responses
    |--------------------------------------------------------------------------
    */

    echo "\nACTUAL CONTRIBUTOR A SUMMARY\n";

    echo json_encode(
        $summaryA,
        JSON_PRETTY_PRINT
        | JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_THROW_ON_ERROR
    ) . PHP_EOL;

    echo "\nACTUAL CONTRIBUTOR B SUMMARY\n";

    echo json_encode(
        $summaryB,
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
         * Remove only the temporary submissions.
         */

        foreach ($temporarySubmissions as $id) {

            try {

                $statement = $pdo->prepare(
                    'DELETE FROM recipe_submissions
                     WHERE id = :id'
                );

                $statement->execute(['id' => $id]);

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
         * Remove recipes created by the dedicated
         * temporary contributor.
         */

        if ($contributorA !== null) {

            try {

                $statement = $pdo->prepare(
                    'DELETE FROM recipes
                     WHERE created_by = :user_id'
                );

                $statement->execute([
                    'user_id' => $contributorA
                ]);

                echo 'Temporary published recipes removed: '
                    . $statement->rowCount()
                    . PHP_EOL;

            } catch (Throwable $exception) {

                check(
                    'Temporary recipe cleanup',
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

                $statement->execute(['id' => $id]);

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
         * Verify database baseline.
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

echo "ADMINISTRATOR CONTRIBUTOR MANAGEMENT RESULTS\n";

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

