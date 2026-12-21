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

$passed = 0;
$failed = 0;

$temporaryUsers = [];
$temporarySubmissions = [];

$baseline = null;
$pdo = null;

function check(
    string $label,
    bool $condition
): void {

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
    string $suffix
): int {

    global $temporaryUsers;

    $email = 'admin.queue.'
        . $suffix
        . '.'
        . bin2hex(random_bytes(8))
        . '@example.com';

    $password = password_hash(
        bin2hex(random_bytes(24)),
        PASSWORD_BCRYPT
    );

    $statement = $pdo->prepare(
        'INSERT INTO users
            (name, email, password, role)
         VALUES
            (:name, :email, :password, :role)'
    );

    $statement->execute([
        'name' => 'Queue Test ' . $suffix,
        'email' => $email,
        'password' => $password,
        'role' => $role
    ]);

    $id = (int) $pdo->lastInsertId();

    $temporaryUsers[] = $id;

    return $id;
}

function loginAs(int $userId): void
{
    $model = new User();

    $user = $model->getById($userId);

    if ($user === null) {

        throw new RuntimeException(
            'Temporary user not found.'
        );
    }

    Session::login($user);
}

function createTemporarySubmission(
    int $userId,
    string $title
): int {

    global $temporarySubmissions;

    $model = new RecipeSubmission();

    $id = $model->create([

        'user_id' => $userId,

        'title' => $title,

        'description' =>
            'Temporary administrator queue test.',

        'ingredients' => [

            [
                'name' => 'Rice',
                'quantity' => '2',
                'unit' => 'cups'
            ],

            [
                'name' => 'Coconut',
                'quantity' => '1',
                'unit' => 'cup'
            ]
        ],

        'instructions' =>
            'Cook the rice and mix with coconut.',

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

function verifyList(
    string $label,
    array $result,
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

    if (
        $expectedStatus !== null
        && isset($result['records'])
        && is_array($result['records'])
    ) {

        $valid = true;

        foreach ($result['records'] as $record) {

            if (
                ($record['status'] ?? null)
                !== $expectedStatus
            ) {
                $valid = false;
            }
        }

        check(
            "{$label}: correct status",
            $valid
        );
    }
}

function getRecordIds(array $result): array
{
    return array_map(
        static fn(array $record): int =>
            (int) $record['id'],
        $result['records'] ?? []
    );
}

/*
|--------------------------------------------------------------------------
| Start session before producing terminal output
|--------------------------------------------------------------------------
*/

Session::start();

ob_start();

echo str_repeat('=', 60) . PHP_EOL;

echo "TASTEORA AI\n";

echo "ADMINISTRATOR MODERATION QUEUE TESTS\n";

echo str_repeat('=', 60) . PHP_EOL;

try {

    $pdo = getDatabaseConnection();

    $baseline = getTableCounts($pdo);

    echo "\nDATABASE BASELINE\n";

    foreach ($baseline as $table => $count) {

        echo "{$table}: {$count}\n";
    }

    /*
    |--------------------------------------------------------------------------
    | Temporary test accounts
    |--------------------------------------------------------------------------
    */

    echo "\nTEST ACCOUNT CREATION\n";

    $adminId = createTemporaryUser(
        $pdo,
        'admin',
        'Administrator'
    );

    $userA = createTemporaryUser(
        $pdo,
        'user',
        'Contributor A'
    );

    $userB = createTemporaryUser(
        $pdo,
        'user',
        'Contributor B'
    );

    check(
        'Temporary administrator created',
        $adminId > 0
    );

    check(
        'Contributor A created',
        $userA > 0
    );

    check(
        'Contributor B created',
        $userB > 0
    );

    /*
    |--------------------------------------------------------------------------
    | Guest security
    |--------------------------------------------------------------------------
    */

    echo "\nGUEST SECURITY TESTS\n";

    Session::logout();

    expectException(
        'Guest cannot access moderation queue',
        static function (): void {

            $service = new RecipeModerationService();

            $service->getModerationQueue();
        },
        AuthenticationException::class
    );

    expectException(
        'Guest cannot access all submissions',
        static function (): void {

            $service = new RecipeModerationService();

            $service->getAllSubmissions();
        },
        AuthenticationException::class
    );

    /*
    |--------------------------------------------------------------------------
    | Regular user security
    |--------------------------------------------------------------------------
    */

    echo "\nREGULAR USER SECURITY TESTS\n";

    loginAs($userA);

    check(
        'Authenticated contributor role is user',
        AuthMiddleware::getCurrentRole() === 'user'
    );

    expectException(
        'Regular user cannot access moderation queue',
        static function (): void {

            $service = new RecipeModerationService();

            $service->getModerationQueue();
        },
        AuthorizationException::class
    );

    expectException(
        'Regular user cannot access all submissions',
        static function (): void {

            $service = new RecipeModerationService();

            $service->getAllSubmissions();
        },
        AuthorizationException::class
    );

    /*
    |--------------------------------------------------------------------------
    | Create pending submissions
    |--------------------------------------------------------------------------
    */

    echo "\nTEMPORARY SUBMISSION CREATION\n";

    $suffix = bin2hex(random_bytes(6));

    $idA = createTemporarySubmission(
        $userA,
        'Queue Test Rice A ' . $suffix
    );

    $idB = createTemporarySubmission(
        $userA,
        'Queue Test Rice B ' . $suffix
    );

    loginAs($userB);

    $idC = createTemporarySubmission(
        $userB,
        'Queue Test Rice C ' . $suffix
    );

    $submissionModel = new RecipeSubmission();

    foreach ([$idA, $idB, $idC] as $id) {

        $record = $submissionModel->getById($id);

        check(
            "Submission {$id} exists",
            $record !== null
        );

        check(
            "Submission {$id} is Pending",
            ($record['status'] ?? null) === 'Pending'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Administrator authentication
    |--------------------------------------------------------------------------
    */

    echo "\nADMINISTRATOR AUTHENTICATION\n";

    loginAs($adminId);

    check(
        'Administrator session authenticated',
        AuthMiddleware::isAuthenticated()
    );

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

    /*
    |--------------------------------------------------------------------------
    | Pending moderation queue
    |--------------------------------------------------------------------------
    */

    echo "\nPENDING MODERATION QUEUE\n";

    $queue = $service->getModerationQueue(1, 100);

    verifyList(
        'Pending queue',
        $queue,
        'Pending'
    );

    $queueIds = getRecordIds($queue);

    if ($baseline['recipe_submissions'] === 0) {

        foreach ([$idA, $idB, $idC] as $id) {

            check(
                "Queue contains submission {$id}",
                in_array($id, $queueIds, true)
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | All submissions
    |--------------------------------------------------------------------------
    */

    echo "\nALL SUBMISSIONS TESTS\n";

    $all = $service->getAllSubmissions(
        1,
        100,
        null,
        'newest'
    );

    verifyList('All submissions', $all);

    $allIds = getRecordIds($all);

    if ($baseline['recipe_submissions'] === 0) {

        foreach ([$idA, $idB, $idC] as $id) {

            check(
                "All submissions contains {$id}",
                in_array($id, $allIds, true)
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Status filtering
    |--------------------------------------------------------------------------
    */

    echo "\nSTATUS FILTERING TESTS\n";

    foreach ([
        'Pending',
        'Approved',
        'Rejected'
    ] as $status) {

        $result = $service->getSubmissionsByStatus(
            $status,
            1,
            100,
            'newest'
        );

        verifyList(
            "{$status} submissions",
            $result,
            $status
        );

        if (
            $baseline['recipe_submissions'] === 0
            && $status !== 'Pending'
        ) {

            check(
                "{$status} list is initially empty",
                count($result['records']) === 0
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Pagination
    |--------------------------------------------------------------------------
    */

    echo "\nPAGINATION TESTS\n";

    $pageOne = $service->getAllSubmissions(
        1,
        1,
        'Pending',
        'newest'
    );

    $pageTwo = $service->getAllSubmissions(
        2,
        1,
        'Pending',
        'newest'
    );

    check(
        'First page contains one record',
        count($pageOne['records'] ?? []) === 1
    );

    check(
        'Second page contains one record',
        count($pageTwo['records'] ?? []) === 1
    );

    check(
        'First page number is correct',
        (int) ($pageOne['pagination']['page'] ?? 0)
            === 1
    );

    check(
        'Second page number is correct',
        (int) ($pageTwo['pagination']['page'] ?? 0)
            === 2
    );

    check(
        'Pagination limit is correct',
        (int) ($pageOne['pagination']['limit'] ?? 0)
            === 1
    );

    check(
        'Pagination returns distinct records',
        getRecordIds($pageOne)
            !== getRecordIds($pageTwo)
    );

    /*
    |--------------------------------------------------------------------------
    | Sorting
    |--------------------------------------------------------------------------
    */

    echo "\nSORTING TESTS\n";

    $newest = $service->getAllSubmissions(
        1,
        100,
        'Pending',
        'newest'
    );

    $oldest = $service->getAllSubmissions(
        1,
        100,
        'Pending',
        'oldest'
    );

    if ($baseline['recipe_submissions'] === 0) {

        check(
            'Newest sorting returns reverse oldest order',
            getRecordIds($newest)
                === array_reverse(getRecordIds($oldest))
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Contributor isolation
    |--------------------------------------------------------------------------
    */

    echo "\nCONTRIBUTOR FILTERING TESTS\n";

    $contributorA = $service->getContributorSubmissions(
        $userA,
        1,
        100,
        null,
        'newest'
    );

    $contributorB = $service->getContributorSubmissions(
        $userB,
        1,
        100,
        null,
        'newest'
    );

    verifyList('Contributor A', $contributorA);

    verifyList('Contributor B', $contributorB);

    check(
        'Contributor A has two submissions',
        count($contributorA['records']) === 2
    );

    check(
        'Contributor B has one submission',
        count($contributorB['records']) === 1
    );

    check(
        'Contributor A excludes Contributor B submission',
        !in_array(
            $idC,
            getRecordIds($contributorA),
            true
        )
    );

    check(
        'Contributor B excludes Contributor A submissions',
        !in_array(
            $idA,
            getRecordIds($contributorB),
            true
        )
        && !in_array(
            $idB,
            getRecordIds($contributorB),
            true
        )
    );

    /*
    |--------------------------------------------------------------------------
    | Verify moderation reads do not publish recipes
    |--------------------------------------------------------------------------
    */

    echo "\nREAD-ONLY MODERATION VERIFICATION\n";

    $currentCounts = getTableCounts($pdo);

    foreach ([
        'recipes',
        'ingredients',
        'recipe_ingredients',
        'favourites',
        'ratings_reviews'
    ] as $table) {

        check(
            "{$table} unchanged",
            $currentCounts[$table]
                === $baseline[$table]
        );
    }

    foreach ([$idA, $idB, $idC] as $id) {

        $record = $submissionModel->getById($id);

        check(
            "Submission {$id} remains Pending",
            ($record['status'] ?? null) === 'Pending'
        );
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

    echo "\nTEMPORARY DATA CLEANUP\n";

    try {

        Session::logout();

    } catch (Throwable $exception) {

        check('Session cleanup', false);
    }

    if ($pdo instanceof PDO) {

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

        if ($baseline !== null) {

            $finalCounts = getTableCounts($pdo);

            foreach ($baseline as $table => $count) {

                check(
                    "{$table} restored to baseline",
                    $finalCounts[$table] === $count
                );

                echo "  Before: {$count}";

                echo " | After: {$finalCounts[$table]}\n";
            }
        }
    }
}

echo PHP_EOL;

echo str_repeat('=', 60) . PHP_EOL;

echo "ADMINISTRATOR MODERATION QUEUE RESULTS\n";

echo str_repeat('=', 60) . PHP_EOL;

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

echo str_repeat('=', 60) . PHP_EOL;

ob_end_flush();

exit(
    $failed === 0 && $passed > 0
        ? 0
        : 1
);
