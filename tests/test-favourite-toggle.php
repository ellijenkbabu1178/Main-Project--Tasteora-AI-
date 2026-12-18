<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI access only.');
}

require_once __DIR__ .
    '/../backend/models/Favourite.php';

require_once __DIR__ .
    '/../backend/models/User.php';

$passed = 0;
$failed = 0;

$temporaryUsers = [];

$userModel = null;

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

// ==========================================
// FIND UNUSED ID
// ==========================================

function findUnusedId(
    callable $exists
): int {

    $id = 2147483647;

    while ($id > 0) {

        if (!$exists($id)) {
            return $id;
        }

        $id--;
    }

    throw new RuntimeException(
        'No unused ID available.'
    );
}

echo PHP_EOL;
echo "==========================================" . PHP_EOL;
echo "    TASTEORA AI FAVOURITE TOGGLE TEST     " . PHP_EOL;
echo "==========================================" . PHP_EOL;

try {

    $pdo = getDatabaseConnection();

    $favourite = new Favourite();

    $userModel = new User();

    $initialUsers = $userModel->countUsers();

    $initialFavourites = (int) $pdo->query("
        SELECT COUNT(*) FROM favourites
    ")->fetchColumn();

    $initialRecipes = (int) $pdo->query("
        SELECT COUNT(*) FROM recipes
    ")->fetchColumn();

    // ======================================
    // PHASE 1 - TEST DATA
    // ======================================

    echo PHP_EOL;
    echo "===== TEST DATA =====" . PHP_EOL;

    $recipeIds = $pdo->query("
        SELECT id
        FROM recipes
        ORDER BY id
        LIMIT 2
    ")->fetchAll(PDO::FETCH_COLUMN);

    if (count($recipeIds) < 2) {
        throw new RuntimeException(
            'At least two recipes are required.'
        );
    }

    $recipeOne = (int) $recipeIds[0];
    $recipeTwo = (int) $recipeIds[1];

    $password = bin2hex(random_bytes(24));

    $userOne = $userModel->create([
        'name' => 'Favourite Toggle User One',
        'email' => 'favourite-toggle-one-' .
            bin2hex(random_bytes(8)) .
            '@example.com',
        'password' => $password,
        'confirm_password' => $password
    ]);

    $temporaryUsers[] = $userOne;

    $userTwo = $userModel->create([
        'name' => 'Favourite Toggle User Two',
        'email' => 'favourite-toggle-two-' .
            bin2hex(random_bytes(8)) .
            '@example.com',
        'password' => $password,
        'confirm_password' => $password
    ]);

    $temporaryUsers[] = $userTwo;

    checkTest(
        $userOne !== $userTwo,
        'Separate test users created'
    );

    checkTest(
        $recipeOne !== $recipeTwo,
        'Two different recipes selected'
    );

    checkTest(
        $favourite->countByUser($userOne) === 0,
        'First user starts with no favourites'
    );

    // ======================================
    // PHASE 2 - TOGGLE ON
    // ======================================

    echo PHP_EOL;
    echo "===== TOGGLE ON =====" . PHP_EOL;

    $added = $favourite->toggle(
        $userOne,
        $recipeOne
    );

    checkTest(
        $added['action'] === 'added',
        'Toggle returns added action'
    );

    checkTest(
        $added['is_favourite'] === true,
        'Favourite state is true'
    );

    checkTest(
        is_int($added['favourite_id']) &&
        $added['favourite_id'] > 0,
        'Valid favourite ID returned'
    );

    checkTest(
        $added['recipe_id'] === $recipeOne,
        'Correct recipe ID returned'
    );

    checkTest(
        $added['total_favourites'] === 1,
        'Favourite count increased to one'
    );

    checkTest(
        $favourite->exists($userOne, $recipeOne),
        'Favourite exists in database'
    );

    checkTest(
        $added['message'] ===
            'Recipe added to favourites.',
        'Correct addition message returned'
    );

    // ======================================
    // PHASE 3 - TOGGLE OFF
    // ======================================

    echo PHP_EOL;
    echo "===== TOGGLE OFF =====" . PHP_EOL;

    $removed = $favourite->toggle(
        $userOne,
        $recipeOne
    );

    checkTest(
        $removed['action'] === 'removed',
        'Toggle returns removed action'
    );

    checkTest(
        $removed['is_favourite'] === false,
        'Favourite state is false'
    );

    checkTest(
        $removed['favourite_id'] === null,
        'Removed favourite ID is null'
    );

    checkTest(
        $removed['recipe_id'] === $recipeOne,
        'Correct removed recipe ID returned'
    );

    checkTest(
        $removed['total_favourites'] === 0,
        'Favourite count decreased to zero'
    );

    checkTest(
        !$favourite->exists($userOne, $recipeOne),
        'Favourite removed from database'
    );

    checkTest(
        $favourite->getById(
            $added['favourite_id']
        ) === null,
        'Original favourite record removed'
    );

    checkTest(
        $removed['message'] ===
            'Recipe removed from favourites.',
        'Correct removal message returned'
    );

    // ======================================
    // PHASE 4 - REPEATED TOGGLES
    // ======================================

    echo PHP_EOL;
    echo "===== REPEATED TOGGLES =====" . PHP_EOL;

    for ($i = 1; $i <= 6; $i++) {

        $result = $favourite->toggle(
            $userOne,
            $recipeOne
        );

        $expectedState = $i % 2 !== 0;

        checkTest(
            $result['is_favourite']
                === $expectedState &&
            $favourite->exists(
                $userOne,
                $recipeOne
            ) === $expectedState,

            'Toggle number ' . $i .
                ' returns correct state'
        );
    }

    checkTest(
        $favourite->countByUser($userOne) === 0,
        'Six toggles restore original empty state'
    );

    // ======================================
    // PHASE 5 - MULTIPLE USERS AND RECIPES
    // ======================================

    echo PHP_EOL;
    echo "===== COLLECTION ISOLATION =====" . PHP_EOL;

    $favourite->toggle($userOne, $recipeOne);

    $favourite->toggle($userOne, $recipeTwo);

    $favourite->toggle($userTwo, $recipeOne);

    checkTest(
        $favourite->countByUser($userOne) === 2,
        'First user has two favourites'
    );

    checkTest(
        $favourite->countByUser($userTwo) === 1,
        'Second user has one favourite'
    );

    $result = $favourite->toggle(
        $userOne,
        $recipeOne
    );

    checkTest(
        $result['total_favourites'] === 1,
        'Only selected favourite removed'
    );

    checkTest(
        $favourite->exists($userOne, $recipeTwo),
        'Other recipe remains saved'
    );

    checkTest(
        $favourite->exists($userTwo, $recipeOne),
        'Other user favourite remains unchanged'
    );

    checkTest(
        !$favourite->exists($userTwo, $recipeTwo),
        'Collections remain separate'
    );

    // ======================================
    // PHASE 6 - INPUT VALIDATION
    // ======================================

    echo PHP_EOL;
    echo "===== INPUT VALIDATION =====" . PHP_EOL;

    expectRejected(
        fn() => $favourite->toggle(
            0,
            $recipeOne
        ),
        'Zero user ID rejected'
    );

    expectRejected(
        fn() => $favourite->toggle(
            $userOne,
            -1
        ),
        'Negative recipe ID rejected'
    );

    expectRejected(
        fn() => $favourite->toggle(
            [],
            $recipeOne
        ),
        'Malformed user ID rejected'
    );

    expectRejected(
        fn() => $favourite->toggle(
            $userOne,
            true
        ),
        'Boolean recipe ID rejected'
    );

    expectRejected(
        fn() => $favourite->toggle(
            $userOne,
            '1 OR 1=1'
        ),
        'SQL-like recipe ID rejected'
    );

    expectRejected(
        fn() => $favourite->toggle(
            $userOne,
            2147483648
        ),
        'Oversized recipe ID rejected'
    );

    // ======================================
    // PHASE 7 - TRANSACTION ERROR HANDLING
    // ======================================

    echo PHP_EOL;
    echo "===== TRANSACTION ERROR HANDLING =====" . PHP_EOL;

    $unusedUserId = findUnusedId(
        fn($id) => $favourite->userExists($id)
    );

    $unusedRecipeId = findUnusedId(
        fn($id) => $favourite->recipeExists($id)
    );

    $beforeCount =
        $favourite->countByUser($userOne);

    expectRejected(
        fn() => $favourite->toggle(
            $unusedUserId,
            $recipeOne
        ),
        'Nonexistent user rejected'
    );

    expectRejected(
        fn() => $favourite->toggle(
            $userOne,
            $unusedRecipeId
        ),
        'Nonexistent recipe rejected'
    );

    checkTest(
        $favourite->countByUser($userOne)
            === $beforeCount,
        'Failed transactions preserve favourite count'
    );

    checkTest(
        $favourite->exists($userOne, $recipeTwo),
        'Existing favourite preserved after error'
    );

    checkTest(
        $favourite->exists($userTwo, $recipeOne),
        'Other user favourite preserved after error'
    );

    $result = $favourite->toggle(
        (string) $userOne,
        (string) $recipeOne
    );

    checkTest(
        $result['is_favourite'] === true,
        'Numeric string IDs accepted after error'
    );

    checkTest(
        $result['total_favourites'] === 2,
        'Model remains operational after rollback'
    );

    // ======================================
    // PHASE 8 - DATABASE VERIFICATION
    // ======================================

    echo PHP_EOL;
    echo "===== DATABASE VERIFICATION =====" . PHP_EOL;

    $statement = $pdo->prepare("
        SELECT
            user_id,
            recipe_id,
            COUNT(*) AS duplicate_count
        FROM favourites
        WHERE user_id IN (:user_one, :user_two)
        GROUP BY user_id, recipe_id
        HAVING COUNT(*) > 1
    ");

    $statement->execute([
        'user_one' => $userOne,
        'user_two' => $userTwo
    ]);

    checkTest(
        $statement->fetchAll() === [],
        'No duplicate favourites exist'
    );

    checkTest(
        $favourite->recipeExists($recipeOne),
        'First original recipe preserved'
    );

    checkTest(
        $favourite->recipeExists($recipeTwo),
        'Second original recipe preserved'
    );

    checkTest(
        $favourite->countByUser($userOne) === 2,
        'First user final count is correct'
    );

    checkTest(
        $favourite->countByUser($userTwo) === 1,
        'Second user final count is correct'
    );

    echo PHP_EOL;
    echo "===== SAMPLE TOGGLE RESPONSE =====" . PHP_EOL;

    echo json_encode(
        $result,
        JSON_PRETTY_PRINT |
        JSON_UNESCAPED_UNICODE |
        JSON_THROW_ON_ERROR
    );

    echo PHP_EOL;

} catch (Throwable $e) {

    $failed++;

    echo '[ERROR] ' .
        $e->getMessage() . PHP_EOL;

} finally {

    // ======================================
    // PHASE 9 - CLEANUP
    // ======================================

    echo PHP_EOL;
    echo "===== CLEANUP =====" . PHP_EOL;

    if ($userModel !== null) {

        foreach ($temporaryUsers as $userId) {

            try {

                $userModel->delete($userId);

                checkTest(
                    $userModel->getById($userId)
                        === null,
                    'Temporary user removed'
                );

                checkTest(
                    $favourite->countByUser($userId)
                        === 0,
                    'Temporary favourites removed'
                );

            } catch (Throwable $e) {

                $failed++;

                echo '[CLEANUP ERROR] ' .
                    $e->getMessage() . PHP_EOL;
            }
        }

        try {

            if (isset($initialUsers)) {

                checkTest(
                    $userModel->countUsers()
                        === $initialUsers,
                    'Original user count preserved'
                );
            }

            if (isset($initialFavourites)) {

                $finalFavourites = (int) $pdo->query("
                    SELECT COUNT(*) FROM favourites
                ")->fetchColumn();

                checkTest(
                    $finalFavourites
                        === $initialFavourites,
                    'Original favourite count preserved'
                );
            }

            if (isset($initialRecipes)) {

                $finalRecipes = (int) $pdo->query("
                    SELECT COUNT(*) FROM recipes
                ")->fetchColumn();

                checkTest(
                    $finalRecipes === $initialRecipes,
                    'Original recipe count preserved'
                );
            }

        } catch (Throwable $e) {

            $failed++;

            echo '[VERIFICATION ERROR] ' .
                $e->getMessage() . PHP_EOL;
        }
    }
}

// ==========================================
// TEST SUMMARY
// ==========================================

echo PHP_EOL;
echo "==========================================" . PHP_EOL;
echo "              TEST SUMMARY               " . PHP_EOL;
echo "==========================================" . PHP_EOL;

echo "Total tests: " .
    ($passed + $failed) . PHP_EOL;

echo "Passed: " . $passed . PHP_EOL;

echo "Failed: " . $failed . PHP_EOL;

$expectedTests = array_sum([
    3,  // Test data
    7,  // Toggle on
    8,  // Toggle off
    7,  // Repeated toggles
    6,  // Collection isolation
    6,  // Input validation
    7,  // Transaction error handling
    5,  // Database verification
    7   // Cleanup
]);

if ($failed === 0 && $passed === $expectedTests) {

    echo PHP_EOL;
    echo "ALL FAVOURITE TOGGLE TESTS PASSED!" .
        PHP_EOL;

    exit(0);
}

echo PHP_EOL;
echo "FAVOURITE TOGGLE TESTS FAILED OR INCOMPLETE." .
    PHP_EOL;

exit(1);