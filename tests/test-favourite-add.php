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
// EXPECT REJECTED OPERATION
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
// FIND NONEXISTENT ID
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
echo "      TASTEORA AI ADD FAVOURITE TEST      " . PHP_EOL;
echo "==========================================" . PHP_EOL;

try {

    $pdo = getDatabaseConnection();

    $favourite = new Favourite();

    $userModel = new User();

    $initialUsers = $userModel->countUsers();

    $initialFavourites = (int) $pdo->query("
        SELECT COUNT(*) FROM favourites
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
        'name' => 'Favourite Test User One',
        'email' => 'favourite-test-one-' .
            bin2hex(random_bytes(8)) .
            '@example.com',
        'password' => $password,
        'confirm_password' => $password
    ]);

    $temporaryUsers[] = $userOne;

    $userTwo = $userModel->create([
        'name' => 'Favourite Test User Two',
        'email' => 'favourite-test-two-' .
            bin2hex(random_bytes(8)) .
            '@example.com',
        'password' => $password,
        'confirm_password' => $password
    ]);

    $temporaryUsers[] = $userTwo;

    checkTest(
        $userOne !== $userTwo,
        'Two separate test users created'
    );

    checkTest(
        $recipeOne !== $recipeTwo,
        'Two existing recipes selected'
    );

    checkTest(
        $favourite->countByUser($userOne) === 0,
        'New user starts with no favourites'
    );

    // ======================================
    // PHASE 2 - CREATE FAVOURITE
    // ======================================

    echo PHP_EOL;
    echo "===== CREATE FAVOURITE =====" . PHP_EOL;

    $favouriteId = $favourite->create([
        'user_id' => $userOne,
        'recipe_id' => $recipeOne
    ]);

    checkTest(
        $favouriteId > 0,
        'Favourite successfully created'
    );

    $record = $favourite->getById(
        $favouriteId
    );

    checkTest(
        $record !== null,
        'Created favourite retrieved'
    );

    checkTest(
        (int) ($record['user_id'] ?? 0)
            === $userOne,
        'Correct user ID stored'
    );

    checkTest(
        (int) ($record['recipe_id'] ?? 0)
            === $recipeOne,
        'Correct recipe ID stored'
    );

    checkTest(
        !empty($record['created_at']),
        'Creation timestamp generated'
    );

    checkTest(
        $favourite->exists(
            $userOne,
            $recipeOne
        ),
        'Favourite existence confirmed'
    );

    checkTest(
        $favourite->countByUser($userOne) === 1,
        'User favourite count increased'
    );

    // ======================================
    // PHASE 3 - DUPLICATE PREVENTION
    // ======================================

    echo PHP_EOL;
    echo "===== DUPLICATE PREVENTION =====" . PHP_EOL;

    expectRejected(
        fn() => $favourite->create([
            'user_id' => $userOne,
            'recipe_id' => $recipeOne
        ]),
        'Duplicate favourite rejected'
    );

    expectRejected(
        fn() => $favourite->create([
            'user_id' => (string) $userOne,
            'recipe_id' => (string) $recipeOne
        ]),
        'Numeric string duplicate rejected'
    );

    checkTest(
        $favourite->countByUser($userOne) === 1,
        'Duplicate attempts preserve count'
    );

    // ======================================
    // PHASE 4 - MULTIPLE FAVOURITES
    // ======================================

    echo PHP_EOL;
    echo "===== MULTIPLE FAVOURITES =====" . PHP_EOL;

    $secondFavourite = $favourite->create([
        'user_id' => (string) $userOne,
        'recipe_id' => (string) $recipeTwo
    ]);

    checkTest(
        $secondFavourite > 0 &&
        $secondFavourite !== $favouriteId,
        'Same user can save another recipe'
    );

    checkTest(
        $favourite->countByUser($userOne) === 2,
        'First user has two favourites'
    );

    $thirdFavourite = $favourite->create([
        'user_id' => $userTwo,
        'recipe_id' => $recipeOne
    ]);

    checkTest(
        $thirdFavourite > 0 &&
        $thirdFavourite !== $favouriteId,
        'Different user can save same recipe'
    );

    checkTest(
        $favourite->countByUser($userTwo) === 1,
        'Second user has one favourite'
    );

    checkTest(
        !$favourite->exists(
            $userTwo,
            $recipeTwo
        ),
        'Favourite collections remain separate'
    );

    // ======================================
    // PHASE 5 - INVALID REFERENCES
    // ======================================

    echo PHP_EOL;
    echo "===== INVALID REFERENCES =====" . PHP_EOL;

    $unusedUserId = findUnusedId(
        fn($id) => $favourite->userExists($id)
    );

    $unusedRecipeId = findUnusedId(
        fn($id) => $favourite->recipeExists($id)
    );

    expectRejected(
        fn() => $favourite->create([
            'user_id' => $unusedUserId,
            'recipe_id' => $recipeOne
        ]),
        'Nonexistent user rejected'
    );

    expectRejected(
        fn() => $favourite->create([
            'user_id' => $userOne,
            'recipe_id' => $unusedRecipeId
        ]),
        'Nonexistent recipe rejected'
    );

    // ======================================
    // PHASE 6 - INPUT PROTECTION
    // ======================================

    echo PHP_EOL;
    echo "===== INPUT PROTECTION =====" . PHP_EOL;

    $invalidInputs = [

        [
            'data' => [
                'user_id' => 0,
                'recipe_id' => $recipeOne
            ],
            'message' => 'Zero user ID rejected'
        ],

        [
            'data' => [
                'user_id' => $userOne,
                'recipe_id' => -1
            ],
            'message' => 'Negative recipe ID rejected'
        ],

        [
            'data' => [
                'user_id' => $userOne
            ],
            'message' => 'Missing recipe ID rejected'
        ],

        [
            'data' => [
                'recipe_id' => $recipeOne
            ],
            'message' => 'Missing user ID rejected'
        ],

        [
            'data' => [
                'user_id' => [],
                'recipe_id' => $recipeOne
            ],
            'message' => 'Malformed user ID rejected'
        ],

        [
            'data' => [
                'user_id' => $userOne,
                'recipe_id' => '1 OR 1=1'
            ],
            'message' => 'SQL-like input rejected'
        ],

        [
            'data' => [
                'user_id' => $userOne,
                'recipe_id' => $recipeOne,
                'role' => 'admin'
            ],
            'message' => 'Unexpected field rejected'
        ]
    ];

    foreach ($invalidInputs as $test) {

        expectRejected(
            fn() => $favourite->create(
                $test['data']
            ),
            $test['message']
        );
    }

    // ======================================
    // PHASE 7 - DATABASE CONSTRAINT
    // ======================================

    echo PHP_EOL;
    echo "===== DATABASE CONSTRAINT =====" . PHP_EOL;

    try {

        $statement = $pdo->prepare("
            INSERT INTO favourites (
                user_id,
                recipe_id
            )
            VALUES (
                :user_id,
                :recipe_id
            )
        ");

        $statement->execute([
            'user_id' => $userOne,
            'recipe_id' => $recipeOne
        ]);

        checkTest(
            false,
            'Database rejects direct duplicate insert'
        );

    } catch (PDOException $e) {

        checkTest(
            (int) ($e->errorInfo[1] ?? 0) === 1062,
            'Database rejects direct duplicate insert'
        );
    }

    // ======================================
    // PHASE 8 - DATABASE VERIFICATION
    // ======================================

    echo PHP_EOL;
    echo "===== DATABASE VERIFICATION =====" . PHP_EOL;

    checkTest(
        $favourite->countByUser($userOne) === 2,
        'First user count remains correct'
    );

    checkTest(
        $favourite->countByUser($userTwo) === 1,
        'Second user count remains correct'
    );

    $currentFavourites = (int) $pdo->query("
        SELECT COUNT(*) FROM favourites
    ")->fetchColumn();

    checkTest(
        $currentFavourites === $initialFavourites + 3,
        'Exactly three favourites created'
    );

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
                    'Associated favourites removed'
                );

            } catch (Throwable $e) {

                $failed++;

                echo '[CLEANUP ERROR] ' .
                    $e->getMessage() . PHP_EOL;
            }
        }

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
    }
}

// ==========================================
// DISPLAY TEST SUMMARY
// ==========================================

echo PHP_EOL;

echo "==========================================" . PHP_EOL;
echo "              TEST SUMMARY               " . PHP_EOL;
echo "==========================================" . PHP_EOL;

echo "Total tests: " .
    ($passed + $failed) . PHP_EOL;

echo "Passed: " .
    $passed . PHP_EOL;

echo "Failed: " .
    $failed . PHP_EOL;

$expectedTests = array_sum([
    3,  // Test data
    7,  // Creation
    3,  // Duplicate prevention
    5,  // Multiple favourites
    2,  // Invalid references
    7,  // Input protection
    1,  // Database constraint
    3,  // Database verification
    6   // Cleanup
]);

if ($failed === 0 && $passed === $expectedTests) {

    echo PHP_EOL;

    echo "ALL FAVOURITE CREATION TESTS PASSED!" .
        PHP_EOL;

    exit(0);
}

echo PHP_EOL;

echo "FAVOURITE CREATION TESTS FAILED OR INCOMPLETE." .
    PHP_EOL;

exit(1);