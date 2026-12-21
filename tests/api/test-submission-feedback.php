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
| Expected exception helper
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

        echo "Unexpectedly accepted request.\n";

    } catch (Throwable $exception) {

        check(
            $label,
            $exception instanceof $expectedException
        );

        echo "Exception: " .
            get_class($exception) .
            PHP_EOL;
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
| Create temporary account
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
| Authenticate test user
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
            'Temporary feedback test recipe.',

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
| Retrieve complete database record
|--------------------------------------------------------------------------
*/

function getSubmission(
    PDO $pdo,
    int $id
): array {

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

    if ($record === false) {

        throw new RuntimeException(
            "Submission {$id} not found."
        );
    }

    return $record;
}

/*
|--------------------------------------------------------------------------
| Find fields in nested service responses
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
| Verify returned feedback fields
|--------------------------------------------------------------------------
*/

function checkFeedbackField(
    string $label,
    array $feedback,
    string $field,
    mixed $expected
): void {

    $values = findFields(
        $feedback,
        $field
    );

    check(
        $label,
        count($values) > 0 &&
        count(
            array_filter(
                $values,
                fn($value) => $value !== $expected
            )
        ) === 0
    );
}

/*
|--------------------------------------------------------------------------
| Check available action flags
|--------------------------------------------------------------------------
*/

function checkAction(
    string $label,
    array $actions,
    string $field,
    bool $expected
): void {

    $values = findFields(
        $actions,
        $field
    );

    if (count($values) !== 1) {

        check($label, false);

        echo "Expected one action field: "
            . $field . PHP_EOL;

        return;
    }

    check(
        $label,
        $values[0] === $expected
    );
}

/*
|--------------------------------------------------------------------------
| Check private fields recursively
|--------------------------------------------------------------------------
*/

function checkPrivacy(
    string $label,
    array $data
): void {

    $privateFields = [
        'password',
        'password_hash',
        'session_id',
        'csrf_token',
        'admin_notes'
    ];

    foreach ($privateFields as $field) {

        check(
            "{$label} excludes {$field}",
            findFields($data, $field) === []
        );
    }
}

/*
|--------------------------------------------------------------------------
| Start test execution
|--------------------------------------------------------------------------
*/

ob_start();

echo "========================================\n";
echo "TASTEORA AI\n";
echo "SUBMISSION FEEDBACK AND ACTION TESTS\n";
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
    | 2. Temporary accounts
    |--------------------------------------------------------------------------
    */

    $userA = createTestUser(
        $pdo,
        "submission.feedback.a.{$token}@example.com",
        'Feedback Test User A'
    );

    $temporaryUsers[] = $userA;

    $userB = createTestUser(
        $pdo,
        "submission.feedback.b.{$token}@example.com",
        'Feedback Test User B'
    );

    $temporaryUsers[] = $userB;

    $admin = createTestUser(
        $pdo,
        "submission.feedback.admin.{$token}@example.com",
        'Feedback Test Administrator',
        'admin'
    );

    $temporaryUsers[] = $admin;

    check(
        'Three temporary accounts created',
        count($temporaryUsers) === 3
    );

    /*
    |--------------------------------------------------------------------------
    | 3. Create submission fixtures
    |--------------------------------------------------------------------------
    */

    loginAs($userA);

    $service = new RecipeSubmissionService();

    $pendingId = createSubmission(
        $service,
        "Temporary Feedback Pending {$token}"
    );

    $approvedId = createSubmission(
        $service,
        "Temporary Feedback Approved {$token}"
    );

    $rejectedId = createSubmission(
        $service,
        "Temporary Feedback Rejected {$token}"
    );

    check(
        'Three distinct submissions created',

        count(array_unique([
            $pendingId,
            $approvedId,
            $rejectedId
        ])) === 3
    );

    /*
    |--------------------------------------------------------------------------
    | 4. Approved submission fixture
    |--------------------------------------------------------------------------
    */

    $recipeTitle =
        "Temporary Feedback Published {$token}";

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
    | 5. Rejected submission fixture
    |--------------------------------------------------------------------------
    */

    $rejectionReason =
        'Please provide clearer cooking instructions ' .
        'and accurate ingredient quantities.';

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
        'reason' => $rejectionReason,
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
    | 6. Add private administrator note
    |--------------------------------------------------------------------------
    */

    $columns = $pdo
        ->query(
            "SHOW COLUMNS FROM recipe_submissions"
        )
        ->fetchAll(PDO::FETCH_COLUMN);

    if (in_array(
        'admin_notes',
        $columns,
        true
    )) {

        $statement = $pdo->prepare(
            "UPDATE recipe_submissions

             SET admin_notes = :notes

             WHERE id = :id
               AND user_id = :owner"
        );

        $statement->execute([
            'notes' =>
                "Private test note {$token}",
            'id' => $rejectedId,
            'owner' => $userA['id']
        ]);

        check(
            'Private administrator note fixture created',
            $statement->rowCount() === 1
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 7. Capture original database records
    |--------------------------------------------------------------------------
    */

    $originals = [

        $pendingId => getSubmission(
            $pdo,
            $pendingId
        ),

        $approvedId => getSubmission(
            $pdo,
            $approvedId
        ),

        $rejectedId => getSubmission(
            $pdo,
            $rejectedId
        )
    ];

    $beforeReads = getTableCounts(
        $pdo,
        $tables
    );

    /*
    |--------------------------------------------------------------------------
    | 8. Pending submission feedback
    |--------------------------------------------------------------------------
    */

    echo "\nPENDING FEEDBACK TESTS\n";

    $pendingFeedback =
        $service->getMySubmissionFeedback(
            $pendingId
        );

    check(
        'Pending feedback returned as array',
        is_array($pendingFeedback)
    );

    checkFeedbackField(
        'Pending feedback has correct status',
        $pendingFeedback,
        'status',
        'Pending'
    );

    check(
        'Pending feedback contains no rejection reason',

        array_filter(
            findFields(
                $pendingFeedback,
                'rejection_reason'
            ),
            fn($value) => $value !== null
                && $value !== ''
        ) === []
    );

    check(
        'Pending feedback contains no published recipe ID',

        array_filter(
            findFields(
                $pendingFeedback,
                'published_recipe_id'
            ),
            fn($value) => $value !== null
        ) === []
    );

    checkPrivacy(
        'Pending feedback',
        $pendingFeedback
    );

    /*
    |--------------------------------------------------------------------------
    | 9. Approved submission feedback
    |--------------------------------------------------------------------------
    */

    echo "\nAPPROVED FEEDBACK TESTS\n";

    $approvedFeedback =
        $service->getMySubmissionFeedback(
            $approvedId
        );

    check(
        'Approved feedback returned as array',
        is_array($approvedFeedback)
    );

    checkFeedbackField(
        'Approved feedback has correct status',
        $approvedFeedback,
        'status',
        'Approved'
    );

    $publishedIds = findFields(
        $approvedFeedback,
        'published_recipe_id'
    );

    check(
        'Approved feedback identifies published recipe',

        count($publishedIds) > 0 &&

        count(
            array_filter(
                $publishedIds,
                fn($value) =>
                    (int) $value !== $recipeId
            )
        ) === 0
    );

    check(
        'Approved feedback has no rejection reason',

        array_filter(
            findFields(
                $approvedFeedback,
                'rejection_reason'
            ),
            fn($value) => $value !== null
                && $value !== ''
        ) === []
    );

    checkPrivacy(
        'Approved feedback',
        $approvedFeedback
    );

    /*
    |--------------------------------------------------------------------------
    | 10. Rejected submission feedback
    |--------------------------------------------------------------------------
    */

    echo "\nREJECTED FEEDBACK TESTS\n";

    $rejectedFeedback =
        $service->getMySubmissionFeedback(
            $rejectedId
        );

    check(
        'Rejected feedback returned as array',
        is_array($rejectedFeedback)
    );

    checkFeedbackField(
        'Rejected feedback has correct status',
        $rejectedFeedback,
        'status',
        'Rejected'
    );

    checkFeedbackField(
        'Correct rejection reason returned',
        $rejectedFeedback,
        'rejection_reason',
        $rejectionReason
    );

    check(
        'Rejected feedback contains no published recipe ID',

        array_filter(
            findFields(
                $rejectedFeedback,
                'published_recipe_id'
            ),
            fn($value) => $value !== null
        ) === []
    );

    checkPrivacy(
        'Rejected feedback',
        $rejectedFeedback
    );

    check(
        'Private administrator note content not exposed',

        !str_contains(
            json_encode(
                $rejectedFeedback,
                JSON_THROW_ON_ERROR
            ),
            "Private test note {$token}"
        )
    );

    /*
    |--------------------------------------------------------------------------
    | 11. Available action tests
    |--------------------------------------------------------------------------
    */

    echo "\nAVAILABLE ACTION TESTS\n";

    $actionFixtures = [
        'Pending' => $pendingId,
        'Approved' => $approvedId,
        'Rejected' => $rejectedId
    ];

    foreach (
        $actionFixtures as $status => $id
    ) {

        $actions =
            $service->getMySubmissionActions(
                $id
            );

        check(
            "{$status} actions returned as array",
            is_array($actions)
        );

        echo "\n{$status} action response:\n";

        echo json_encode(
            $actions,
            JSON_PRETTY_PRINT |
            JSON_THROW_ON_ERROR
        ) . PHP_EOL;

        $isPending = $status === 'Pending';

        checkAction(
            "{$status} edit permission correct",
            $actions,
            'can_edit',
            $isPending
        );

        checkAction(
            "{$status} withdrawal permission correct",
            $actions,
            'can_withdraw',
            $isPending
        );

        checkPrivacy(
            "{$status} actions",
            $actions
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 12. Read-only behaviour
    |--------------------------------------------------------------------------
    */

    echo "\nREAD-ONLY VERIFICATION\n";

    foreach ($originals as $id => $original) {

        check(
            "Feedback and actions preserve submission {$id}",

            getSubmission(
                $pdo,
                $id
            ) === $original
        );
    }

    check(
        'Feedback and action retrieval changes no table counts',

        getTableCounts(
            $pdo,
            $tables
        ) === $beforeReads
    );

    /*
    |--------------------------------------------------------------------------
    | 13. Guest access restrictions
    |--------------------------------------------------------------------------
    */

    echo "\nGUEST ACCESS TESTS\n";

    Session::logout();

    $service = new RecipeSubmissionService();

    expectRejection(
        'Guest cannot retrieve submission feedback',

        fn() =>
            $service->getMySubmissionFeedback(
                $pendingId
            ),

        AuthenticationException::class
    );

    expectRejection(
        'Guest cannot retrieve submission actions',

        fn() =>
            $service->getMySubmissionActions(
                $pendingId
            ),

        AuthenticationException::class
    );

    /*
    |--------------------------------------------------------------------------
    | 14. User ownership restrictions
    |--------------------------------------------------------------------------
    */

    echo "\nOWNERSHIP PROTECTION TESTS\n";

    loginAs($userB);

    $service = new RecipeSubmissionService();

    foreach (
        $actionFixtures as $status => $id
    ) {

        expectRejection(
            "User B cannot access {$status} feedback",

            fn() =>
                $service->getMySubmissionFeedback(
                    $id
                ),

            AuthorizationException::class
        );

        expectRejection(
            "User B cannot access {$status} actions",

            fn() =>
                $service->getMySubmissionActions(
                    $id
                ),

            AuthorizationException::class
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 15. Administrator personal service restrictions
    |--------------------------------------------------------------------------
    */

    loginAs($admin);

    $service = new RecipeSubmissionService();

    expectRejection(
        'Administrator personal service cannot access another user feedback',

        fn() =>
            $service->getMySubmissionFeedback(
                $rejectedId
            ),

        AuthorizationException::class
    );

    expectRejection(
        'Administrator personal service cannot access another user actions',

        fn() =>
            $service->getMySubmissionActions(
                $pendingId
            ),

        AuthorizationException::class
    );

    /*
    |--------------------------------------------------------------------------
    | 16. Invalid identifiers
    |--------------------------------------------------------------------------
    */

    echo "\nIDENTIFIER VALIDATION TESTS\n";

    loginAs($userA);

    $service = new RecipeSubmissionService();

    $invalidIds = [
        0,
        -1,
        '',
        'abc',
        '2147483648',
        true,
        null,
        1.5,
        []
    ];

    foreach ($invalidIds as $invalidId) {

        $label = json_encode(
            $invalidId,
            JSON_THROW_ON_ERROR
        );

        expectRejection(
            "Feedback rejects invalid ID {$label}",

            fn() =>
                $service->getMySubmissionFeedback(
                    $invalidId
                ),

            InvalidArgumentException::class
        );

        expectRejection(
            "Actions reject invalid ID {$label}",

            fn() =>
                $service->getMySubmissionActions(
                    $invalidId
                ),

            InvalidArgumentException::class
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 17. Nonexistent submission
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
            'Missing-ID fixture unavailable.'
        );
    }

    expectRejection(
        'Nonexistent submission feedback rejected',

        fn() =>
            $service->getMySubmissionFeedback(
                $missingId
            ),

        AuthorizationException::class
    );

    expectRejection(
        'Nonexistent submission actions rejected',

        fn() =>
            $service->getMySubmissionActions(
                $missingId
            ),

        AuthorizationException::class
    );

    /*
    |--------------------------------------------------------------------------
    | 18. Final database verification
    |--------------------------------------------------------------------------
    */

    echo "\nDATABASE INTEGRITY TESTS\n";

    foreach ($originals as $id => $original) {

        check(
            "Submission {$id} remains unchanged",

            getSubmission(
                $pdo,
                $id
            ) === $original
        );
    }

    check(
        'All read operations preserve database counts',

        getTableCounts(
            $pdo,
            $tables
        ) === $beforeReads
    );

    check(
        'Exactly three temporary submissions created',

        $beforeReads['recipe_submissions']
            === $baseline['recipe_submissions'] + 3
    );

    check(
        'Exactly three temporary users created',

        $beforeReads['users']
            === $baseline['users'] + 3
    );

    check(
        'Exactly one temporary recipe created',

        $beforeReads['recipes']
            === $baseline['recipes'] + 1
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
    | 19. Temporary data cleanup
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

echo "SUBMISSION FEEDBACK TEST RESULTS\n";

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
