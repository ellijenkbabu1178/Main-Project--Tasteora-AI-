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

// Keep headers available for session operations.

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

        if (!($e instanceof $exceptionClass)) {

            echo 'Unexpected exception: ' .
                get_class($e) . PHP_EOL;
        }
    }
}

// ==========================================
// AUTHENTICATE TEST USER
// ==========================================

function loginTestUser(
    User $userModel,
    string $email,
    string $password
): void {

    $user = $userModel->authenticate([
        'email' => $email,
        'password' => $password
    ]);

    if ($user === null) {

        throw new RuntimeException(
            'Test user authentication failed.'
        );
    }

    Session::login($user);
}

// ==========================================
// DATABASE COUNTS
// ==========================================

function getDatabaseCounts(
    PDO $pdo
): array {

    return $pdo->query("
        SELECT
            (SELECT COUNT(*) FROM users)
                AS total_users,

            (SELECT COUNT(*) FROM recipes)
                AS total_recipes,

            (SELECT COUNT(*) FROM favourites)
                AS total_favourites
    ")->fetch();
}

echo PHP_EOL;

echo "==========================================" .
    PHP_EOL;

echo "  TASTEORA AI FAVOURITE INTEGRATION TEST  " .
    PHP_EOL;

echo "==========================================" .
    PHP_EOL;

try {

    $pdo = getDatabaseConnection();

    $userModel = new User();

    $favourite = new Favourite();

    $service = new FavouriteService();

    $initialCounts = getDatabaseCounts($pdo);

    // ======================================
    // PHASE 1 - TEST ENVIRONMENT
    // ======================================

    echo PHP_EOL;
    echo "===== TEST ENVIRONMENT =====" . PHP_EOL;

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

    checkTest(
        $recipeOne !== $recipeTwo,
        'Two different recipes available'
    );

    $passwordOne = bin2hex(random_bytes(24));

    $passwordTwo = bin2hex(random_bytes(24));

    $emailOne =
        'favourite-integration-one-' .
        bin2hex(random_bytes(8)) .
        '@example.com';

    $emailTwo =
        'favourite-integration-two-' .
        bin2hex(random_bytes(8)) .
        '@example.com';

    // ======================================
    // PHASE 2 - REGISTRATION
    // ======================================

    echo PHP_EOL;
    echo "===== REGISTRATION =====" . PHP_EOL;

    $userOne = $userModel->create([
        'name' => 'Integration User One',
        'email' => $emailOne,
        'password' => $passwordOne,
        'confirm_password' => $passwordOne
    ]);

    $temporaryUsers[] = $userOne;

    $userTwo = $userModel->create([
        'name' => 'Integration User Two',
        'email' => $emailTwo,
        'password' => $passwordTwo,
        'confirm_password' => $passwordTwo
    ]);

    $temporaryUsers[] = $userTwo;

    checkTest(
        $userOne > 0 &&
        $userTwo > 0 &&
        $userOne !== $userTwo,
        'Two independent accounts registered'
    );

    checkTest(
        $userModel->getById($userOne)['role']
            === 'user',
        'Default regular user role assigned'
    );

    checkTest(
        $favourite->countByUser($userOne) === 0,
        'New account has no favourites'
    );

    // ======================================
    // PHASE 3 - GUEST SECURITY
    // ======================================

    echo PHP_EOL;
    echo "===== GUEST SECURITY =====" . PHP_EOL;

    Session::logout();

    expectException(
        fn() => $service->getFavourites(),
        AuthenticationException::class,
        'Guest cannot retrieve favourites'
    );

    expectException(
        fn() => $service->addFavourite([
            'recipe_id' => $recipeOne
        ]),
        AuthenticationException::class,
        'Guest cannot save recipe'
    );

    expectException(
        fn() => $service->toggleFavourite([
            'recipe_id' => $recipeOne
        ]),
        AuthenticationException::class,
        'Guest cannot toggle favourite'
    );

    // ======================================
    // PHASE 4 - AUTHENTICATION
    // ======================================

    echo PHP_EOL;
    echo "===== AUTHENTICATION =====" . PHP_EOL;

    $invalidLogin = $userModel->authenticate([
        'email' => $emailOne,
        'password' => 'Incorrect Password'
    ]);

    checkTest(
        $invalidLogin === null,
        'Incorrect password rejected'
    );

    loginTestUser(
        $userModel,
        $emailOne,
        $passwordOne
    );

    checkTest(
        AuthMiddleware::isAuthenticated(),
        'Correct credentials authenticate user'
    );

    checkTest(
        AuthMiddleware::getCurrentUserId()
            === $userOne,
        'Correct authenticated identity'
    );

    checkTest(
        AuthMiddleware::hasPermission(
            'favourite.manage'
        ),
        'Favourite permission granted'
    );

    // ======================================
    // PHASE 5 - SAVE AND RETRIEVE
    // ======================================

    echo PHP_EOL;
    echo "===== SAVE AND RETRIEVE =====" . PHP_EOL;

    $added = $service->addFavourite([
        'recipe_id' => $recipeOne
    ]);

    checkTest(
        $added['action'] === 'added',
        'Recipe successfully saved'
    );

    checkTest(
        $added['is_favourite'] === true,
        'Saved state returned'
    );

    $repeated = $service->addFavourite([
        'recipe_id' => $recipeOne
    ]);

    checkTest(
        $repeated['action'] === 'unchanged' &&
        $repeated['favourite_id']
            === $added['favourite_id'],
        'Repeated save preserves original record'
    );

    checkTest(
        $service->getFavouriteCount() === 1,
        'Duplicate favourite prevented'
    );

    $service->addFavourite([
        'recipe_id' => $recipeTwo
    ]);

    checkTest(
        $service->getFavouriteCount() === 2,
        'Second recipe saved'
    );

    $summary = $service->getSummary();

    checkTest(
        $summary['user_id'] === $userOne &&
        $summary['total_favourites'] === 2,
        'Personal summary is correct'
    );

    $details = $service->getFavouriteDetails([
        'recipe_id' => $recipeOne
    ]);

    checkTest(
        $details !== null &&
        (int) $details['recipe_id'] === $recipeOne,
        'Saved recipe details retrieved'
    );

    // ======================================
    // PHASE 6 - USER ISOLATION
    // ======================================

    echo PHP_EOL;
    echo "===== USER ISOLATION =====" . PHP_EOL;

    Session::logout();

    loginTestUser(
        $userModel,
        $emailTwo,
        $passwordTwo
    );

    checkTest(
        AuthMiddleware::getCurrentUserId()
            === $userTwo,
        'Second user authenticated'
    );

    checkTest(
        $service->getFavourites() === [],
        'First user collection is not exposed'
    );

    checkTest(
        !$service->isFavourite([
            'recipe_id' => $recipeOne
        ]),
        'Saved status is user-specific'
    );

    expectException(
        fn() => $service->addFavourite([
            'recipe_id' => $recipeOne,
            'user_id' => $userOne
        ]),
        InvalidArgumentException::class,
        'Cross-user addition rejected'
    );

    expectException(
        fn() => $service->removeFavourite([
            'recipe_id' => $recipeOne,
            'user_id' => $userOne
        ]),
        InvalidArgumentException::class,
        'Cross-user removal rejected'
    );

    expectException(
        fn() => $service->toggleFavourite([
            'recipe_id' => $recipeOne,
            'user_id' => $userOne
        ]),
        InvalidArgumentException::class,
        'Cross-user toggle rejected'
    );

    checkTest(
        $favourite->countByUser($userOne) === 2,
        'First user collection remains protected'
    );

    $service->addFavourite([
        'recipe_id' => $recipeOne
    ]);

    checkTest(
        $favourite->exists($userOne, $recipeOne) &&
        $favourite->exists($userTwo, $recipeOne),
        'Different users can save the same recipe'
    );

    // ======================================
    // PHASE 7 - REMOVAL AND TOGGLE
    // ======================================

    echo PHP_EOL;
    echo "===== REMOVAL AND TOGGLE =====" . PHP_EOL;

    $removed = $service->removeFavourite([
        'recipe_id' => $recipeOne
    ]);

    checkTest(
        $removed['action'] === 'removed',
        'Personal favourite removed'
    );

    $repeated = $service->removeFavourite([
        'recipe_id' => $recipeOne
    ]);

    checkTest(
        $repeated['action'] === 'unchanged',
        'Repeated removal is idempotent'
    );

    $toggle = $service->toggleFavourite([
        'recipe_id' => $recipeTwo
    ]);

    checkTest(
        $toggle['is_favourite'] === true,
        'Toggle saves recipe'
    );

    $toggle = $service->toggleFavourite([
        'recipe_id' => $recipeTwo
    ]);

    checkTest(
        $toggle['is_favourite'] === false,
        'Second toggle removes recipe'
    );

    checkTest(
        $service->getFavouriteCount() === 0,
        'Second user collection is empty'
    );

    checkTest(
        $favourite->countByUser($userOne) === 2,
        'First user collection is unchanged'
    );

    // ======================================
    // PHASE 8 - SESSION SECURITY
    // ======================================

    echo PHP_EOL;
    echo "===== SESSION SECURITY =====" . PHP_EOL;

    $_SESSION['last_activity'] =
        time() - 1801;

    expectException(
        fn() => $service->getSummary(),
        AuthenticationException::class,
        'Expired session denied'
    );

    loginTestUser(
        $userModel,
        $emailTwo,
        $passwordTwo
    );

    checkTest(
        $service->getFavouriteCount() === 0,
        'Access restored after authentication'
    );

    Session::logout();

    expectException(
        fn() => $service->getFavourites(),
        AuthenticationException::class,
        'Logged-out user denied'
    );

    loginTestUser(
        $userModel,
        $emailOne,
        $passwordOne
    );

    checkTest(
        $service->getFavouriteCount() === 2,
        'Saved collection persists across login'
    );

    // ======================================
    // PHASE 9 - DATABASE INTEGRITY
    // ======================================

    echo PHP_EOL;
    echo "===== DATABASE INTEGRITY =====" . PHP_EOL;

    $statement = $pdo->prepare("
        SELECT user_id, recipe_id, COUNT(*)
        FROM favourites
        WHERE user_id IN (:one, :two)
        GROUP BY user_id, recipe_id
        HAVING COUNT(*) > 1
    ");

    $statement->execute([
        'one' => $userOne,
        'two' => $userTwo
    ]);

    checkTest(
        $statement->fetchAll() === [],
        'No duplicate favourite pairs'
    );

    // Delete only our temporary first user.

    checkTest(
        $userModel->delete($userOne),
        'Temporary account deleted'
    );

    checkTest(
        $favourite->countByUser($userOne) === 0,
        'Foreign key cascades favourite deletion'
    );

    expectException(
        fn() => $service->getFavourites(),
        AuthenticationException::class,
        'Deleted account cannot access service'
    );

    checkTest(
        $favourite->recipeExists($recipeOne) &&
        $favourite->recipeExists($recipeTwo),
        'Original recipes remain available'
    );

} catch (Throwable $e) {

    $failed++;

    echo '[ERROR] ' .
        $e->getMessage() . PHP_EOL;

} finally {

    // ======================================
    // PHASE 10 - CLEANUP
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
    }

    if (isset($initialCounts)) {

        try {

            $finalCounts =
                getDatabaseCounts($pdo);

            checkTest(
                (int) $finalCounts['total_users']
                ===
                (int) $initialCounts['total_users'],
                'Original user count preserved'
            );

            checkTest(
                (int) $finalCounts['total_recipes']
                ===
                (int) $initialCounts['total_recipes'],
                'Original recipe count preserved'
            );

            checkTest(
                (int) $finalCounts['total_favourites']
                ===
                (int) $initialCounts['total_favourites'],
                'Original favourite count preserved'
            );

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

$expectedTests = array_sum([
    1, // Test environment
    3, // Registration
    3, // Guest security
    4, // Authentication
    7, // Save and retrieve
    8, // User isolation
    6, // Removal and toggle
    4, // Session security
    5, // Database integrity
    7  // Cleanup
]);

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

$success =
    $failed === 0 &&
    $passed === $expectedTests;

if ($success) {

    echo PHP_EOL;

    echo "ALL FAVOURITE INTEGRATION TESTS PASSED!" .
        PHP_EOL;

} else {

    echo PHP_EOL;

    echo "FAVOURITE INTEGRATION TESTS FAILED OR INCOMPLETE." .
        PHP_EOL;
}

ob_end_flush();

exit($success ? 0 : 1);