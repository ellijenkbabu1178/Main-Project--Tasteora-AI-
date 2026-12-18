<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../backend/models/RecipeSubmission.php';

$passed = 0;
$failed = 0;

function checkTest(
    bool $condition,
    string $message
): void {

    global $passed, $failed;

    if ($condition) {
        $passed++;
        echo "[PASS] $message" . PHP_EOL;
    } else {
        $failed++;
        echo "[FAIL] $message" . PHP_EOL;
    }
}

function expectRejected(
    callable $operation,
    string $message,
    string $exceptionClass = InvalidArgumentException::class
): void {

    try {

        $operation();

        checkTest(false, $message);

    } catch (Throwable $e) {

        checkTest(
            $e instanceof $exceptionClass,
            $message
        );
    }
}

function findMissingId(
    PDO $pdo,
    string $table
): int {

    if (!in_array(
        $table,
        ['users', 'recipe_submissions'],
        true
    )) {
        throw new InvalidArgumentException(
            'Invalid table.'
        );
    }

    $stmt = $pdo->prepare(
        "SELECT id FROM `$table` WHERE id = ?"
    );

    for ($id = 2147483647; $id > 0; $id--) {

        $stmt->execute([$id]);

        if ($stmt->fetchColumn() === false) {
            return $id;
        }
    }

    throw new RuntimeException(
        'No missing ID available.'
    );
}

echo "==========================================" . PHP_EOL;
echo " TASTEORA AI RECIPE SUBMISSION MODEL TEST" . PHP_EOL;
echo "==========================================" . PHP_EOL;

try {

    $pdo = getDatabaseConnection();

    $model = new RecipeSubmission();

    $userId = (int) $pdo->query(
        "SELECT id FROM users ORDER BY id LIMIT 1"
    )->fetchColumn();

    $missingUser = findMissingId(
        $pdo,
        'users'
    );

    $missingSubmission = findMissingId(
        $pdo,
        'recipe_submissions'
    );

    $originalCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM recipe_submissions"
    )->fetchColumn();

    echo PHP_EOL . "===== TEST ENVIRONMENT =====" . PHP_EOL;

    checkTest(
        $pdo instanceof PDO,
        'Database connection established'
    );

    checkTest(
        $model instanceof RecipeSubmission,
        'Submission model initialised'
    );

    checkTest(
        $userId > 0,
        'Existing user available'
    );

    if ($userId < 1) {
        throw new RuntimeException(
            'An existing user is required.'
        );
    }

    echo PHP_EOL . "===== DATABASE STRUCTURE =====" . PHP_EOL;

    $columns = array_column(
        $pdo->query(
            "SHOW COLUMNS FROM recipe_submissions"
        )->fetchAll(),
        'Field'
    );

    foreach ([
        'id',
        'user_id',
        'title',
        'description',
        'ingredients',
        'instructions',
        'prep_time',
        'cooking_time',
        'servings',
        'difficulty',
        'region',
        'category',
        'dietary_type',
        'image',
        'status',
        'reviewed_by',
        'reviewed_at',
        'rejection_reason',
        'published_recipe_id',
        'submitted_at'
    ] as $column) {

        checkTest(
            in_array($column, $columns, true),
            "Column exists: $column"
        );
    }

    echo PHP_EOL . "===== USER EXISTENCE =====" . PHP_EOL;

    checkTest(
        $model->userExists($userId),
        'Existing user found'
    );

    checkTest(
        $model->userExists((string) $userId),
        'Numeric string user ID accepted'
    );

    checkTest(
        !$model->userExists($missingUser),
        'Nonexistent user detected'
    );

    echo PHP_EOL . "===== SUBMISSION LOOKUP =====" . PHP_EOL;

    checkTest(
        !$model->submissionExists($missingSubmission),
        'Nonexistent submission detected'
    );

    checkTest(
        $model->getById($missingSubmission) === null,
        'Missing submission returns NULL'
    );

    checkTest(
        $model->getByIdAndUser(
            $missingSubmission,
            $userId
        ) === null,
        'Missing owned submission returns NULL'
    );

    checkTest(
        !$model->isPending($missingSubmission),
        'Missing submission is not pending'
    );

    echo PHP_EOL . "===== SUBMISSION COUNTS =====" . PHP_EOL;

    checkTest(
        $model->countAll() === $originalCount,
        'Global submission count correct'
    );

    $stmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM recipe_submissions
         WHERE user_id = ?"
    );

    $stmt->execute([$userId]);

    $expectedUserCount = (int) $stmt->fetchColumn();

    checkTest(
        $model->countByUser($userId) ===
            $expectedUserCount,
        'User submission count correct'
    );

    checkTest(
        $model->countByUser($missingUser) === 0,
        'Missing user submission count is zero'
    );

    foreach ([
        'Pending',
        'Approved',
        'Rejected'
    ] as $status) {

        $stmt = $pdo->prepare(
            "SELECT COUNT(*)
             FROM recipe_submissions
             WHERE status = ?"
        );

        $stmt->execute([$status]);

        $expected = (int) $stmt->fetchColumn();

        checkTest(
            $model->countByStatus($status) === $expected,
            "$status count correct"
        );
    }

    echo PHP_EOL . "===== INGREDIENT JSON =====" . PHP_EOL;

    $ingredients = [
        [
            'name' => 'Rice Flour',
            'quantity' => '2',
            'unit' => 'cups'
        ],
        [
            'name' => 'Coconut',
            'quantity' => '1/2',
            'unit' => 'cup'
        ],
        [
            'name' => 'Water',
            'quantity' => 'As needed',
            'unit' => null
        ]
    ];

    $json = $model->encodeIngredients($ingredients);

    checkTest(
        is_string($json) && $json !== '',
        'Ingredients encoded successfully'
    );

    checkTest(
        json_validate($json),
        'Encoded ingredients contain valid JSON'
    );

    $decoded = $model->decodeIngredients($json);

    checkTest(
        $decoded === $ingredients,
        'Ingredient round-trip successful'
    );

    checkTest(
        count($decoded) === 3,
        'Ingredient count preserved'
    );

    checkTest(
        $decoded[2]['unit'] === null,
        'NULL ingredient unit preserved'
    );

    $malayalam = [
        [
            'name' => 'തേങ്ങ',
            'quantity' => '1/2',
            'unit' => 'cup'
        ]
    ];

    $malayalamJson =
        $model->encodeIngredients($malayalam);

    checkTest(
        str_contains($malayalamJson, 'തേങ്ങ'),
        'Malayalam stored without Unicode escaping'
    );

    checkTest(
        $model->decodeIngredients($malayalamJson)
            === $malayalam,
        'Malayalam ingredient round-trip successful'
    );

    echo PHP_EOL . "===== INVALID INPUTS =====" . PHP_EOL;

    expectRejected(
        fn() => $model->userExists(0),
        'Zero user ID rejected'
    );

    expectRejected(
        fn() => $model->userExists(true),
        'Boolean user ID rejected'
    );

    expectRejected(
        fn() => $model->submissionExists(-1),
        'Negative submission ID rejected'
    );

    expectRejected(
        fn() => $model->getById('1 OR 1=1'),
        'SQL-like submission ID rejected'
    );

    expectRejected(
        fn() => $model->getByIdAndUser(
            $missingSubmission,
            0
        ),
        'Invalid ownership ID rejected'
    );

    expectRejected(
        fn() => $model->countByUser([]),
        'Array user ID rejected'
    );

    expectRejected(
        fn() => $model->countByStatus('Published'),
        'Invalid submission status rejected'
    );

    expectRejected(
        fn() => $model->encodeIngredients([]),
        'Empty ingredient list rejected'
    );

    expectRejected(
        fn() => $model->encodeIngredients('Coconut'),
        'Invalid ingredient type rejected'
    );

    expectRejected(
        fn() => $model->decodeIngredients('{invalid'),
        'Malformed stored JSON rejected',
        RuntimeException::class
    );

    expectRejected(
        fn() => $model->decodeIngredients('[]'),
        'Empty stored ingredient list rejected',
        RuntimeException::class
    );

    expectRejected(
        fn() => $model->decodeIngredients('null'),
        'Invalid stored ingredient structure rejected',
        RuntimeException::class
    );

    echo PHP_EOL . "===== DATABASE INTEGRITY =====" . PHP_EOL;

    checkTest(
        $model->countAll() === $originalCount,
        'Original database count preserved'
    );

    echo PHP_EOL . "Example encoded ingredients:" . PHP_EOL;

    echo json_encode(
        $decoded,
        JSON_PRETTY_PRINT |
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES
    ) . PHP_EOL;

} catch (Throwable $e) {

    $failed++;

    echo '[ERROR] ' .
        $e->getMessage() .
        PHP_EOL;
}

echo PHP_EOL;
echo "==========================================" . PHP_EOL;
echo "              TEST SUMMARY" . PHP_EOL;
echo "==========================================" . PHP_EOL;

echo "Total tests: " .
    ($passed + $failed) .
    PHP_EOL;

echo "Passed: $passed" . PHP_EOL;

echo "Failed: $failed" . PHP_EOL;

$success = $failed === 0 && $passed === 56;

if ($success) {

    echo PHP_EOL;
    echo "ALL SUBMISSION MODEL TESTS PASSED!" . PHP_EOL;

    exit(0);
}

echo "SUBMISSION MODEL TESTS FAILED." . PHP_EOL;

exit(1);
