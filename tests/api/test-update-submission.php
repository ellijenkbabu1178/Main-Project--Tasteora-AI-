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

    if ($condition) {

        echo "[PASS] {$label}\n";
        $passed++;

    } else {

        echo "[FAIL] {$label}\n";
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
| Database baseline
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
            'Original temporary recipe description.',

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
| Retrieve actual database record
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
| Start test execution
|--------------------------------------------------------------------------
*/

ob_start();

echo "========================================\n";
echo "TASTEORA AI\n";
echo "UPDATE RECIPE SUBMISSION TESTS\n";
echo "========================================\n";

try {

    /*
    |--------------------------------------------------------------------------
    | 1. Database connection and baseline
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
        "submission.update.a.{$token}@example.com",
        'Update Test User A'
    );

    $temporaryUsers[] = $userA;

    $userB = createTestUser(
        $pdo,
        "submission.update.b.{$token}@example.com",
        'Update Test User B'
    );

    $temporaryUsers[] = $userB;

    $admin = createTestUser(
        $pdo,
        "submission.update.admin.{$token}@example.com",
        'Update Test Administrator',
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
        "Temporary Update Pending {$token}"
    );

    $approvedId = createSubmission(
        $service,
        "Temporary Update Approved {$token}"
    );

    $rejectedId = createSubmission(
        $service,
        "Temporary Update Rejected {$token}"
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
    | 4. Prepare approved test fixture
    |--------------------------------------------------------------------------
    */

    $recipeTitle =
        "Temporary Update Published {$token}";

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
                'Temporary approved test fixture.',
            'instructions' =>
                'Temporary test instructions.',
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
    | 5. Prepare rejected test fixture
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
    | 6. Capture original records
    |--------------------------------------------------------------------------
    */

    $original = getSubmission(
        $pdo,
        $pendingId
    );

    $approvedOriginal = getSubmission(
        $pdo,
        $approvedId
    );

    $rejectedOriginal = getSubmission(
        $pdo,
        $rejectedId
    );

    check(
        'Pending fixture verified',
        $original['status'] === 'Pending'
    );

    check(
        'Approved fixture verified',
        $approvedOriginal['status'] === 'Approved'
    );

    check(
        'Rejected fixture verified',
        $rejectedOriginal['status'] === 'Rejected'
    );

    /*
    |--------------------------------------------------------------------------
    | 7. Update recipe title only
    |--------------------------------------------------------------------------
    */

    echo "\nPARTIAL UPDATE TESTS\n";

    $newTitle =
        "Updated Temporary Recipe {$token}";

    $result = $service->updateSubmission(
        $pendingId,
        [
            'title' => $newTitle
        ]
    );

    check(
        'Update service returns an array',
        is_array($result)
    );

    $record = getSubmission(
        $pdo,
        $pendingId
    );

    check(
        'Recipe title updated',
        $record['title'] === $newTitle
    );

    foreach ($original as $field => $value) {

        if ($field === 'updated_at') {

            check(
                'Update timestamp is valid',
                isset($record['updated_at']) &&
                strtotime($record['updated_at']) !== false &&
                (
                    $value === null ||
                    strtotime($record['updated_at']) >= strtotime($value)
                )
            );

            continue;
        }

        if ($field === 'title') {
            continue;
        }

        check(
            "Title-only update preserves {$field}",
            $record[$field] === $value
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 8. Update description and instructions
    |--------------------------------------------------------------------------
    */

    $newDescription =
        'Updated recipe description.';

    $newInstructions =
        "1. Prepare ingredients.\n" .
        "2. Mix ingredients.\n" .
        "3. Cook until ready.";

    $service->updateSubmission(
        $pendingId,
        [
            'description' => $newDescription,
            'instructions' => $newInstructions
        ]
    );

    $record = getSubmission(
        $pdo,
        $pendingId
    );

    check(
        'Description updated',

        $record['description']
            === $newDescription
    );

    check(
        'Instructions updated',

        $record['instructions']
            === $newInstructions
    );

    check(
        'Previous title update preserved',

        $record['title'] === $newTitle
    );

    /*
    |--------------------------------------------------------------------------
    | 9. Update recipe metadata
    |--------------------------------------------------------------------------
    */

    echo "\nMETADATA UPDATE TESTS\n";

    $changes = [
        'prep_time' => 20,
        'cooking_time' => 35,
        'servings' => 6,
        'difficulty' => 'Medium',
        'region' => 'Malabar',
        'category' => 'Main Course',
        'dietary_type' => 'Vegetarian',
        'image' => 'temporary-recipe.webp'
    ];

    $service->updateSubmission(
        $pendingId,
        $changes
    );

    $record = getSubmission(
        $pdo,
        $pendingId
    );

    foreach ($changes as $field => $value) {

        $actual = $record[$field];

        if (is_int($value)) {
            $actual = (int) $actual;
        }

        check(
            "{$field} updated correctly",
            $actual === $value
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 10. Replace ingredient list
    |--------------------------------------------------------------------------
    */

    echo "\nINGREDIENT UPDATE TESTS\n";

    $newIngredients = [
        [
            'name' => 'Coconut',
            'quantity' => '2',
            'unit' => 'cups'
        ],
        [
            'name' => 'Water',
            'quantity' => '1',
            'unit' => 'cup'
        ],
        [
            'name' => "New Test Ingredient {$token}",
            'quantity' => '1',
            'unit' => 'tsp'
        ]
    ];

    $service->updateSubmission(
        $pendingId,
        [
            'ingredients' => $newIngredients
        ]
    );

    $record = getSubmission(
        $pdo,
        $pendingId
    );

    $storedIngredients = json_decode(
        $record['ingredients'],
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    check(
        'Three updated ingredients stored',
        count($storedIngredients) === 3
    );

    check(
        'Updated ingredient quantity preserved',

        $storedIngredients[0]['quantity']
            === '2'
    );

    check(
        'New ingredient included',

        $storedIngredients[2]['name']
            === "New Test Ingredient {$token}"
    );

    check(
        'Previous ingredient list replaced',

        !in_array(
            'Rice Flour',
            array_column(
                $storedIngredients,
                'name'
            ),
            true
        )
    );

    /*
    |--------------------------------------------------------------------------
    | 11. Malayalam Unicode update
    |--------------------------------------------------------------------------
    */

    echo "\nMALAYALAM UPDATE TESTS\n";

    $malayalamTitle =
        "കേരള പാചകക്കുറിപ്പ് {$token}";

    $malayalamInstructions =
        'ചേരുവകൾ ചേർത്ത് നന്നായി വേവിക്കുക.';

    $service->updateSubmission(
        $pendingId,
        [
            'title' => $malayalamTitle,
            'instructions' =>
                $malayalamInstructions
        ]
    );

    $record = getSubmission(
        $pdo,
        $pendingId
    );

    check(
        'Malayalam title preserved',

        $record['title'] === $malayalamTitle
    );

    check(
        'Malayalam instructions preserved',

        $record['instructions']
            === $malayalamInstructions
    );

    /*
    |--------------------------------------------------------------------------
    | 12. Clear optional fields
    |--------------------------------------------------------------------------
    */

    echo "\nOPTIONAL FIELD TESTS\n";

    $service->updateSubmission(
        $pendingId,
        [
            'description' => null,
            'image' => null
        ]
    );

    $record = getSubmission(
        $pdo,
        $pendingId
    );

    check(
        'Optional description cleared',
        $record['description'] === null
    );

    check(
        'Optional image cleared',
        $record['image'] === null
    );

    /*
    |--------------------------------------------------------------------------
    | 13. Capture valid updated state
    |--------------------------------------------------------------------------
    */

    $validState = getSubmission(
        $pdo,
        $pendingId
    );

    /*
    |--------------------------------------------------------------------------
    | 14. Invalid update validation
    |--------------------------------------------------------------------------
    */

    echo "\nINVALID UPDATE TESTS\n";

    $invalidChanges = [

        'Empty update' => [],

        'Empty title' => [
            'title' => ''
        ],

        'Title too long' => [
            'title' => str_repeat('A', 201)
        ],

        'Empty instructions' => [
            'instructions' => ''
        ],

        'Negative preparation time' => [
            'prep_time' => -1
        ],

        'Cooking time exceeds maximum' => [
            'cooking_time' => 1441
        ],

        'Invalid servings' => [
            'servings' => 0
        ],

        'Invalid difficulty' => [
            'difficulty' => 'Expert'
        ],

        'Invalid dietary type' => [
            'dietary_type' => 'Unknown'
        ],

        'Empty ingredients' => [
            'ingredients' => []
        ],

        'Invalid ingredients type' => [
            'ingredients' => 'Coconut'
        ],

        'Duplicate ingredients' => [
            'ingredients' => [
                [
                    'name' => 'Coconut',
                    'quantity' => '1'
                ],
                [
                    'name' => ' coconut ',
                    'quantity' => '2'
                ]
            ]
        ],

        'Invalid image path' => [
            'image' => '../private.jpg'
        ],

        'Invalid image extension' => [
            'image' => 'recipe.php'
        ],

        'Unknown field' => [
            'unknown_field' => 'Invalid'
        ],

        'Mixed valid and invalid changes' => [
            'title' => 'Must not be saved',
            'servings' => -1
        ]
    ];

    foreach (
        $invalidChanges as $label => $changes
    ) {

        expectRejection(
            "{$label} rejected",

            fn() => $service->updateSubmission(
                $pendingId,
                $changes
            ),

            [InvalidArgumentException::class]
        );

        check(
            "{$label} leaves database unchanged",

            getSubmission(
                $pdo,
                $pendingId
            ) === $validState
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 15. Protected field manipulation
    |--------------------------------------------------------------------------
    */

    echo "\nPROTECTED FIELD TESTS\n";

    $protectedFields = [

        'id' => $approvedId,

        'user_id' => $userB['id'],

        'role' => 'admin',

        'status' => 'Approved',

        'reviewed_by' => $admin['id'],

        'reviewed_at' =>
            date('Y-m-d H:i:s'),

        'rejection_reason' =>
            'Injected feedback',

        'published_recipe_id' => $recipeId,

        'submitted_at' =>
            '2020-01-01 00:00:00'
    ];

    foreach (
        $protectedFields as $field => $value
    ) {

        expectRejection(
            "Protected field {$field} rejected",

            fn() => $service->updateSubmission(
                $pendingId,
                [$field => $value]
            ),

            [InvalidArgumentException::class]
        );

        check(
            "{$field} injection leaves record unchanged",

            getSubmission(
                $pdo,
                $pendingId
            ) === $validState
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 16. Reviewed submission protection
    |--------------------------------------------------------------------------
    */

    echo "\nSUBMISSION STATUS PROTECTION\n";

    expectRejection(
        'Approved submission cannot be updated',

        fn() => $service->updateSubmission(
            $approvedId,
            [
                'title' => 'Unauthorised change'
            ]
        ),

        [
            RuntimeException::class,
            InvalidArgumentException::class
        ]
    );

    expectRejection(
        'Rejected submission cannot be updated',

        fn() => $service->updateSubmission(
            $rejectedId,
            [
                'title' => 'Unauthorised change'
            ]
        ),

        [
            RuntimeException::class,
            InvalidArgumentException::class
        ]
    );

    check(
        'Approved submission remains unchanged',

        getSubmission(
            $pdo,
            $approvedId
        ) === $approvedOriginal
    );

    check(
        'Rejected submission remains unchanged',

        getSubmission(
            $pdo,
            $rejectedId
        ) === $rejectedOriginal
    );

    /*
    |--------------------------------------------------------------------------
    | 17. Guest access restriction
    |--------------------------------------------------------------------------
    */

    echo "\nGUEST ACCESS TESTS\n";

    Session::logout();

    $service = new RecipeSubmissionService();

    expectRejection(
        'Guest cannot update submission',

        fn() => $service->updateSubmission(
            $pendingId,
            [
                'title' => 'Guest modification'
            ]
        ),

        [AuthenticationException::class]
    );

    /*
    |--------------------------------------------------------------------------
    | 18. User B ownership protection
    |--------------------------------------------------------------------------
    */

    echo "\nOWNERSHIP PROTECTION TESTS\n";

    loginAs($userB);

    $service = new RecipeSubmissionService();

    expectRejection(
        'User B cannot update User A submission',

        fn() => $service->updateSubmission(
            $pendingId,
            [
                'title' => 'Ownership violation'
            ]
        ),

        [
            RuntimeException::class,
            InvalidArgumentException::class
        ]
    );

    $userBSubmissionId = createSubmission(
        $service,
        "Temporary Update User B {$token}"
    );

    $service->updateSubmission(
        $userBSubmissionId,
        [
            'title' =>
                "Updated User B Recipe {$token}"
        ]
    );

    $userBRecord = getSubmission(
        $pdo,
        $userBSubmissionId
    );

    check(
        'User B can update own submission',

        $userBRecord['title']
            === "Updated User B Recipe {$token}"
    );

    check(
        'User B ownership preserved',

        (int) $userBRecord['user_id']
            === $userB['id']
    );

    /*
    |--------------------------------------------------------------------------
    | 19. Administrator personal API restriction
    |--------------------------------------------------------------------------
    */

    loginAs($admin);

    $service = new RecipeSubmissionService();

    expectRejection(
        'Administrator cannot edit another user submission through personal service',

        fn() => $service->updateSubmission(
            $pendingId,
            [
                'title' => 'Admin modification'
            ]
        ),

        [
            RuntimeException::class,
            InvalidArgumentException::class
        ]
    );

    check(
        'Unauthorised operations leave submission unchanged',

        getSubmission(
            $pdo,
            $pendingId
        ) === $validState
    );

    /*
    |--------------------------------------------------------------------------
    | 20. Invalid submission identifiers
    |--------------------------------------------------------------------------
    */

    echo "\nIDENTIFIER VALIDATION TESTS\n";

    loginAs($userA);

    $service = new RecipeSubmissionService();

    foreach (
        [0, -1, 'abc', '2147483648']
        as $invalidId
    ) {

        expectRejection(
            'Invalid ID rejected: ' .
                json_encode($invalidId),

            fn() => $service->updateSubmission(
                $invalidId,
                [
                    'title' => 'Invalid ID test'
                ]
            ),

            [InvalidArgumentException::class]
        );
    }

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
        'Nonexistent submission cannot be updated',

        fn() => $service->updateSubmission(
            $missingId,
            [
                'title' => 'Missing submission'
            ]
        ),

        [
            RuntimeException::class,
            InvalidArgumentException::class
        ]
    );

    /*
    |--------------------------------------------------------------------------
    | 21. Verify immutable fields
    |--------------------------------------------------------------------------
    */

    echo "\nDATABASE INTEGRITY TESTS\n";

    $finalRecord = getSubmission(
        $pdo,
        $pendingId
    );

    $immutableFields = [
        'id',
        'user_id',
        'status',
        'reviewed_by',
        'reviewed_at',
        'rejection_reason',
        'published_recipe_id',
        'submitted_at'
    ];

    foreach ($immutableFields as $field) {

        check(
            "Immutable field {$field} preserved",

            $finalRecord[$field]
                === $original[$field]
        );
    }

    check(
        'Submission remains pending',

        $finalRecord['status'] === 'Pending'
    );

    check(
        'Submission remains unpublished',

        $finalRecord['published_recipe_id']
            === null
    );

    /*
    |--------------------------------------------------------------------------
    | 22. Verify database counts
    |--------------------------------------------------------------------------
    */

    $counts = getTableCounts(
        $pdo,
        $tables
    );

    check(
        'Exactly four temporary submissions exist',

        $counts['recipe_submissions']
            === $baseline['recipe_submissions'] + 4
    );

    check(
        'Only approved test fixture added to recipes',

        $counts['recipes']
            === $baseline['recipes'] + 1
    );

    check(
        'Exactly three temporary users exist',

        $counts['users']
            === $baseline['users'] + 3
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

    /*
    |--------------------------------------------------------------------------
    | 23. Verify final service retrieval
    |--------------------------------------------------------------------------
    */

    $details = $service->getMySubmission(
        $pendingId
    );

    check(
        'Updated submission accessible through service',

        (int) ($details['id'] ?? 0)
            === $pendingId
    );

    check(
        'Updated title returned through service',

        ($details['title'] ?? null)
            === $malayalamTitle
    );

    check(
        'Updated ingredients returned as array',

        isset($details['ingredients']) &&

        is_array($details['ingredients']) &&

        count($details['ingredients']) === 3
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
    | 24. Temporary data cleanup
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

echo "UPDATE SUBMISSION TEST RESULTS\n";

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
