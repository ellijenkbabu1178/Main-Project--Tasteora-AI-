<?php

require_once __DIR__ . '/../backend/models/RatingReview.php';

$passed = 0;
$failed = 0;

function checkTest(bool $condition, string $message): void
{
    global $passed, $failed;

    if ($condition) {
        $passed++;
        echo "[PASS] $message" . PHP_EOL;
    } else {
        $failed++;
        echo "[FAIL] $message" . PHP_EOL;
    }
}

function expectRejected(callable $operation, string $message): void
{
    try {
        $operation();
        checkTest(false, $message);
    } catch (InvalidArgumentException $e) {
        checkTest(true, $message);
    }
}

try {
    $pdo = getDatabaseConnection();
    $model = new RatingReview();

    $userId = (int) $pdo->query(
        "SELECT id FROM users ORDER BY id LIMIT 1"
    )->fetchColumn();

    $recipeId = (int) $pdo->query(
        "SELECT id FROM recipes ORDER BY id LIMIT 1"
    )->fetchColumn();

    checkTest($pdo instanceof PDO, 'Database connected');
    checkTest($model instanceof RatingReview, 'Model initialised');
    checkTest($userId > 0, 'Existing user available');
    checkTest($recipeId > 0, 'Existing recipe available');

    if ($userId < 1 || $recipeId < 1) {
        throw new RuntimeException('Test data unavailable.');
    }

    $missing = [];

    foreach (['users', 'recipes', 'ratings_reviews'] as $table) {
        $stmt = $pdo->prepare("SELECT id FROM `$table` WHERE id = ?");
        for ($id = 2147483647; $id > 0; $id--) {
            $stmt->execute([$id]);
            if ($stmt->fetchColumn() === false) {
                $missing[$table] = $id;
                break;
            }
        }
    }

    $missingUser = $missing['users'];
    $missingRecipe = $missing['recipes'];
    $missingRating = $missing['ratings_reviews'];

    $columns = array_column(
        $pdo->query("SHOW COLUMNS FROM ratings_reviews")->fetchAll(),
        'Field'
    );

    foreach ([
        'id', 'user_id', 'recipe_id', 'rating',
        'review', 'created_at', 'updated_at'
    ] as $column) {
        checkTest(
            in_array($column, $columns, true),
            "Column exists: $column"
        );
    }

    checkTest($model->userExists($userId), 'Existing user found');
    checkTest($model->userExists((string)$userId), 'String user ID accepted');
    checkTest(!$model->userExists($missingUser), 'Missing user detected');

    checkTest($model->recipeExists($recipeId), 'Existing recipe found');
    checkTest($model->recipeExists((string)$recipeId), 'String recipe ID accepted');
    checkTest(!$model->recipeExists($missingRecipe), 'Missing recipe detected');

    checkTest($model->getById($missingRating) === null, 'Missing rating returns NULL');

    checkTest(
        $model->getByUserAndRecipe($missingUser, $recipeId) === null,
        'Missing user pair returns NULL'
    );

    checkTest(
        $model->getByUserAndRecipe($userId, $missingRecipe) === null,
        'Missing recipe pair returns NULL'
    );

    checkTest(
        !$model->exists($missingUser, $recipeId),
        'Missing user rating does not exist'
    );

    checkTest(
        !$model->exists($userId, $missingRecipe),
        'Missing recipe rating does not exist'
    );

    $total = (int)$pdo->query(
        "SELECT COUNT(*) FROM ratings_reviews"
    )->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM ratings_reviews WHERE user_id = ?"
    );
    $stmt->execute([$userId]);
    $userCount = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM ratings_reviews WHERE recipe_id = ?"
    );
    $stmt->execute([$recipeId]);
    $recipeCount = (int)$stmt->fetchColumn();

    checkTest($model->countAll() === $total, 'Global count correct');
    checkTest($model->countByUser($userId) === $userCount, 'User count correct');
    checkTest($model->countByRecipe($recipeId) === $recipeCount, 'Recipe count correct');
    checkTest($model->countByUser($missingUser) === 0, 'Missing user count zero');
    checkTest($model->countByRecipe($missingRecipe) === 0, 'Missing recipe count zero');
    checkTest($model->countByUser((string)$userId) === $userCount, 'String user count correct');
    checkTest($model->countByRecipe((string)$recipeId) === $recipeCount, 'String recipe count correct');

    expectRejected(fn() => $model->userExists(0), 'Zero user ID rejected');
    expectRejected(fn() => $model->userExists(-1), 'Negative user ID rejected');
    expectRejected(fn() => $model->recipeExists(true), 'Boolean recipe ID rejected');
    expectRejected(fn() => $model->recipeExists(null), 'NULL recipe ID rejected');
    expectRejected(fn() => $model->getById(0), 'Zero rating ID rejected');
    expectRejected(fn() => $model->getById('1 OR 1=1'), 'SQL-like ID rejected');
    expectRejected(fn() => $model->getByUserAndRecipe(0, $recipeId), 'Invalid user pair rejected');
    expectRejected(fn() => $model->exists($userId, -1), 'Invalid recipe pair rejected');
    expectRejected(fn() => $model->countByUser([]), 'Array ID rejected');
    expectRejected(fn() => $model->countByRecipe(1.5), 'Decimal ID rejected');

    checkTest($model->countAll() === $total, 'Original database count preserved');

} catch (Throwable $e) {
    $failed++;
    echo '[ERROR] ' . $e->getMessage() . PHP_EOL;
}

echo PHP_EOL;
echo "==========================================" . PHP_EOL;
echo "              TEST SUMMARY" . PHP_EOL;
echo "==========================================" . PHP_EOL;
echo "Total tests: " . ($passed + $failed) . PHP_EOL;
echo "Passed: $passed" . PHP_EOL;
echo "Failed: $failed" . PHP_EOL;

$success = $failed === 0 && $passed === 40;

echo $success
    ? "ALL RATING REVIEW MODEL TESTS PASSED!"
    : "RATING REVIEW MODEL TESTS FAILED.";

echo PHP_EOL;

exit($success ? 0 : 1);
