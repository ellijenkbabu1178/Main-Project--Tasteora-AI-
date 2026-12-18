<?php

if (PHP_SAPI !== 'cli') {

    http_response_code(403);

    exit('CLI access only.');
}

require_once __DIR__ .
    '/../backend/models/Favourite.php';

$passed = 0;
$failed = 0;

// ==========================================
// TEST RESULT FUNCTION
// ==========================================

function checkTest(
    bool $condition,
    string $message
): void {

    global $passed, $failed;

    if ($condition) {

        $passed++;

        echo '[PASS] ' . $message . PHP_EOL;

    } else {

        $failed++;

        echo '[FAIL] ' . $message . PHP_EOL;
    }
}

// ==========================================
// EXPECT VALIDATION ERROR
// ==========================================

function expectRejected(
    callable $operation,
    string $message
): void {

    try {

        $operation();

        checkTest(false, $message);

    } catch (InvalidArgumentException $e) {

        checkTest(true, $message);
    }
}

echo PHP_EOL;

echo "==========================================" . PHP_EOL;
echo "      TASTEORA AI FAVOURITE MODEL          " . PHP_EOL;
echo "==========================================" . PHP_EOL;

try {

    // ======================================
    // PHASE 1 - DATABASE CONNECTION
    // ======================================

    echo PHP_EOL;
    echo "===== DATABASE CONNECTION =====" . PHP_EOL;

    $pdo = getDatabaseConnection();

    $favourite = new Favourite();

    checkTest(
        $pdo instanceof PDO,
        'Database connection established'
    );

    checkTest(
        $favourite instanceof Favourite,
        'Favourite model successfully created'
    );

    // Retrieve existing user and recipe IDs.

    $userId = $pdo->query("
        SELECT id
        FROM users
        ORDER BY id
        LIMIT 1
    ")->fetchColumn();

    $recipeId = $pdo->query("
        SELECT id
        FROM recipes
        ORDER BY id
        LIMIT 1
    ")->fetchColumn();

    if ($userId === false || $recipeId === false) {

        throw new RuntimeException(
            'At least one user and one recipe are required.'
        );
    }

    $userId = (int) $userId;

    $recipeId = (int) $recipeId;

    // ======================================
    // PHASE 2 - USER EXISTENCE
    // ======================================

    echo PHP_EOL;
    echo "===== USER EXISTENCE =====" . PHP_EOL;

    checkTest(
        $favourite->userExists($userId),
        'Existing user correctly identified'
    );

    checkTest(
        $favourite->userExists((string) $userId),
        'Numeric string user ID accepted'
    );

    // ======================================
    // PHASE 3 - RECIPE EXISTENCE
    // ======================================

    echo PHP_EOL;
    echo "===== RECIPE EXISTENCE =====" . PHP_EOL;

    checkTest(
        $favourite->recipeExists($recipeId),
        'Existing recipe correctly identified'
    );

    checkTest(
        $favourite->recipeExists((string) $recipeId),
        'Numeric string recipe ID accepted'
    );

    // ======================================
    // PHASE 4 - FAVOURITE LOOKUP
    // ======================================

    echo PHP_EOL;
    echo "===== FAVOURITE LOOKUP =====" . PHP_EOL;

    $statement = $pdo->prepare("
        SELECT
            id,
            user_id,
            recipe_id,
            created_at
        FROM favourites
        WHERE user_id = :user_id
        AND recipe_id = :recipe_id
        LIMIT 1
    ");

    $statement->execute([
        'user_id' => $userId,
        'recipe_id' => $recipeId
    ]);

    $expected = $statement->fetch();

    $expected = $expected === false
        ? null
        : $expected;

    $result = $favourite->getByUserAndRecipe(
        $userId,
        $recipeId
    );

    checkTest(
        $result === $expected,
        'Favourite lookup matches database record'
    );

    checkTest(
        $favourite->exists($userId, $recipeId)
            === ($expected !== null),
        'Favourite existence correctly determined'
    );

    checkTest(
        $favourite->getByUserAndRecipe(
            (string) $userId,
            (string) $recipeId
        ) === $expected,
        'Numeric string lookup accepted'
    );

    // Find an unused favourite ID.

    $unusedId = 2147483647;

    $statement = $pdo->prepare("
        SELECT 1
        FROM favourites
        WHERE id = :id
        LIMIT 1
    ");

    while ($unusedId > 0) {

        $statement->execute([
            'id' => $unusedId
        ]);

        if ($statement->fetchColumn() === false) {

            break;
        }

        $unusedId--;
    }

    if ($unusedId < 1) {

        throw new RuntimeException(
            'No unused favourite ID available.'
        );
    }

    checkTest(
        $favourite->getById($unusedId) === null,
        'Nonexistent favourite returns null'
    );

    // ======================================
    // PHASE 5 - FAVOURITE COUNT
    // ======================================

    echo PHP_EOL;
    echo "===== FAVOURITE COUNT =====" . PHP_EOL;

    $statement = $pdo->prepare("
        SELECT COUNT(*)
        FROM favourites
        WHERE user_id = :user_id
    ");

    $statement->execute([
        'user_id' => $userId
    ]);

    $expectedCount = (int)
        $statement->fetchColumn();

    checkTest(
        $favourite->countByUser($userId)
            === $expectedCount,
        'Favourite count matches database'
    );

    checkTest(
        is_int($favourite->countByUser($userId)),
        'Favourite count returns an integer'
    );

    checkTest(
        $favourite->countByUser((string) $userId)
            === $expectedCount,
        'Numeric string count lookup accepted'
    );

    // ======================================
    // PHASE 6 - INPUT PROTECTION
    // ======================================

    echo PHP_EOL;
    echo "===== INPUT PROTECTION =====" . PHP_EOL;

    expectRejected(
        fn() => $favourite->userExists(0),
        'Zero user ID rejected'
    );

    expectRejected(
        fn() => $favourite->userExists(-1),
        'Negative user ID rejected'
    );

    expectRejected(
        fn() => $favourite->userExists(true),
        'Boolean user ID rejected'
    );

    expectRejected(
        fn() => $favourite->recipeExists(0),
        'Zero recipe ID rejected'
    );

    expectRejected(
        fn() => $favourite->recipeExists([]),
        'Array recipe ID rejected'
    );

    expectRejected(
        fn() => $favourite->recipeExists('1 OR 1=1'),
        'SQL-like recipe ID rejected'
    );

    expectRejected(
        fn() => $favourite->getById(-1),
        'Invalid favourite ID rejected'
    );

    expectRejected(
        fn() => $favourite->getById(null),
        'Null favourite ID rejected'
    );

    expectRejected(
        fn() => $favourite->getByUserAndRecipe(
            0,
            $recipeId
        ),
        'Invalid user lookup rejected'
    );

    expectRejected(
        fn() => $favourite->getByUserAndRecipe(
            $userId,
            -1
        ),
        'Invalid recipe lookup rejected'
    );

    expectRejected(
        fn() => $favourite->exists(
            [],
            $recipeId
        ),
        'Malformed favourite lookup rejected'
    );

    expectRejected(
        fn() => $favourite->countByUser(0),
        'Invalid favourite count request rejected'
    );

    echo PHP_EOL;

    echo "Existing user ID: " .
        $userId . PHP_EOL;

    echo "Existing recipe ID: " .
        $recipeId . PHP_EOL;

    echo "User favourites: " .
        $expectedCount . PHP_EOL;

} catch (Throwable $e) {

    $failed++;

    echo '[ERROR] ' .
        $e->getMessage() . PHP_EOL;
}

// ==========================================
// DISPLAY TEST SUMMARY
// ==========================================

echo PHP_EOL;

echo "==========================================" . PHP_EOL;
echo "              TEST SUMMARY                " . PHP_EOL;
echo "==========================================" . PHP_EOL;

echo "Total tests: " .
    ($passed + $failed) . PHP_EOL;

echo "Passed: " . $passed . PHP_EOL;

echo "Failed: " . $failed . PHP_EOL;

if ($failed === 0 && $passed === 25) {

    echo PHP_EOL;

    echo "ALL FAVOURITE MODEL TESTS PASSED!" .
        PHP_EOL;

    exit(0);
}

echo PHP_EOL;

echo "FAVOURITE MODEL TESTS FAILED OR INCOMPLETE." .
    PHP_EOL;

exit(1);