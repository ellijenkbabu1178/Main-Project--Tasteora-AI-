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

        echo "Unexpectedly accepted operation.\n";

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
| Create isolated temporary account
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
| Create submission fixture
|--------------------------------------------------------------------------
*/

function createSubmission(
    RecipeSubmissionService $service,
    string $title
): int {

    $result = $service->submitRecipe([

        'title' => $title,

        'description' =>
            'Temporary withdrawal test recipe.',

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
| Retrieve database submission
|--------------------------------------------------------------------------
*/

function getSubmission(
    PDO $pdo,
    int $id
): ?array {

    $statement = $pdo->prepare(
        "SELECT *
         FROM recipe_submissions
         WHERE id = :id"
    );

    $statement->execute([
        'id' => $id
    ]);

    $record = $statement->fetch(
        PDO::FETCH_ASSOC
    );

    return $record === false
        ? null
        : $record;
}

/*
|--------------------------------------------------------------------------
| Retrieve published recipe
|--------------------------------------------------------------------------
*/

function getRecipe(
    PDO $pdo,
    int $id
): ?array {

    $statement = $pdo->prepare(
        "SELECT *
         FROM recipes
         WHERE id = :id"
    );

    $statement->execute([
        'id' => $id
    ]);

    $record = $statement->fetch(
        PDO::FETCH_ASSOC
    );

    return $record === false
        ? null
        : $record;
}

/*
|--------------------------------------------------------------------------
| Start test execution
|--------------------------------------------------------------------------
*/

ob_start();

echo "========================================\n";
echo "TASTEORA AI\n";
echo "WITHDRAW SUBMISSION TESTS\n";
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
    | 2. Create temporary accounts
    |--------------------------------------------------------------------------
    */

    $userA = createTestUser(
        $pdo,
        "submission.withdraw.a.{$token}@example.com",
        'Withdrawal Test User A'
    );

    $temporaryUsers[] = $userA;

    $userB = createTestUser(
        $pdo,
        "submission.withdraw.b.{$token}@example.com",
        'Withdrawal Test User B'
    );

    $temporaryUsers[] = $userB;

    $admin = createTestUser(
        $pdo,
        "submission.withdraw.admin.{$token}@example.com",
        'Withdrawal Test Administrator',
        'admin'
    );

    $temporaryUsers[] = $admin;

    check(
        'Three temporary accounts created',
        count($temporaryUsers) === 3
    );

    /*
    |--------------------------------------------------------------------------
    | 3. Create User A submissions
    |--------------------------------------------------------------------------
    */

    loginAs($userA);

    $service = new RecipeSubmissionService();

    $pendingId = createSubmission(
        $service,
        "Temporary Withdraw Pending {$token}"
    );

    $preservedId = createSubmission(
        $service,
        "Temporary Withdraw Preserved {$token}"
    );

    $approvedId = createSubmission(
        $service,
        "Temporary Withdraw Approved {$token}"
    );

    $rejectedId = createSubmission(
        $service,
        "Temporary Withdraw Rejected {$token}"
    );

    check(
        'Four distinct User A submissions created',

        count(array_unique([
            $pendingId,
            $preservedId,
            $approvedId,
            $rejectedId
        ])) === 4
    );

    /*
    |--------------------------------------------------------------------------
    | 4. Create approved test fixture
    |--------------------------------------------------------------------------
    */

    $recipeTitle =
        "Temporary Withdraw Published {$token}";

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
                'Temporary approved fixture.',
            'instructions' =>
                'Temporary cooking instructions.',
            'created_by' => $userA['id']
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
            'reviewer' => $admin['id'],
            'recipe' => $recipeId,
            'id' => $approvedId,
            'owner' => $userA['id']
        ]);

        if ($statement->rowCount() !== 1) {

            throw new RuntimeException(
                'Approved fixture creation failed.'
            );
        }

        $pdo->commit();

        $temporaryRecipes[] = [
            'id' => $recipeId,
            'title' => $recipeTitle
        ];

    } catch (Throwable $exception) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $exception;
    }

    /*
    |--------------------------------------------------------------------------
    | 5. Create rejected test fixture
    |--------------------------------------------------------------------------
    */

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
        'reviewer' => $admin['id'],
        'reason' =>
            'Please provide clearer instructions.',
        'id' => $rejectedId,
        'owner' => $userA['id']
    ]);

    if ($statement->rowCount() !== 1) {

        throw new RuntimeException(
            'Rejected fixture creation failed.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 6. Create User B and administrator submissions
    |--------------------------------------------------------------------------
    */

    loginAs($userB);

    $service = new RecipeSubmissionService();

    $userBId = createSubmission(
        $service,
        "Temporary Withdraw User B {$token}"
    );

    loginAs($admin);

    $service = new RecipeSubmissionService();

    $adminId = createSubmission(
        $service,
        "Temporary Withdraw Admin {$token}"
    );

    check(
        'Six distinct submission fixtures created',

        count(array_unique([
            $pendingId,
            $preservedId,
            $approvedId,
            $rejectedId,
            $userBId,
            $adminId
        ])) === 6
    );

    /*
    |--------------------------------------------------------------------------
    | 7. Capture original database records
    |--------------------------------------------------------------------------
    */

    $originalPending = getSubmission(
        $pdo,
        $pendingId
    );

    $originalPreserved = getSubmission(
        $pdo,
        $preservedId
    );

    $originalApproved = getSubmission(
        $pdo,
        $approvedId
    );

    $originalRejected = getSubmission(
        $pdo,
        $rejectedId
    );

    $originalUserB = getSubmission(
        $pdo,
        $userBId
    );

    $originalAdmin = getSubmission(
        $pdo,
        $adminId
    );

    $originalRecipe = getRecipe(
        $pdo,
        $recipeId
    );

    check(
        'Pending fixture verified',

        ($originalPending['status'] ?? null)
            === 'Pending'
    );

    check(
        'Approved fixture verified',

        ($originalApproved['status'] ?? null)
            === 'Approved'
    );

    check(
        'Rejected fixture verified',

        ($originalRejected['status'] ?? null)
            === 'Rejected'
    );

    check(
        'Published recipe fixture exists',
        $originalRecipe !== null
    );

    /*
    |--------------------------------------------------------------------------
    | 8. Guest access protection
    |--------------------------------------------------------------------------
    */

    echo "\nGUEST ACCESS TESTS\n";

    Session::logout();

    $service = new RecipeSubmissionService();

    expectRejection(
        'Guest cannot withdraw submission',

        fn() => $service->withdrawSubmission(
            $pendingId
        ),

        [AuthenticationException::class]
    );

    check(
        'Guest attempt leaves submission unchanged',

        getSubmission(
            $pdo,
            $pendingId
        ) === $originalPending
    );

    /*
    |--------------------------------------------------------------------------
    | 9. Ownership protection
    |--------------------------------------------------------------------------
    */

    echo "\nOWNERSHIP PROTECTION TESTS\n";

    loginAs($userB);

    $service = new RecipeSubmissionService();

    expectRejection(
        'User B cannot withdraw User A submission',

        fn() => $service->withdrawSubmission(
            $pendingId
        ),

        [AuthorizationException::class]
    );

    loginAs($admin);

    $service = new RecipeSubmissionService();

    expectRejection(
        'Administrator cannot withdraw another user submission through personal service',

        fn() => $service->withdrawSubmission(
            $pendingId
        ),

        [AuthorizationException::class]
    );

    check(
        'Unauthorised attempts preserve submission',

        getSubmission(
            $pdo,
            $pendingId
        ) === $originalPending
    );

    /*
    |--------------------------------------------------------------------------
    | 10. Reviewed submission protection
    |--------------------------------------------------------------------------
    */

    echo "\nREVIEWED SUBMISSION TESTS\n";

    loginAs($userA);

    $service = new RecipeSubmissionService();

    expectRejection(
        'Approved submission cannot be withdrawn',

        fn() => $service->withdrawSubmission(
            $approvedId
        ),

        [RuntimeException::class]
    );

    expectRejection(
        'Rejected submission cannot be withdrawn',

        fn() => $service->withdrawSubmission(
            $rejectedId
        ),

        [RuntimeException::class]
    );

    check(
        'Approved submission remains unchanged',

        getSubmission(
            $pdo,
            $approvedId
        ) === $originalApproved
    );

    check(
        'Rejected submission remains unchanged',

        getSubmission(
            $pdo,
            $rejectedId
        ) === $originalRejected
    );

    check(
        'Published recipe remains unchanged',

        getRecipe(
            $pdo,
            $recipeId
        ) === $originalRecipe
    );

    /*
    |--------------------------------------------------------------------------
    | 11. Invalid submission identifiers
    |--------------------------------------------------------------------------
    */

    echo "\nIDENTIFIER VALIDATION TESTS\n";

    $invalidIds = [
        0,
        -1,
        'abc',
        '',
        '2147483648',
        1.5,
        true,
        null,
        []
    ];

    foreach ($invalidIds as $invalidId) {

        expectRejection(
            'Invalid identifier rejected: ' .
                json_encode($invalidId),

            fn() => $service->withdrawSubmission(
                $invalidId
            ),

            [InvalidArgumentException::class]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 12. Nonexistent submission
    |--------------------------------------------------------------------------
    */

    $missingId = 2147483647;

    if (
        getSubmission(
            $pdo,
            $missingId
        ) !== null
    ) {

        throw new RuntimeException(
            'Missing-ID fixture unavailable.'
        );
    }

    expectRejection(
        'Nonexistent submission cannot be withdrawn',

        fn() => $service->withdrawSubmission(
            $missingId
        ),

        [AuthorizationException::class]
    );

    /*
    |--------------------------------------------------------------------------
    | 13. Successful withdrawal
    |--------------------------------------------------------------------------
    */

    echo "\nSUCCESSFUL WITHDRAWAL TESTS\n";

    $beforeWithdrawal = getTableCounts(
        $pdo,
        $tables
    );

    $service->withdrawSubmission(
        $pendingId
    );

    check(
        'Pending submission removed from database',

        getSubmission(
            $pdo,
            $pendingId
        ) === null
    );

    $afterWithdrawal = getTableCounts(
        $pdo,
        $tables
    );

    check(
        'Submission count decreased by exactly one',

        $afterWithdrawal['recipe_submissions']

            ===
            $beforeWithdrawal['recipe_submissions'] - 1
    );

    foreach ($tables as $table) {

        if ($table === 'recipe_submissions') {
            continue;
        }

        check(
            "Withdrawal preserves {$table} count",

            $afterWithdrawal[$table]

                === $beforeWithdrawal[$table]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 14. Repeated withdrawal protection
    |--------------------------------------------------------------------------
    */

    echo "\nREPEATED WITHDRAWAL TESTS\n";

    expectRejection(
        'Repeated withdrawal rejected',

        fn() => $service->withdrawSubmission(
            $pendingId
        ),

        [AuthorizationException::class]
    );

    check(
        'Repeated withdrawal changes no database counts',

        getTableCounts(
            $pdo,
            $tables
        ) === $afterWithdrawal
    );

    expectRejection(
        'Withdrawn submission cannot be retrieved',

        fn() => $service->getMySubmission(
            $pendingId
        ),

        [AuthorizationException::class]
    );

    /*
    |--------------------------------------------------------------------------
    | 15. Verify personal submission list
    |--------------------------------------------------------------------------
    */

    echo "\nPERSONAL LIST VERIFICATION\n";

    $result = $service->getMySubmissions();

    $records = $result['records'] ?? null;

    if (!is_array($records)) {

        throw new RuntimeException(
            'Expected records array missing.'
        );
    }

    $remainingIds = array_map(
        fn(array $record): int =>
            (int) $record['id'],
        $records
    );

    check(
        'User A retains exactly three submissions',

        count($remainingIds) === 3
    );

    check(
        'Withdrawn submission excluded from list',

        !in_array(
            $pendingId,
            $remainingIds,
            true
        )
    );

    foreach (
        [$preservedId, $approvedId, $rejectedId]
        as $remainingId
    ) {

        check(
            "Submission {$remainingId} remains accessible",

            in_array(
                $remainingId,
                $remainingIds,
                true
            )
        );
    }

    $pendingResult =
        $service->getMyPendingSubmissions();

    $pendingRecords =
        $pendingResult['records'] ?? null;

    check(
        'User A retains one pending submission',

        is_array($pendingRecords) &&

        count($pendingRecords) === 1 &&

        (int) ($pendingRecords[0]['id'] ?? 0)
            === $preservedId
    );

    /*
    |--------------------------------------------------------------------------
    | 16. Verify unrelated records
    |--------------------------------------------------------------------------
    */

    echo "\nRECORD PRESERVATION TESTS\n";

    $preservationTests = [
        [
            'Other pending submission',
            $preservedId,
            $originalPreserved
        ],
        [
            'Approved submission',
            $approvedId,
            $originalApproved
        ],
        [
            'Rejected submission',
            $rejectedId,
            $originalRejected
        ],
        [
            'User B submission',
            $userBId,
            $originalUserB
        ],
        [
            'Administrator submission',
            $adminId,
            $originalAdmin
        ]
    ];

    foreach ($preservationTests as $test) {

        [$label, $id, $original] = $test;

        check(
            "{$label} remains unchanged",

            getSubmission(
                $pdo,
                $id
            ) === $original
        );
    }

    check(
        'Published recipe remains intact',

        getRecipe(
            $pdo,
            $recipeId
        ) === $originalRecipe
    );

    /*
    |--------------------------------------------------------------------------
    | 17. User B withdraws own submission
    |--------------------------------------------------------------------------
    */

    echo "\nUSER B WITHDRAWAL TESTS\n";

    loginAs($userB);

    $service = new RecipeSubmissionService();

    $service->withdrawSubmission(
        $userBId
    );

    check(
        'User B can withdraw own pending submission',

        getSubmission(
            $pdo,
            $userBId
        ) === null
    );

    $result = $service->getMySubmissions();

    check(
        'User B personal submission list is empty',

        ($result['records'] ?? null) === []
    );

    check(
        'User A remaining submission preserved',

        getSubmission(
            $pdo,
            $preservedId
        ) === $originalPreserved
    );

    /*
    |--------------------------------------------------------------------------
    | 18. Administrator withdraws own submission
    |--------------------------------------------------------------------------
    */

    echo "\nADMINISTRATOR WITHDRAWAL TESTS\n";

    loginAs($admin);

    $service = new RecipeSubmissionService();

    $service->withdrawSubmission(
        $adminId
    );

    check(
        'Administrator can withdraw own pending submission',

        getSubmission(
            $pdo,
            $adminId
        ) === null
    );

    check(
        'Approved contributor submission preserved',

        getSubmission(
            $pdo,
            $approvedId
        ) === $originalApproved
    );

    /*
    |--------------------------------------------------------------------------
    | 19. Final database verification
    |--------------------------------------------------------------------------
    */

    echo "\nDATABASE INTEGRITY TESTS\n";

    $counts = getTableCounts(
        $pdo,
        $tables
    );

    check(
        'Exactly three temporary submissions remain',

        $counts['recipe_submissions']

            === $baseline['recipe_submissions'] + 3
    );

    check(
        'Three temporary users remain',

        $counts['users']

            === $baseline['users'] + 3
    );

    check(
        'Only approved fixture added to recipes',

        $counts['recipes']

            === $baseline['recipes'] + 1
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

            $counts[$table]

                === $baseline[$table]
        );
    }

    check(
        'Published recipe preserved after all withdrawals',

        getRecipe(
            $pdo,
            $recipeId
        ) === $originalRecipe
    );

} catch (Throwable $exception) {

    check(
        'Test execution completed successfully',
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
    | 20. Temporary data cleanup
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

                echo $exception->getMessage() .
                    PHP_EOL;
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
| Final test report
|--------------------------------------------------------------------------
*/

echo "\n========================================\n";

echo "WITHDRAW SUBMISSION TEST RESULTS\n";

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
