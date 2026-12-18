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

echo PHP_EOL;
echo "==========================================" . PHP_EOL;
echo "    TASTEORA AI FAVOURITE REMOVE TEST     " . PHP_EOL;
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
        'name' => 'Favourite Remove User One',
        'email' => 'favourite-remove-one-' .
            bin2hex(random_bytes(8)) .
            '@example.com',
        'password' => $password,
        'confirm_password' => $password
    ]);

    $temporaryUsers[] = $userOne;

    $userTwo = $userModel->create([
        'name' => 'Favourite Remove User Two',
        'email' => 'favourite-remove-two-' .
            bin2hex(random_bytes(8)) .
            '@example.com',
        'password' => $password,
        'confirm_password' => $password
    ]);

    $temporaryUsers[] = $userTwo;

    checkTest(
        $userOne !== $userTwo,
        'Separate temporary users created'
    );

    $firstId = $favourite->create([
        'user_id' => $userOne,
        'recipe_id' => $recipeOne
    ]);

    $secondId = $favourite->create([
        'user_id' => $userOne,
        'recipe_id' => $recipeTwo
    ]);

    $thirdId = $favourite->create([
        'user_id' => $userTwo,
        'recipe_id' => $recipeOne
    ]);

    checkTest(
        $firstId > 0 &&
        $secondId > 0 &&
        $thirdId > 0,
        'Three favourite records created'
    );

    checkTest(
        $favourite->countByUser($userOne) === 2,
        'First user has two favourites'
    );

    checkTest(
        $favourite->countByUser($userTwo) === 1,
        'Second user has one favourite'
    );

    // ======================================
    // PHASE 2 - REMOVE BY USER AND RECIPE
    // ======================================

    echo PHP_EOL;
    echo "===== REMOVE FAVOURITE =====" . PHP_EOL;

    checkTest(
        $favourite->delete(
            $userOne,
            $recipeOne
        ) === true,
        'Favourite successfully removed'
    );

    checkTest(
        !$favourite->exists(
            $userOne,
            $recipeOne
        ),
        'Removed favourite no longer exists'
    );

    checkTest(
        $favourite->getById($firstId) === null,
        'Deleted favourite record returns null'
    );

    checkTest(
        $favourite->countByUser($userOne) === 1,
        'Favourite count decreased'
    );

    checkTest(
        $favourite->delete(
            $userOne,
            $recipeOne
        ) === false,
        'Repeated deletion returns false'
    );

    // ======================================
    // PHASE 3 - COLLECTION ISOLATION
    // ======================================

    echo PHP_EOL;
    echo "===== COLLECTION ISOLATION =====" . PHP_EOL;

    checkTest(
        $favourite->exists(
            $userTwo,
            $recipeOne
        ),
        'Other user favourite remains unchanged'
    );

    checkTest(
        $favourite->exists(
            $userOne,
            $recipeTwo
        ),
        'Other saved recipe remains unchanged'
    );

    checkTest(
        $favourite->deleteById(
            $userOne,
            $thirdId
        ) === false,
        'Mismatched owner cannot delete favourite ID'
    );

    checkTest(
        $favourite->getById($thirdId) !== null,
        'Other user record remains present'
    );

    checkTest(
        $favourite->delete(
            $userTwo,
            $recipeTwo
        ) === false,
        'Unsaved user and recipe pair returns false'
    );

    // ======================================
    // PHASE 4 - DELETE BY FAVOURITE ID
    // ======================================

    echo PHP_EOL;
    echo "===== DELETE BY FAVOURITE ID =====" . PHP_EOL;

    checkTest(
        $favourite->deleteById(
            $userOne,
            $secondId
        ) === true,
        'Favourite deleted using ID and owner'
    );

    checkTest(
        $favourite->getById($secondId) === null,
        'Second favourite no longer exists'
    );

    checkTest(
        $favourite->countByUser($userOne) === 0,
        'First user collection is empty'
    );

    checkTest(
        $favourite->deleteById(
            $userOne,
            $secondId
        ) === false,
        'Repeated ID deletion returns false'
    );

    checkTest(
        $favourite->getByUserId($userOne) === [],
        'Empty collection returned correctly'
    );

    // ======================================
    // PHASE 5 - RE-ADD AND STRING IDs
    // ======================================

    echo PHP_EOL;
    echo "===== RE-ADD FAVOURITE =====" . PHP_EOL;

    $newId = $favourite->create([
        'user_id' => $userOne,
        'recipe_id' => $recipeOne
    ]);

    checkTest(
        $newId > 0 && $newId !== $firstId,
        'Previously removed recipe can be saved again'
    );

    checkTest(
        $favourite->exists(
            $userOne,
            $recipeOne
        ),
        'Re-added favourite exists'
    );

    checkTest(
        $favourite->delete(
            (string) $userOne,
            (string) $recipeOne
        ) === true,
        'Numeric string IDs accepted for deletion'
    );

    checkTest(
        $favourite->deleteById(
            (string) $userTwo,
            (string) $thirdId
        ) === true,
        'Numeric string favourite ID accepted'
    );

    // ======================================
    // PHASE 6 - INPUT VALIDATION
    // ======================================

    echo PHP_EOL;
    echo "===== INPUT VALIDATION =====" . PHP_EOL;

    expectRejected(
        fn() => $favourite->delete(
            0,
            $recipeOne
        ),
        'Zero user ID rejected'
    );

    expectRejected(
        fn() => $favourite->delete(
            $userOne,
            -1
        ),
        'Negative recipe ID rejected'
    );

    expectRejected(
        fn() => $favourite->delete(
            [],
            $recipeOne
        ),
        'Malformed user ID rejected'
    );

    expectRejected(
        fn() => $favourite->delete(
            $userOne,
            true
        ),
        'Boolean recipe ID rejected'
    );

    expectRejected(
        fn() => $favourite->delete(
            $userOne,
            '1 OR 1=1'
        ),
        'SQL-like recipe ID rejected'
    );

    expectRejected(
        fn() => $favourite->deleteById(
            0,
            $firstId
        ),
        'Invalid owner ID rejected'
    );

    expectRejected(
        fn() => $favourite->deleteById(
            $userOne,
            null
        ),
        'Null favourite ID rejected'
    );

    expectRejected(
        fn() => $favourite->deleteById(
            $userOne,
            2147483648
        ),
        'Oversized favourite ID rejected'
    );

    // ======================================
    // PHASE 7 - DATABASE VERIFICATION
    // ======================================

    echo PHP_EOL;
    echo "===== DATABASE VERIFICATION =====" . PHP_EOL;

    checkTest(
        $favourite->recipeExists($recipeOne),
        'Original first recipe remains available'
    );

    checkTest(
        $favourite->recipeExists($recipeTwo),
        'Original second recipe remains available'
    );

    checkTest(
        $favourite->userExists($userOne),
        'First user account remains available'
    );

    checkTest(
        $favourite->userExists($userTwo),
        'Second user account remains available'
    );

    checkTest(
        $favourite->countByUser($userOne) === 0 &&
        $favourite->countByUser($userTwo) === 0,
        'Both test collections are empty'
    );

    $currentFavourites = (int) $pdo->query("
        SELECT COUNT(*) FROM favourites
    ")->fetchColumn();

    checkTest(
        $currentFavourites === $initialFavourites,
        'Original favourite count preserved'
    );

} catch (Throwable $e) {

    $failed++;

    echo '[ERROR] ' .
        $e->getMessage() . PHP_EOL;

} finally {

    // ======================================
    // PHASE 8 - CLEANUP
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
                    'No temporary favourites remain'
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
                    $finalFavourites === $initialFavourites,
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
    4,  // Test data
    5,  // Remove favourite
    5,  // Collection isolation
    5,  // Delete by favourite ID
    4,  // Re-add and string IDs
    8,  // Input validation
    6,  // Database verification
    7   // Cleanup
]);

if ($failed === 0 && $passed === $expectedTests) {

    echo PHP_EOL;

    echo "ALL FAVOURITE REMOVE TESTS PASSED!" .
        PHP_EOL;

    exit(0);
}

echo PHP_EOL;

echo "FAVOURITE REMOVE TESTS FAILED OR INCOMPLETE." .
    PHP_EOL;

exit(1);