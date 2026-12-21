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
| Assertion helpers
|--------------------------------------------------------------------------
*/

function check(
    string $label,
    bool $condition
): void {

    global $passed, $failed;

    if ($condition) {

        echo "[PASS] {$label}\n";
        $passed++;

    } else {

        echo "[FAIL] {$label}\n";
        $failed++;
    }
}

function expectRejection(
    string $label,
    callable $operation,
    array $expectedExceptions
): void {

    try {

        $operation();

        check($label, false);

        echo "Unexpectedly accepted request.\n";

    } catch (Throwable $exception) {

        $accepted = false;

        foreach ($expectedExceptions as $type) {

            if ($exception instanceof $type) {

                $accepted = true;
                break;
            }
        }

        check($label, $accepted);

        echo "Exception: " .
            get_class($exception) .
            PHP_EOL;
    }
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
            ->query("SELECT COUNT(*) FROM `{$table}`")
            ->fetchColumn();
    }

    return $counts;
}

/*
|--------------------------------------------------------------------------
| Temporary account creation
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
| Authenticate isolated test user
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
            'Temporary retrieval test recipe.',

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

        'prep_time' => 10,

        'cooking_time' => 20,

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
| Create approved test fixture
|--------------------------------------------------------------------------
*/

function approveFixture(
    PDO $pdo,
    int $submissionId,
    int $reviewerId,
    int $contributorId,
    string $title
): void {

    global $temporaryRecipes;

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

            'title' => $title,

            'description' =>
                'Temporary approved test fixture.',

            'instructions' =>
                'Temporary test instructions.',

            'created_by' => $contributorId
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

            'owner' => $contributorId
        ]);

        if ($statement->rowCount() !== 1) {

            throw new RuntimeException(
                'Unable to create approved fixture.'
            );
        }

        $pdo->commit();

        $temporaryRecipes[] = [

            'id' => $recipeId,

            'title' => $title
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
| Create rejected test fixture
|--------------------------------------------------------------------------
*/

function rejectFixture(
    PDO $pdo,
    int $submissionId,
    int $reviewerId,
    int $contributorId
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
            'Please provide clearer cooking instructions.',

        'id' => $submissionId,

        'owner' => $contributorId
    ]);

    if ($statement->rowCount() !== 1) {

        throw new RuntimeException(
            'Unable to create rejected fixture.'
        );
    }
}

/*
|--------------------------------------------------------------------------
| Extract paginated records
|--------------------------------------------------------------------------
*/

function getRecords(array $result): array
{
    if (
        !isset($result['records']) ||

        !is_array($result['records'])
    ) {

        throw new RuntimeException(
            'Expected records array was not returned.'
        );
    }

    return $result['records'];
}

function getIds(array $result): array
{
    return array_map(

        fn(array $record): int =>
            (int) ($record['id'] ?? 0),

        getRecords($result)
    );
}

/*
|--------------------------------------------------------------------------
| Start tests
|--------------------------------------------------------------------------
*/

ob_start();

echo "========================================\n";
echo "TASTEORA AI\n";
echo "PERSONAL SUBMISSION RETRIEVAL TESTS\n";
echo "========================================\n";

try {

    /*
    |--------------------------------------------------------------------------
    | 1. Database baseline
    |--------------------------------------------------------------------------
    */

    $pdo = getDatabaseConnection();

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
    | 2. Temporary users
    |--------------------------------------------------------------------------
    */

    $userA = createTestUser(

        $pdo,

        "submission.retrieve.a.{$token}@example.com",

        'Retrieval Test User A'
    );

    $temporaryUsers[] = $userA;

    $userB = createTestUser(

        $pdo,

        "submission.retrieve.b.{$token}@example.com",

        'Retrieval Test User B'
    );

    $temporaryUsers[] = $userB;

    $admin = createTestUser(

        $pdo,

        "submission.retrieve.admin.{$token}@example.com",

        'Retrieval Test Administrator',

        'admin'
    );

    $temporaryUsers[] = $admin;

    check(
        'Three temporary users created',

        count($temporaryUsers) === 3
    );

    /*
    |--------------------------------------------------------------------------
    | 3. Guest access restrictions
    |--------------------------------------------------------------------------
    */

    echo "\nGUEST ACCESS TESTS\n";

    Session::start();

    Session::logout();

    $service = new RecipeSubmissionService();

    $guestOperations = [

        'All submissions' =>
            fn() => $service->getMySubmissions(),

        'Individual submission' =>
            fn() => $service->getMySubmission(1),

        'Pending submissions' =>
            fn() => $service->getMyPendingSubmissions(),

        'Approved submissions' =>
            fn() => $service->getMyApprovedSubmissions(),

        'Rejected submissions' =>
            fn() => $service->getMyRejectedSubmissions()
    ];

    foreach ($guestOperations as $label => $operation) {

        expectRejection(

            "Guest cannot retrieve {$label}",

            $operation,

            [AuthenticationException::class]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 4. Create User A submissions
    |--------------------------------------------------------------------------
    */

    echo "\nCREATING TEST FIXTURES\n";

    loginAs($userA);

    $service = new RecipeSubmissionService();

    $idsA = [];

    for ($i = 1; $i <= 6; $i++) {

        $idsA[] = createSubmission(

            $service,

            "Temporary Retrieval Test A{$i} {$token}"
        );
    }

    check(
        'User A has six unique submission IDs',

        count(array_unique($idsA)) === 6
    );

    /*
     * Assign distinct timestamps so that sorting
     * can be tested without timestamp ties.
     */

    $statement = $pdo->prepare(
        "UPDATE recipe_submissions

         SET submitted_at = :submitted_at

         WHERE id = :id
           AND user_id = :owner"
    );

    foreach ($idsA as $index => $id) {

        $statement->execute([

            'submitted_at' => date(
                'Y-m-d H:i:s',
                time() - 3600 + ($index * 60)
            ),

            'id' => $id,

            'owner' => $userA['id']
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | 5. Prepare approved and rejected fixtures
    |--------------------------------------------------------------------------
    */

    approveFixture(

        $pdo,

        $idsA[1],

        $admin['id'],

        $userA['id'],

        "Temporary Retrieval Published 1 {$token}"
    );

    approveFixture(

        $pdo,

        $idsA[3],

        $admin['id'],

        $userA['id'],

        "Temporary Retrieval Published 2 {$token}"
    );

    rejectFixture(

        $pdo,

        $idsA[4],

        $admin['id'],

        $userA['id']
    );

    /*
     * Expected status distribution:
     *
     * A1: Pending
     * A2: Approved
     * A3: Pending
     * A4: Approved
     * A5: Rejected
     * A6: Pending
     */

    $expectedPending = [

        $idsA[5],
        $idsA[2],
        $idsA[0]
    ];

    $expectedApproved = [

        $idsA[3],
        $idsA[1]
    ];

    $expectedRejected = [

        $idsA[4]
    ];

    /*
    |--------------------------------------------------------------------------
    | 6. Create User B and administrator submissions
    |--------------------------------------------------------------------------
    */

    loginAs($userB);

    $service = new RecipeSubmissionService();

    $idB = createSubmission(

        $service,

        "Temporary Retrieval Test B {$token}"
    );

    loginAs($admin);

    $service = new RecipeSubmissionService();

    $idAdmin = createSubmission(

        $service,

        "Temporary Retrieval Test Admin {$token}"
    );

    check(
        'User B and administrator submissions created',

        $idB > 0 &&

        $idAdmin > 0 &&

        $idB !== $idAdmin
    );

    /*
    |--------------------------------------------------------------------------
    | 7. Retrieve all personal submissions
    |--------------------------------------------------------------------------
    */

    echo "\nPERSONAL SUBMISSION TESTS\n";

    loginAs($userA);

    $service = new RecipeSubmissionService();

    $result = $service->getMySubmissions();

    $records = getRecords($result);

    check(
        'Six personal submissions returned',

        count($records) === 6
    );

    check(
        'Default sorting is newest first',

        getIds($result) === array_reverse($idsA)
    );

    check(
        'Pagination information returned',

        isset($result['pagination']) &&

        is_array($result['pagination'])
    );

    check(
        'Pagination total equals six',

        (int) (
            $result['pagination']['total_records'] ?? -1
        ) === 6
    );

    foreach ($records as $record) {

        $id = (int) ($record['id'] ?? 0);

        check(
            "Submission {$id} belongs to User A",

            in_array($id, $idsA, true)
        );

        check(
            "Submission {$id} contains title",

            isset($record['title'])
        );

        check(
            "Submission {$id} contains valid status",

            in_array(

                $record['status'] ?? null,

                ['Pending', 'Approved', 'Rejected'],

                true
            )
        );

        foreach (
            [
                'password',
                'password_hash',
                'session_id',
                'csrf_token'
            ] as $privateField
        ) {

            check(
                "Submission {$id} excludes {$privateField}",

                !array_key_exists(
                    $privateField,
                    $record
                )
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 8. Pagination tests
    |--------------------------------------------------------------------------
    */

    echo "\nPAGINATION TESTS\n";

    $page1 = $service->getMySubmissions(
        1,
        2,
        null,
        'newest'
    );

    $page2 = $service->getMySubmissions(
        2,
        2,
        null,
        'newest'
    );

    $page3 = $service->getMySubmissions(
        3,
        2,
        null,
        'newest'
    );

    check(
        'Page 1 returns two submissions',

        count(getRecords($page1)) === 2
    );

    check(
        'Page 2 returns two submissions',

        count(getRecords($page2)) === 2
    );

    check(
        'Page 3 returns two submissions',

        count(getRecords($page3)) === 2
    );

    $combinedIds = array_merge(

        getIds($page1),

        getIds($page2),

        getIds($page3)
    );

    check(
        'No duplicate records across pages',

        count(array_unique($combinedIds)) === 6
    );

    check(
        'All personal submissions returned across pages',

        $combinedIds === array_reverse($idsA)
    );

    check(
        'Total pages equals three',

        (int) (
            $page1['pagination']['total_pages'] ?? -1
        ) === 3
    );

    $page4 = $service->getMySubmissions(
        4,
        2
    );

    check(
        'Out-of-range page returns empty records',

        getRecords($page4) === []
    );

    /*
    |--------------------------------------------------------------------------
    | 9. Sorting tests
    |--------------------------------------------------------------------------
    */

    echo "\nSORTING TESTS\n";

    $oldest = $service->getMySubmissions(

        1,

        10,

        null,

        'oldest'
    );

    check(
        'Oldest sorting returns chronological order',

        getIds($oldest) === $idsA
    );

    $newest = $service->getMySubmissions(

        1,

        10,

        null,

        'newest'
    );

    check(
        'Newest sorting returns reverse chronological order',

        getIds($newest) === array_reverse($idsA)
    );

    /*
    |--------------------------------------------------------------------------
    | 10. Status filtering
    |--------------------------------------------------------------------------
    */

    echo "\nSTATUS FILTERING TESTS\n";

    $statusTests = [

        'Pending' => $expectedPending,

        'Approved' => $expectedApproved,

        'Rejected' => $expectedRejected
    ];

    foreach ($statusTests as $status => $expected) {

        $filtered = $service->getMySubmissions(

            1,

            10,

            $status,

            'newest'
        );

        check(
            "{$status} filter returns correct IDs",

            getIds($filtered) === $expected
        );

        foreach (getRecords($filtered) as $record) {

            check(
                "{$status} filter returns correct status",

                ($record['status'] ?? null) === $status
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 11. Dedicated status methods
    |--------------------------------------------------------------------------
    */

    echo "\nDEDICATED STATUS METHODS\n";

    check(
        'Pending method returns three correct submissions',

        getIds(
            $service->getMyPendingSubmissions()
        ) === $expectedPending
    );

    check(
        'Approved method returns two correct submissions',

        getIds(
            $service->getMyApprovedSubmissions()
        ) === $expectedApproved
    );

    check(
        'Rejected method returns one correct submission',

        getIds(
            $service->getMyRejectedSubmissions()
        ) === $expectedRejected
    );

    $pendingPage1 =
        $service->getMyPendingSubmissions(1, 2);

    $pendingPage2 =
        $service->getMyPendingSubmissions(2, 2);

    check(
        'Pending submissions support pagination',

        array_merge(

            getIds($pendingPage1),

            getIds($pendingPage2)

        ) === $expectedPending
    );

    /*
    |--------------------------------------------------------------------------
    | 12. Combined filters
    |--------------------------------------------------------------------------
    */

    echo "\nCOMBINED FILTER TESTS\n";

    $combined = $service->getMySubmissions(

        1,

        2,

        'Pending',

        'oldest'
    );

    check(
        'Status, sorting and pagination work together',

        getIds($combined) === [

            $idsA[0],

            $idsA[2]
        ]
    );

    /*
    |--------------------------------------------------------------------------
    | 13. Individual submission retrieval
    |--------------------------------------------------------------------------
    */

    echo "\nINDIVIDUAL SUBMISSION TESTS\n";

    foreach ($idsA as $id) {

        $record = $service->getMySubmission($id);

        check(
            "Own submission {$id} returned",

            is_array($record) &&

            (int) ($record['id'] ?? 0) === $id
        );

        check(
            "Submission {$id} has correct owner",

            (int) ($record['user_id'] ?? 0)
                === $userA['id']
        );

        check(
            "Submission {$id} includes instructions",

            isset($record['instructions'])
        );

        check(
            "Submission {$id} includes ingredient array",

            isset($record['ingredients']) &&

            is_array($record['ingredients'])
        );
    }

    $approvedRecord =
        $service->getMySubmission($idsA[1]);

    check(
        'Approved submission contains published recipe ID',

        (int) (
            $approvedRecord['published_recipe_id'] ?? 0
        ) > 0
    );

    $rejectedRecord =
        $service->getMySubmission($idsA[4]);

    check(
        'Rejected submission contains moderation reason',

        ($rejectedRecord['rejection_reason'] ?? null)

            ===
            'Please provide clearer cooking instructions.'
    );

    /*
    |--------------------------------------------------------------------------
    | 14. Ownership restrictions
    |--------------------------------------------------------------------------
    */

    echo "\nOWNERSHIP PROTECTION TESTS\n";

    expectRejection(

        'User A cannot retrieve User B submission',

        fn() => $service->getMySubmission($idB),

        [
            RuntimeException::class,
            InvalidArgumentException::class
        ]
    );

    expectRejection(

        'User A cannot retrieve administrator submission',

        fn() => $service->getMySubmission($idAdmin),

        [
            RuntimeException::class,
            InvalidArgumentException::class
        ]
    );

    /*
    |--------------------------------------------------------------------------
    | 15. User B isolation
    |--------------------------------------------------------------------------
    */

    echo "\nUSER B ISOLATION TESTS\n";

    loginAs($userB);

    $service = new RecipeSubmissionService();

    check(
        'User B sees only their own submission',

        getIds(
            $service->getMySubmissions()
        ) === [$idB]
    );

    check(
        'User B has no approved submissions',

        getRecords(
            $service->getMyApprovedSubmissions()
        ) === []
    );

    check(
        'User B has no rejected submissions',

        getRecords(
            $service->getMyRejectedSubmissions()
        ) === []
    );

    expectRejection(

        'User B cannot retrieve User A submission',

        fn() => $service->getMySubmission($idsA[0]),

        [
            RuntimeException::class,
            InvalidArgumentException::class
        ]
    );

    /*
    |--------------------------------------------------------------------------
    | 16. Administrator personal API isolation
    |--------------------------------------------------------------------------
    */

    echo "\nADMINISTRATOR ISOLATION TESTS\n";

    loginAs($admin);

    $service = new RecipeSubmissionService();

    check(
        'Administrator personal list contains own submission only',

        getIds(
            $service->getMySubmissions()
        ) === [$idAdmin]
    );

    expectRejection(

        'Administrator personal API cannot retrieve User A submission',

        fn() => $service->getMySubmission($idsA[0]),

        [
            RuntimeException::class,
            InvalidArgumentException::class
        ]
    );

    /*
    |--------------------------------------------------------------------------
    | 17. Invalid parameters
    |--------------------------------------------------------------------------
    */

    echo "\nINVALID PARAMETER TESTS\n";

    loginAs($userA);

    $service = new RecipeSubmissionService();

    $invalidOperations = [

        'Page zero' =>
            fn() => $service->getMySubmissions(0, 10),

        'Negative page' =>
            fn() => $service->getMySubmissions(-1, 10),

        'Limit zero' =>
            fn() => $service->getMySubmissions(1, 0),

        'Limit above maximum' =>
            fn() => $service->getMySubmissions(1, 101),

        'Invalid status' =>
            fn() => $service->getMySubmissions(
                1,
                10,
                'Published'
            ),

        'Invalid sorting' =>
            fn() => $service->getMySubmissions(
                1,
                10,
                null,
                'random'
            ),

        'Invalid submission ID' =>
            fn() => $service->getMySubmission(0),

        'Negative submission ID' =>
            fn() => $service->getMySubmission(-1),

        'Non-numeric submission ID' =>
            fn() => $service->getMySubmission('abc')
    ];

    foreach ($invalidOperations as $label => $operation) {

        expectRejection(

            "{$label} rejected",

            $operation,

            [InvalidArgumentException::class]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 18. Nonexistent submission
    |--------------------------------------------------------------------------
    */

    $missingId = 2147483647;

    $statement = $pdo->prepare(
        "SELECT COUNT(*)
         FROM recipe_submissions
         WHERE id = :id"
    );

    $statement->execute([
        'id' => $missingId
    ]);

    if ((int) $statement->fetchColumn() !== 0) {

        throw new RuntimeException(
            'Missing-ID test fixture is not available.'
        );
    }

    expectRejection(

        'Nonexistent submission rejected',

        fn() => $service->getMySubmission($missingId),

        [
            RuntimeException::class,
            InvalidArgumentException::class
        ]
    );

    /*
    |--------------------------------------------------------------------------
    | 19. Verify database state
    |--------------------------------------------------------------------------
    */

    echo "\nDATABASE STATE VERIFICATION\n";

    $counts = getTableCounts(
        $pdo,
        $tables
    );

    check(
        'Exactly eight temporary submissions created',

        $counts['recipe_submissions']

            === $baseline['recipe_submissions'] + 8
    );

    check(
        'Exactly three temporary users created',

        $counts['users']

            === $baseline['users'] + 3
    );

    check(
        'Exactly two temporary published fixtures created',

        $counts['recipes']

            === $baseline['recipes'] + 2
    );

    foreach (
        [
            'ingredients',
            'recipe_ingredients',
            'favourites',
            'ratings_reviews'
        ] as $table
    ) {

        check(
            "{$table} count unchanged",

            $counts[$table] === $baseline[$table]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 20. Logout protection
    |--------------------------------------------------------------------------
    */

    Session::logout();

    expectRejection(

        'Personal submissions unavailable after logout',

        fn() => $service->getMySubmissions(),

        [AuthenticationException::class]
    );

} catch (Throwable $exception) {

    check(
        'Test execution completed',
        false
    );

    echo "Exception: " .
        get_class($exception) .
        PHP_EOL;

    echo "Message: " .
        $exception->getMessage() .
        PHP_EOL;

} finally {

    /*
    |--------------------------------------------------------------------------
    | 21. Temporary data cleanup
    |--------------------------------------------------------------------------
    */

    echo "\nTEMPORARY DATA CLEANUP\n";

    try {

        if (session_status() === PHP_SESSION_ACTIVE) {

            Session::logout();
        }

    } catch (Throwable $exception) {

        check(
            'Session cleanup',
            false
        );
    }

    if ($pdo instanceof PDO) {

        /*
         * Delete only accounts created by this test.
         * Their submissions are removed through
         * the existing foreign-key cascade.
         */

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

                echo $exception->getMessage() .
                    PHP_EOL;
            }
        }

        /*
         * Published recipes must be removed
         * separately because created_by uses
         * ON DELETE SET NULL.
         */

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

                echo $exception->getMessage() .
                    PHP_EOL;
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
| Final report
|--------------------------------------------------------------------------
*/

echo "\n========================================\n";

echo "PERSONAL SUBMISSION TEST RESULTS\n";

echo "========================================\n";

echo "Total tests : " .
    ($passed + $failed) .
    PHP_EOL;

echo "Passed      : {$passed}\n";

echo "Failed      : {$failed}\n";

echo "Status      : " .

    ($failed === 0 ? 'PASSED' : 'FAILED') .

    PHP_EOL;

echo "========================================\n";

ob_end_flush();

exit($failed === 0 ? 0 : 1);
