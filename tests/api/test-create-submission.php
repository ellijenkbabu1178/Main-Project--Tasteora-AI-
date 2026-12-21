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

require_once __DIR__ .
    '/../../backend/models/RecipeSubmission.php';

$passed = 0;
$failed = 0;

$pdo = null;
$baseline = null;
$temporaryUsers = [];

$testToken = bin2hex(random_bytes(12));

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
    string $expectedException = InvalidArgumentException::class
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
            ->query("SELECT COUNT(*) FROM `{$table}`")
            ->fetchColumn();
    }

    return $counts;
}

/*
|--------------------------------------------------------------------------
| Create isolated temporary user
|--------------------------------------------------------------------------
*/

function createTestUser(
    PDO $pdo,
    string $email,
    string $name
): array {

    $password = bin2hex(random_bytes(24));

    $statement = $pdo->prepare(
        "INSERT INTO users
            (name, email, password, role)
         VALUES
            (:name, :email, :password, 'user')"
    );

    $statement->execute([

        'name' => $name,

        'email' => $email,

        'password' => password_hash(
            $password,
            PASSWORD_BCRYPT
        )
    ]);

    return [

        'id' => (int) $pdo->lastInsertId(),

        'name' => $name,

        'email' => $email,

        'role' => 'user'
    ];
}

/*
|--------------------------------------------------------------------------
| Retrieve actual database submission
|--------------------------------------------------------------------------
*/

function getSubmission(
    PDO $pdo,
    int $submissionId
): ?array {

    $statement = $pdo->prepare(
        "SELECT *
         FROM recipe_submissions
         WHERE id = :id"
    );

    $statement->execute([
        'id' => $submissionId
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
| Count submissions belonging to one user
|--------------------------------------------------------------------------
*/

function countUserSubmissions(
    PDO $pdo,
    int $userId
): int {

    $statement = $pdo->prepare(
        "SELECT COUNT(*)
         FROM recipe_submissions
         WHERE user_id = :user_id"
    );

    $statement->execute([
        'user_id' => $userId
    ]);

    return (int) $statement->fetchColumn();
}

/*
|--------------------------------------------------------------------------
| Start test execution
|--------------------------------------------------------------------------
*/

ob_start();

echo "========================================\n";
echo "TASTEORA AI\n";
echo "CREATE RECIPE SUBMISSION TESTS\n";
echo "========================================\n";

try {

    /*
    |--------------------------------------------------------------------------
    | 1. Connect and capture database baseline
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
    | 2. Create temporary test accounts
    |--------------------------------------------------------------------------
    */

    $userA = createTestUser(

        $pdo,

        "submission.create.a.{$testToken}@example.com",

        'Submission Test User A'
    );

    $temporaryUsers[] = $userA;

    $userB = createTestUser(

        $pdo,

        "submission.create.b.{$testToken}@example.com",

        'Submission Test User B'
    );

    $temporaryUsers[] = $userB;

    check(
        'Two isolated test users created',

        $userA['id'] > 0 &&

        $userB['id'] > 0 &&

        $userA['id'] !== $userB['id']
    );

    /*
    |--------------------------------------------------------------------------
    | 3. Prepare valid submission
    |--------------------------------------------------------------------------
    */

    $title = "Temporary Submission Test {$testToken}";

    $validData = [

        'title' => $title,

        'description' =>
            'Traditional Kerala recipe for automated testing.',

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
            ],

            [
                'name' => "Test Ingredient {$testToken}",
                'quantity' => '1',
                'unit' => 'tsp'
            ]
        ],

        'instructions' =>
            "1. Prepare ingredients.\n" .
            "2. Mix thoroughly.\n" .
            "3. Cook until ready.",

        'prep_time' => 15,

        'cooking_time' => 25,

        'servings' => 4,

        'difficulty' => 'Easy',

        'region' => 'Kerala',

        'category' => 'Breakfast',

        'dietary_type' => 'Vegan',

        'image' => null
    ];

    /*
    |--------------------------------------------------------------------------
    | 4. Guest access restriction
    |--------------------------------------------------------------------------
    */

    echo "\nGUEST ACCESS TESTS\n";

    Session::start();

    Session::logout();

    $service = new RecipeSubmissionService();

    expectRejection(

        'Guest cannot create submission',

        fn() => $service->submitRecipe($validData),

        AuthenticationException::class
    );

    /*
    |--------------------------------------------------------------------------
    | 5. Authenticate User A
    |--------------------------------------------------------------------------
    */

    Session::login($userA);

    check(
        'User A authenticated',

        AuthMiddleware::getCurrentUserId()
            === $userA['id']
    );

    $service = new RecipeSubmissionService();

    /*
    |--------------------------------------------------------------------------
    | 6. Create valid submission
    |--------------------------------------------------------------------------
    */

    echo "\nVALID SUBMISSION TESTS\n";

    $result = $service->submitRecipe(
        $validData
    );

    check(
        'Submission service returns an array',
        is_array($result)
    );

    $submissionId = (int) (
        $result['submission_id'] ?? 0
    );

    check(
        'Submission identifier returned',
        $submissionId > 0
    );

    if ($submissionId <= 0) {

        throw new RuntimeException(
            'Missing submission identifier.'
        );
    }

    $record = getSubmission(
        $pdo,
        $submissionId
    );

    check(
        'Submission exists in database',
        $record !== null
    );

    if ($record === null) {

        throw new RuntimeException(
            'Created submission could not be retrieved.'
        );
    }

    check(
        'Submission belongs to User A',

        (int) $record['user_id']
            === $userA['id']
    );

    check(
        'Correct recipe title stored',

        $record['title'] === $title
    );

    check(
        'Status automatically assigned Pending',

        $record['status'] === 'Pending'
    );

    check(
        'Reviewer is initially null',

        $record['reviewed_by'] === null
    );

    check(
        'Review date is initially null',

        $record['reviewed_at'] === null
    );

    check(
        'Rejection reason is initially null',

        $record['rejection_reason'] === null
    );

    check(
        'Published recipe ID is initially null',

        $record['published_recipe_id'] === null
    );

    check(
        'Preparation time preserved',

        (int) $record['prep_time'] === 15
    );

    check(
        'Cooking time preserved',

        (int) $record['cooking_time'] === 25
    );

    check(
        'Servings preserved',

        (int) $record['servings'] === 4
    );

    check(
        'Difficulty preserved',

        $record['difficulty'] === 'Easy'
    );

    check(
        'Dietary type preserved',

        $record['dietary_type'] === 'Vegan'
    );

    check(
        'Region preserved',

        $record['region'] === 'Kerala'
    );

    check(
        'Category preserved',

        $record['category'] === 'Breakfast'
    );

    check(
        'Cooking instructions preserved',

        $record['instructions']
            === $validData['instructions']
    );

    /*
    |--------------------------------------------------------------------------
    | 7. Verify ingredient JSON storage
    |--------------------------------------------------------------------------
    */

    echo "\nINGREDIENT STORAGE TESTS\n";

    $ingredients = json_decode(

        $record['ingredients'],

        true,

        512,

        JSON_THROW_ON_ERROR
    );

    check(
        'Ingredients stored as valid JSON',

        is_array($ingredients)
    );

    check(
        'All three ingredients stored',

        count($ingredients) === 3
    );

    check(
        'Existing ingredient name preserved',

        ($ingredients[0]['name'] ?? null)
            === 'Coconut'
    );

    check(
        'New ingredient name preserved',

        ($ingredients[2]['name'] ?? null)
            === "Test Ingredient {$testToken}"
    );

    check(
        'Ingredient quantity preserved',

        ($ingredients[0]['quantity'] ?? null)
            === '1'
    );

    check(
        'Ingredient unit preserved',

        ($ingredients[0]['unit'] ?? null)
            === 'cup'
    );

    /*
    |--------------------------------------------------------------------------
    | 8. Verify submission is not published
    |--------------------------------------------------------------------------
    */

    echo "\nPUBLICATION PROTECTION TESTS\n";

    $statement = $pdo->prepare(
        "SELECT COUNT(*)
         FROM recipes
         WHERE title = :title"
    );

    $statement->execute([
        'title' => $title
    ]);

    check(
        'Pending submission not present in recipes table',

        (int) $statement->fetchColumn() === 0
    );

    $statement = $pdo->prepare(
        "SELECT COUNT(*)
         FROM ingredients
         WHERE name = :name"
    );

    $statement->execute([

        'name' => "Test Ingredient {$testToken}"
    ]);

    check(
        'New ingredient not added before approval',

        (int) $statement->fetchColumn() === 0
    );

    $currentCounts = getTableCounts(
        $pdo,
        $tables
    );

    check(
        'Published recipe count unchanged',

        $currentCounts['recipes']
            === $baseline['recipes']
    );

    check(
        'Ingredient count unchanged',

        $currentCounts['ingredients']
            === $baseline['ingredients']
    );

    check(
        'Recipe ingredient relationships unchanged',

        $currentCounts['recipe_ingredients']
            === $baseline['recipe_ingredients']
    );

    /*
    |--------------------------------------------------------------------------
    | 9. Malayalam Unicode support
    |--------------------------------------------------------------------------
    */

    echo "\nMALAYALAM CONTENT TESTS\n";

    $malayalamData = $validData;

    $malayalamData['title'] =
        "കേരള പാചകക്കുറിപ്പ് {$testToken}";

    $malayalamData['description'] =
        'കേരളത്തിലെ പരമ്പരാഗത വിഭവം.';

    $malayalamData['instructions'] =
        'ചേരുവകൾ ചേർത്ത് നന്നായി വേവിക്കുക.';

    $malayalamData['ingredients'] = [

        [
            'name' => 'തേങ്ങ',
            'quantity' => '1',
            'unit' => 'cup'
        ],

        [
            'name' => 'അരിപ്പൊടി',
            'quantity' => '2',
            'unit' => 'cups'
        ]
    ];

    $malayalamResult =
        $service->submitRecipe($malayalamData);

    $malayalamId = (int) (
        $malayalamResult['submission_id'] ?? 0
    );

    $malayalamRecord = getSubmission(
        $pdo,
        $malayalamId
    );

    check(
        'Malayalam submission created',

        $malayalamRecord !== null
    );

    check(
        'Malayalam title preserved',

        ($malayalamRecord['title'] ?? null)
            === $malayalamData['title']
    );

    check(
        'Malayalam description preserved',

        ($malayalamRecord['description'] ?? null)
            === $malayalamData['description']
    );

    check(
        'Malayalam instructions preserved',

        ($malayalamRecord['instructions'] ?? null)
            === $malayalamData['instructions']
    );

    $malayalamIngredients = json_decode(

        $malayalamRecord['ingredients'] ?? '[]',

        true,

        512,

        JSON_THROW_ON_ERROR
    );

    check(
        'Malayalam ingredient preserved',

        ($malayalamIngredients[0]['name'] ?? null)
            === 'തേങ്ങ'
    );

    /*
    |--------------------------------------------------------------------------
    | 10. Minimal valid submission
    |--------------------------------------------------------------------------
    */

    echo "\nMINIMAL SUBMISSION TESTS\n";

    $minimalData = [

        'title' =>
            "Minimal Submission {$testToken}",

        'ingredients' => [

            [
                'name' => 'Water',
                'quantity' => '1',
                'unit' => 'cup'
            ]
        ],

        'instructions' => 'Prepare the ingredient.'
    ];

    $minimalResult =
        $service->submitRecipe($minimalData);

    $minimalId = (int) (
        $minimalResult['submission_id'] ?? 0
    );

    $minimalRecord = getSubmission(
        $pdo,
        $minimalId
    );

    check(
        'Minimal valid submission accepted',

        $minimalRecord !== null
    );

    check(
        'Minimal submission assigned Pending',

        ($minimalRecord['status'] ?? null)
            === 'Pending'
    );

    check(
        'Default difficulty assigned Easy',

        ($minimalRecord['difficulty'] ?? null)
            === 'Easy'
    );

    /*
    |--------------------------------------------------------------------------
    | 11. Required field validation
    |--------------------------------------------------------------------------
    */

    echo "\nREQUIRED FIELD VALIDATION\n";

    $countBeforeInvalid = countUserSubmissions(
        $pdo,
        $userA['id']
    );

    foreach (
        ['title', 'ingredients', 'instructions']
        as $requiredField
    ) {

        $invalidData = $validData;

        unset($invalidData[$requiredField]);

        expectRejection(

            "Missing {$requiredField} rejected",

            fn() => $service->submitRecipe(
                $invalidData
            )
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 12. Invalid recipe field validation
    |--------------------------------------------------------------------------
    */

    echo "\nINVALID FIELD TESTS\n";

    $invalidFields = [

        ['title', ''],

        ['title', 'A'],

        ['title', str_repeat('A', 201)],

        ['description', str_repeat('A', 5001)],

        ['instructions', ''],

        ['instructions', str_repeat('A', 20001)],

        ['prep_time', -1],

        ['prep_time', 1441],

        ['cooking_time', -1],

        ['cooking_time', 1441],

        ['servings', 0],

        ['servings', 101],

        ['difficulty', 'Expert'],

        ['dietary_type', 'Unknown'],

        ['region', str_repeat('A', 101)],

        ['category', str_repeat('A', 101)],

        ['image', '../private.jpg'],

        ['image', 'recipe.php']
    ];

    foreach ($invalidFields as $index => $test) {

        [$field, $value] = $test;

        $invalidData = $validData;

        $invalidData[$field] = $value;

        expectRejection(

            "Invalid {$field} rejected (case " .
                ($index + 1) . ")",

            fn() => $service->submitRecipe(
                $invalidData
            )
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 13. Ingredient validation
    |--------------------------------------------------------------------------
    */

    echo "\nINVALID INGREDIENT TESTS\n";

    $invalidIngredients = [

        'Empty ingredients' => [],

        'Ingredients supplied as string' =>
            'Coconut, Rice Flour',

        'Missing ingredient name' => [
            [
                'quantity' => '1',
                'unit' => 'cup'
            ]
        ],

        'Empty ingredient name' => [
            [
                'name' => '',
                'quantity' => '1'
            ]
        ],

        'Missing quantity' => [
            [
                'name' => 'Coconut'
            ]
        ],

        'Empty quantity' => [
            [
                'name' => 'Coconut',
                'quantity' => ''
            ]
        ],

        'Numeric quantity instead of string' => [
            [
                'name' => 'Coconut',
                'quantity' => 1
            ]
        ],

        'Ingredient name too long' => [
            [
                'name' => str_repeat('A', 151),
                'quantity' => '1'
            ]
        ],

        'Quantity too long' => [
            [
                'name' => 'Coconut',
                'quantity' => str_repeat('1', 51)
            ]
        ],

        'Unit too long' => [
            [
                'name' => 'Coconut',
                'quantity' => '1',
                'unit' => str_repeat('A', 51)
            ]
        ],

        'Duplicate ingredients' => [
            [
                'name' => 'Coconut',
                'quantity' => '1'
            ],
            [
                'name' => 'Coconut',
                'quantity' => '2'
            ]
        ],

        'Case insensitive duplicate ingredients' => [
            [
                'name' => 'Coconut',
                'quantity' => '1'
            ],
            [
                'name' => ' coconut ',
                'quantity' => '2'
            ]
        ],

        'Unsupported ingredient field' => [
            [
                'name' => 'Coconut',
                'quantity' => '1',
                'ingredient_id' => 1
            ]
        ]
    ];

    $tooManyIngredients = [];

    for ($i = 1; $i <= 101; $i++) {

        $tooManyIngredients[] = [

            'name' => "Ingredient {$i}",

            'quantity' => '1'
        ];
    }

    $invalidIngredients['Too many ingredients'] =
        $tooManyIngredients;

    foreach (
        $invalidIngredients as $label => $ingredients
    ) {

        $invalidData = $validData;

        $invalidData['ingredients'] = $ingredients;

        expectRejection(

            "{$label} rejected",

            fn() => $service->submitRecipe(
                $invalidData
            )
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 14. Protected field manipulation
    |--------------------------------------------------------------------------
    */

    echo "\nPROTECTED FIELD TESTS\n";

    $protectedFields = [

        'id' => 1,

        'user_id' => $userB['id'],

        'role' => 'admin',

        'status' => 'Approved',

        'reviewed_by' => $userB['id'],

        'reviewed_at' => date('Y-m-d H:i:s'),

        'rejection_reason' => 'Injected feedback',

        'published_recipe_id' => 1,

        'submitted_at' => date('Y-m-d H:i:s'),

        'unknown_field' => 'Injected value'
    ];

    foreach ($protectedFields as $field => $value) {

        $invalidData = $validData;

        $invalidData[$field] = $value;

        expectRejection(

            "Protected field {$field} rejected",

            fn() => $service->submitRecipe(
                $invalidData
            )
        );
    }

    check(
        'Invalid requests created no submissions',

        countUserSubmissions(
            $pdo,
            $userA['id']
        ) === $countBeforeInvalid
    );

    /*
    |--------------------------------------------------------------------------
    | 15. Second user submission
    |--------------------------------------------------------------------------
    */

    echo "\nUSER ISOLATION TESTS\n";

    Session::logout();

    Session::login($userB);

    $service = new RecipeSubmissionService();

    $userBData = $validData;

    $userBData['title'] =
        "User B Submission {$testToken}";

    $userBResult = $service->submitRecipe(
        $userBData
    );

    $userBSubmissionId = (int) (
        $userBResult['submission_id'] ?? 0
    );

    $userBRecord = getSubmission(
        $pdo,
        $userBSubmissionId
    );

    check(
        'User B submission created',

        $userBRecord !== null
    );

    check(
        'User B submission assigned correct owner',

        (int) ($userBRecord['user_id'] ?? 0)
            === $userB['id']
    );

    check(
        'User B has exactly one submission',

        countUserSubmissions(
            $pdo,
            $userB['id']
        ) === 1
    );

    check(
        'User A retains three submissions',

        countUserSubmissions(
            $pdo,
            $userA['id']
        ) === 3
    );

    /*
    |--------------------------------------------------------------------------
    | 16. Verify final database state before cleanup
    |--------------------------------------------------------------------------
    */

    echo "\nDATABASE STATE VERIFICATION\n";

    $counts = getTableCounts(
        $pdo,
        $tables
    );

    check(
        'Exactly four valid submissions created',

        $counts['recipe_submissions']
            === $baseline['recipe_submissions'] + 4
    );

    check(
        'Exactly two temporary users created',

        $counts['users']
            === $baseline['users'] + 2
    );

    foreach (
        [
            'recipes',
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

    echo json_encode(
        $counts,
        JSON_PRETTY_PRINT |
        JSON_THROW_ON_ERROR
    ) . PHP_EOL;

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
    | 17. Cleanup temporary test records
    |--------------------------------------------------------------------------
    */

    echo "\nTEMPORARY DATA CLEANUP\n";

    try {

        if (session_status() === PHP_SESSION_ACTIVE) {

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

                check(
                    "User {$user['id']} submissions removed",

                    countUserSubmissions(
                        $pdo,
                        $user['id']
                    ) === 0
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

echo "CREATE SUBMISSION TEST RESULTS\n";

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
