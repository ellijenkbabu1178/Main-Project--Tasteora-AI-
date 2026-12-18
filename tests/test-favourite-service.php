<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI access only.');
}

require_once __DIR__ .
    '/../backend/services/FavouriteService.php';

require_once __DIR__ .
    '/../backend/models/User.php';

require_once __DIR__ .
    '/../backend/config/session.php';

// Buffer output because sessions require
// headers to remain available.

ob_start();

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

        echo '[PASS] ' .
            $message . PHP_EOL;

    } else {

        $failed++;

        echo '[FAIL] ' .
            $message . PHP_EOL;
    }
}

// ==========================================
// EXPECT EXCEPTION
// ==========================================

function expectException(
    callable $operation,
    string $exceptionClass,
    string $message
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

echo PHP_EOL;

echo "==========================================" .
    PHP_EOL;

echo "    TASTEORA AI FAVOURITE SERVICE TEST    " .
    PHP_EOL;

echo "==========================================" .
    PHP_EOL;

try {

    $pdo = getDatabaseConnection();

    $userModel = new User();

    $favourite = new Favourite();

    $service = new FavouriteService();

    $initialUsers =
        $userModel->countUsers();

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

    // Create two regular users and one admin

    foreach (['one', 'two', 'admin'] as $type) {

        $id = $userModel->create([
            'name' =>
                'Favourite Service ' . $type,

            'email' =>
                'favourite-service-' .
                $type . '-' .
                bin2hex(random_bytes(8)) .
                '@example.com',

            'password' => $password,

            'confirm_password' => $password
        ]);

        $temporaryUsers[] = $id;
    }

    [$userOne, $userTwo, $adminId] =
        $temporaryUsers;

    // Promote only the temporary admin
    // using internal database access

    $statement = $pdo->prepare("
        UPDATE users
        SET role = 'admin'
        WHERE id = :id
    ");

    $statement->execute([
        'id' => $adminId
    ]);

    checkTest(
        count(array_unique($temporaryUsers)) === 3,
        'Three separate test accounts created'
    );

    checkTest(
        $userModel->getById($adminId)['role']
            === 'admin',
        'Temporary administrator created'
    );

    checkTest(
        $recipeOne !== $recipeTwo,
        'Two separate recipes selected'
    );

    // ======================================
    // PHASE 2 - GUEST ACCESS
    // ======================================

    echo PHP_EOL;
    echo "===== GUEST ACCESS =====" . PHP_EOL;

    Session::logout();

    $guestOperations = [

        'Guest cannot add favourite' =>
            fn() => $service->addFavourite([
                'recipe_id' => $recipeOne
            ]),

        'Guest cannot remove favourite' =>
            fn() => $service->removeFavourite([
                'recipe_id' => $recipeOne
            ]),

        'Guest cannot toggle favourite' =>
            fn() => $service->toggleFavourite([
                'recipe_id' => $recipeOne
            ]),

        'Guest cannot retrieve favourites' =>
            fn() => $service->getFavourites(),

        'Guest cannot retrieve recipe IDs' =>
            fn() =>
                $service->getFavouriteRecipeIds(),

        'Guest cannot retrieve details' =>
            fn() => $service->getFavouriteDetails([
                'recipe_id' => $recipeOne
            ]),

        'Guest cannot check saved status' =>
            fn() => $service->isFavourite([
                'recipe_id' => $recipeOne
            ]),

        'Guest cannot retrieve count' =>
            fn() => $service->getFavouriteCount(),

        'Guest cannot retrieve summary' =>
            fn() => $service->getSummary()
    ];

    foreach (
        $guestOperations as $message => $operation
    ) {

        expectException(
            $operation,
            AuthenticationException::class,
            $message
        );
    }

    // ======================================
    // PHASE 3 - AUTHENTICATED USER
    // ======================================

    echo PHP_EOL;
    echo "===== AUTHENTICATED USER =====" . PHP_EOL;

    Session::login([
        'id' => $userOne
    ]);

    checkTest(
        AuthMiddleware::isAuthenticated(),
        'Regular user authenticated'
    );

    checkTest(
        $service->getFavourites() === [],
        'New user collection is empty'
    );

    $added = $service->addFavourite([
        'recipe_id' => $recipeOne
    ]);

    checkTest(
        $added['action'] === 'added',
        'Authenticated user can save recipe'
    );

    checkTest(
        $added['is_favourite'] === true,
        'Saved state returned correctly'
    );

    checkTest(
        $added['total_favourites'] === 1,
        'Favourite count increased'
    );

    checkTest(
        $favourite->exists($userOne, $recipeOne),
        'Favourite assigned to authenticated user'
    );

    checkTest(
        $service->isFavourite([
            'recipe_id' => $recipeOne
        ]),
        'Saved status retrieved successfully'
    );

    // ======================================
    // PHASE 4 - IDEMPOTENT ADDITION
    // ======================================

    echo PHP_EOL;
    echo "===== IDEMPOTENT ADDITION =====" . PHP_EOL;

    $repeated = $service->addFavourite([
        'recipe_id' => $recipeOne
    ]);

    checkTest(
        $repeated['action'] === 'unchanged',
        'Repeated addition returns unchanged'
    );

    checkTest(
        $repeated['favourite_id']
            === $added['favourite_id'],
        'Original favourite ID preserved'
    );

    checkTest(
        $service->getFavouriteCount() === 1,
        'Repeated addition creates no duplicates'
    );

    // ======================================
    // PHASE 5 - COLLECTION RETRIEVAL
    // ======================================

    echo PHP_EOL;
    echo "===== COLLECTION RETRIEVAL =====" . PHP_EOL;

    $service->addFavourite([
        'recipe_id' => $recipeTwo
    ]);

    checkTest(
        $service->getFavouriteCount() === 2,
        'Two recipes saved'
    );

    $collection = $service->getFavourites();

    checkTest(
        count($collection) === 2,
        'Personal collection retrieved'
    );

    checkTest(
        $service->getFavouriteRecipeIds()
            === [$recipeTwo, $recipeOne],
        'Correct saved recipe IDs returned'
    );

    $details = $service->getFavouriteDetails([
        'recipe_id' => $recipeOne
    ]);

    checkTest(
        $details !== null &&
        (int) $details['recipe_id'] === $recipeOne,
        'Individual favourite details retrieved'
    );

    checkTest(
        !array_key_exists('password', $details),
        'Password information is not exposed'
    );

    $summary = $service->getSummary();

    checkTest(
        $summary['user_id'] === $userOne,
        'Summary belongs to authenticated user'
    );

    checkTest(
        $summary['total_favourites'] === 2 &&
        count($summary['recipe_ids']) === 2 &&
        count($summary['favourites']) === 2,
        'Summary contains consistent collection data'
    );

    // ======================================
    // PHASE 6 - REQUEST MANIPULATION
    // ======================================

    echo PHP_EOL;
    echo "===== REQUEST MANIPULATION =====" . PHP_EOL;

    $invalidRequests = [

        'Missing recipe ID rejected' =>
            [],

        'Zero recipe ID rejected' =>
            ['recipe_id' => 0],

        'Negative recipe ID rejected' =>
            ['recipe_id' => -1],

        'Boolean recipe ID rejected' =>
            ['recipe_id' => true],

        'Malformed recipe ID rejected' =>
            ['recipe_id' => []],

        'SQL-like recipe ID rejected' =>
            ['recipe_id' => '1 OR 1=1'],

        'Oversized recipe ID rejected' =>
            ['recipe_id' => 2147483648],

        'Supplied user ID rejected' =>
            [
                'recipe_id' => $recipeOne,
                'user_id' => $userTwo
            ],

        'Supplied administrator role rejected' =>
            [
                'recipe_id' => $recipeOne,
                'role' => 'admin'
            ],

        'Supplied favourite ID rejected' =>
            [
                'recipe_id' => $recipeOne,
                'favourite_id' =>
                    $added['favourite_id']
            ]
    ];

    foreach (
        $invalidRequests as $message => $request
    ) {

        expectException(
            fn() => $service->addFavourite(
                $request
            ),
            InvalidArgumentException::class,
            $message
        );
    }

    checkTest(
        $service->getFavouriteCount() === 2,
        'Invalid requests preserve collection'
    );

    // ======================================
    // PHASE 7 - USER ISOLATION
    // ======================================

    echo PHP_EOL;
    echo "===== USER ISOLATION =====" . PHP_EOL;

    Session::login([
        'id' => $userTwo
    ]);

    checkTest(
        $service->getFavourites() === [],
        'Second user cannot see first user collection'
    );

    checkTest(
        $service->getFavouriteDetails([
            'recipe_id' => $recipeOne
        ]) === null,
        'Other user saved details not returned'
    );

    checkTest(
        !$service->isFavourite([
            'recipe_id' => $recipeOne
        ]),
        'Saved status is specific to current user'
    );

    expectException(
        fn() => $service->removeFavourite([
            'recipe_id' => $recipeOne,
            'user_id' => $userOne
        ]),
        InvalidArgumentException::class,
        'Cross-user removal request rejected'
    );

    expectException(
        fn() => $service->toggleFavourite([
            'recipe_id' => $recipeOne,
            'user_id' => $userOne
        ]),
        InvalidArgumentException::class,
        'Cross-user toggle request rejected'
    );

    $result = $service->removeFavourite([
        'recipe_id' => $recipeOne
    ]);

    checkTest(
        $result['action'] === 'unchanged',
        'Removing unsaved recipe changes nothing'
    );

    checkTest(
        $favourite->exists($userOne, $recipeOne),
        'First user favourite remains unchanged'
    );

    $service->addFavourite([
        'recipe_id' => $recipeOne
    ]);

    checkTest(
        $favourite->exists($userOne, $recipeOne) &&
        $favourite->exists($userTwo, $recipeOne),
        'Both users can save the same recipe'
    );

    // ======================================
    // PHASE 8 - REMOVAL AND TOGGLE
    // ======================================

    echo PHP_EOL;
    echo "===== REMOVAL AND TOGGLE =====" . PHP_EOL;

    $removed = $service->removeFavourite([
        'recipe_id' => $recipeOne
    ]);

    checkTest(
        $removed['action'] === 'removed',
        'Own favourite successfully removed'
    );

    checkTest(
        $removed['is_favourite'] === false,
        'Removed state returned correctly'
    );

    $repeated = $service->removeFavourite([
        'recipe_id' => $recipeOne
    ]);

    checkTest(
        $repeated['action'] === 'unchanged',
        'Repeated removal is idempotent'
    );

    $result = $service->toggleFavourite([
        'recipe_id' => (string) $recipeTwo
    ]);

    checkTest(
        $result['is_favourite'] === true,
        'Toggle saves recipe using numeric string ID'
    );

    $result = $service->toggleFavourite([
        'recipe_id' => $recipeTwo
    ]);

    checkTest(
        $result['is_favourite'] === false,
        'Second toggle removes recipe'
    );

    checkTest(
        $service->getFavouriteCount() === 0,
        'Second user collection is empty'
    );

    checkTest(
        $favourite->countByUser($userOne) === 2,
        'First user collection remains unchanged'
    );

    // ======================================
    // PHASE 9 - ADMINISTRATOR ACCESS
    // ======================================

    echo PHP_EOL;
    echo "===== ADMINISTRATOR ACCESS =====" . PHP_EOL;

    Session::login([
        'id' => $adminId
    ]);

    checkTest(
        AuthMiddleware::isAdmin(),
        'Administrator authenticated'
    );

    checkTest(
        $service->getFavourites() === [],
        'Admin sees only personal collection'
    );

    $result = $service->addFavourite([
        'recipe_id' => $recipeOne
    ]);

    checkTest(
        $result['action'] === 'added',
        'Admin can save personal favourite'
    );

    expectException(
        fn() => $service->removeFavourite([
            'recipe_id' => $recipeOne,
            'user_id' => $userOne
        ]),
        InvalidArgumentException::class,
        'Admin cannot manipulate another collection'
    );

    checkTest(
        $favourite->countByUser($userOne) === 2,
        'Regular user collection remains protected'
    );

    // ======================================
    // PHASE 10 - SESSION SECURITY
    // ======================================

    echo PHP_EOL;
    echo "===== SESSION SECURITY =====" . PHP_EOL;

    Session::logout();

    expectException(
        fn() => $service->getSummary(),
        AuthenticationException::class,
        'Logged-out user cannot retrieve collection'
    );

    Session::login([
        'id' => $userOne
    ]);

    // Simulate an expired session

    $_SESSION['last_activity'] =
        time() - 1801;

    expectException(
        fn() => $service->getFavourites(),
        AuthenticationException::class,
        'Expired session cannot retrieve favourites'
    );

    Session::login([
        'id' => $userOne
    ]);

    checkTest(
        $service->getFavouriteCount() === 2,
        'Collection restored after authentication'
    );

    Session::login([
        'id' => $userTwo
    ]);

    // Delete only the temporary second user

    $userModel->delete($userTwo);

    expectException(
        fn() => $service->getFavourites(),
        AuthenticationException::class,
        'Deleted account cannot access service'
    );

    checkTest(
        !Session::isLoggedIn(),
        'Deleted account session invalidated'
    );

} catch (Throwable $e) {

    $failed++;

    echo '[ERROR] ' .
        $e->getMessage() . PHP_EOL;

} finally {

    // ======================================
    // PHASE 11 - CLEANUP
    // ======================================

    echo PHP_EOL;
    echo "===== CLEANUP =====" . PHP_EOL;

    try {

        Session::logout();

    } catch (Throwable $e) {

        $failed++;

        echo '[SESSION ERROR] ' .
            $e->getMessage() . PHP_EOL;
    }

    if ($userModel !== null) {

        foreach ($temporaryUsers as $userId) {

            try {

                $userModel->delete($userId);

                checkTest(
                    $userModel->getById($userId)
                        === null,
                    'Temporary account removed'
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

echo "==========================================" .
    PHP_EOL;

echo "              TEST SUMMARY               " .
    PHP_EOL;

echo "==========================================" .
    PHP_EOL;

echo "Total tests: " .
    ($passed + $failed) . PHP_EOL;

echo "Passed: " .
    $passed . PHP_EOL;

echo "Failed: " .
    $failed . PHP_EOL;

$expectedTests = array_sum([
    3,  // Test data
    9,  // Guest access
    7,  // Authenticated user
    3,  // Idempotent addition
    7,  // Collection retrieval
    11, // Request manipulation
    8,  // User isolation
    7,  // Removal and toggle
    5,  // Administrator access
    5,  // Session security
    9   // Cleanup
]);

$success =
    $failed === 0 &&
    $passed === $expectedTests;

if ($success) {

    echo PHP_EOL;

    echo "ALL FAVOURITE SERVICE TESTS PASSED!" .
        PHP_EOL;

} else {

    echo PHP_EOL;

    echo "FAVOURITE SERVICE TESTS FAILED OR INCOMPLETE." .
        PHP_EOL;
}

ob_end_flush();

exit($success ? 0 : 1);