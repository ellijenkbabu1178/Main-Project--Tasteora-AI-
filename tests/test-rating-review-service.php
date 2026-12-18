<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI access only.');
}

ob_start();

require_once __DIR__ . '/../backend/services/RatingReviewService.php';
require_once __DIR__ . '/../backend/models/User.php';
require_once __DIR__ . '/../backend/models/Recipe.php';

$passed = 0;
$failed = 0;

$temporaryUsers = [];
$temporaryRecipes = [];

$userModel = null;
$recipeModel = null;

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

        if (!$e instanceof $exceptionClass) {

            echo $e->getMessage() . PHP_EOL;
        }
    }
}

function getCounts(PDO $pdo): array
{
    return $pdo->query("
        SELECT
            (SELECT COUNT(*) FROM users)
                AS total_users,

            (SELECT COUNT(*) FROM recipes)
                AS total_recipes,

            (SELECT COUNT(*) FROM ratings_reviews)
                AS total_ratings
    ")->fetch();
}

echo "==========================================" . PHP_EOL;
echo " TASTEORA AI RATING REVIEW SERVICE TEST " . PHP_EOL;
echo "==========================================" . PHP_EOL;

try {

    $pdo = getDatabaseConnection();

    $userModel = new User();

    $recipeModel = new Recipe();

    $ratingModel = new RatingReview();

    $service = new RatingReviewService();

    $initialCounts = getCounts($pdo);

    // ======================================
    // PHASE 1 - TEST ENVIRONMENT
    // ======================================

    echo PHP_EOL;
    echo "===== TEST ENVIRONMENT =====" . PHP_EOL;

    Session::start();

    Session::logout();

    $recipeId = $recipeModel->create([
        'title' =>
            'Service Test Recipe '
            . bin2hex(random_bytes(6)),

        'description' =>
            'Temporary recipe for service testing.',

        'instructions' =>
            'Temporary testing instructions.',

        'difficulty' => 'Easy',

        'category' => 'Breakfast',

        'region' => 'Kerala',

        'dietary_type' => 'Vegan'
    ]);

    $temporaryRecipes[] = $recipeId;

    checkTest(
        $recipeId > 0,
        'Temporary recipe created'
    );

    $accounts = [];

    for ($i = 1; $i <= 3; $i++) {

        $password = bin2hex(random_bytes(24));

        $email =
            'rating-service-'
            . bin2hex(random_bytes(10))
            . '@example.com';

        $userId = $userModel->create([
            'name' => 'Rating Service User ' . $i,
            'email' => $email,
            'password' => $password,
            'confirm_password' => $password
        ]);

        $temporaryUsers[] = $userId;

        $accounts[] = [
            'id' => $userId,
            'email' => $email,
            'password' => $password
        ];
    }

    $userOne = $accounts[0];
    $userTwo = $accounts[1];
    $admin = $accounts[2];

    $statement = $pdo->prepare("
        UPDATE users
        SET role = 'admin'
        WHERE id = :id
    ");

    $statement->execute([
        'id' => $admin['id']
    ]);

    checkTest(
        count(array_unique($temporaryUsers)) === 3,
        'Three temporary users created'
    );

    // ======================================
    // PHASE 2 - GUEST ACCESS
    // ======================================

    echo PHP_EOL;
    echo "===== GUEST ACCESS =====" . PHP_EOL;

    checkTest(
        $service->getRecipeStatistics($recipeId)
            ['total_ratings'] === 0,
        'Guest can view recipe statistics'
    );

    checkTest(
        $service->getRecipeReviews($recipeId)
            ['pagination']['total_records'] === 0,
        'Guest can view public reviews'
    );

    checkTest(
        is_array(
            $service->getHighestRatedRecipes()
        ),
        'Guest can view recipe rankings'
    );

    expectException(
        fn() => $service->createRating([
            'recipe_id' => $recipeId,
            'rating' => 5
        ]),
        AuthenticationException::class,
        'Guest cannot create ratings'
    );

    expectException(
        fn() => $service->updateRating([
            'rating_review_id' => 1,
            'rating' => 4
        ]),
        AuthenticationException::class,
        'Guest cannot update ratings'
    );

    expectException(
        fn() => $service->deleteRating([
            'rating_review_id' => 1
        ]),
        AuthenticationException::class,
        'Guest cannot delete ratings'
    );

    expectException(
        fn() => $service->getMyRatings(),
        AuthenticationException::class,
        'Guest cannot view personal history'
    );

    expectException(
        fn() => $service->getGlobalStatistics(),
        AuthenticationException::class,
        'Guest cannot view admin statistics'
    );

    // ======================================
    // PHASE 3 - AUTHENTICATED CREATION
    // ======================================

    echo PHP_EOL;
    echo "===== AUTHENTICATED CREATION =====" . PHP_EOL;

    $authenticated = $userModel->authenticate([
        'email' => $userOne['email'],
        'password' => $userOne['password']
    ]);

    if ($authenticated === null) {

        throw new RuntimeException(
            'Test user authentication failed.'
        );
    }

    Session::login($authenticated);

    checkTest(
        AuthMiddleware::getCurrentUserId()
            === $userOne['id'],
        'First user authenticated'
    );

    $created = $service->createRating([
        'recipe_id' => $recipeId,
        'rating' => 5,
        'review' => 'Excellent recipe!'
    ]);

    $ratingOne = $created['rating']['id'];

    checkTest(
        $created['action'] === 'created',
        'Rating created successfully'
    );

    checkTest(
        $created['rating']['user_id']
            === $userOne['id'],
        'Owner obtained from authenticated session'
    );

    checkTest(
        $created['rating']['rating'] === 5,
        'Correct rating stored'
    );

    checkTest(
        $created['statistics']['average_rating'] === 5.0,
        'Statistics returned after creation'
    );

    checkTest(
        $service->hasRated($recipeId),
        'Personal rating status is correct'
    );

    checkTest(
        $service->getMyRating($recipeId)['id']
            === $ratingOne,
        'Own rating retrieved'
    );

    checkTest(
        $service->getMyRatingCount() === 1,
        'Personal rating count is correct'
    );

    expectException(
        fn() => $service->createRating([
            'recipe_id' => $recipeId,
            'rating' => 3
        ]),
        InvalidArgumentException::class,
        'Duplicate rating rejected'
    );

    expectException(
        fn() => $service->createRating([
            'user_id' => $userTwo['id'],
            'recipe_id' => $recipeId,
            'rating' => 4
        ]),
        InvalidArgumentException::class,
        'Forged user ID rejected'
    );

    // ======================================
    // PHASE 4 - UPDATE OWN RATING
    // ======================================

    echo PHP_EOL;
    echo "===== UPDATE OWN RATING =====" . PHP_EOL;

    $updated = $service->updateRating([
        'rating_review_id' => $ratingOne,
        'rating' => 4,
        'review' => 'Updated review.'
    ]);

    checkTest(
        $updated['action'] === 'updated',
        'Own rating updated'
    );

    checkTest(
        $updated['rating']['rating'] === 4,
        'Updated rating stored'
    );

    checkTest(
        $updated['rating']['review']
            === 'Updated review.',
        'Updated review stored'
    );

    checkTest(
        $updated['statistics']['average_rating'] === 4.0,
        'Statistics reflect update'
    );

    expectException(
        fn() => $service->updateRating([
            'rating_review_id' => $ratingOne,
            'rating' => 6
        ]),
        InvalidArgumentException::class,
        'Invalid star rating rejected'
    );

    expectException(
        fn() => $service->updateRating([
            'rating_review_id' => $ratingOne,
            'user_id' => $userTwo['id'],
            'rating' => 3
        ]),
        InvalidArgumentException::class,
        'Ownership manipulation rejected'
    );

    // ======================================
    // PHASE 5 - SECOND USER ISOLATION
    // ======================================

    echo PHP_EOL;
    echo "===== USER ISOLATION =====" . PHP_EOL;

    Session::logout();

    $authenticated = $userModel->authenticate([
        'email' => $userTwo['email'],
        'password' => $userTwo['password']
    ]);

    if ($authenticated === null) {

        throw new RuntimeException(
            'Second user authentication failed.'
        );
    }

    Session::login($authenticated);

    checkTest(
        $service->getMyRating($recipeId) === null,
        'Second user cannot retrieve first rating as own'
    );

    checkTest(
        $service->getMyRatingCount() === 0,
        'Personal count is isolated'
    );

    expectException(
        fn() => $service->updateRating([
            'rating_review_id' => $ratingOne,
            'rating' => 1
        ]),
        AuthorizationException::class,
        'Second user cannot update first rating'
    );

    expectException(
        fn() => $service->deleteRating([
            'rating_review_id' => $ratingOne
        ]),
        AuthorizationException::class,
        'Second user cannot delete first rating'
    );

    checkTest(
        $ratingModel->getById($ratingOne)['rating']
            === 4,
        'Original rating preserved'
    );

    $second = $service->createRating([
        'recipe_id' => $recipeId,
        'rating' => 2
    ]);

    $ratingTwo = $second['rating']['id'];

    checkTest(
        $second['rating']['user_id']
            === $userTwo['id'],
        'Second user creates own rating'
    );

    checkTest(
        $second['statistics']['average_rating'] === 3.0,
        'Combined average is correct'
    );

    $history = $service->getMyRatings();

    checkTest(
        $history['pagination']['total_records'] === 1,
        'Personal history contains one rating'
    );

    checkTest(
        $history['records'][0]['id'] === $ratingTwo,
        'Personal history contains correct rating'
    );

    expectException(
        fn() => $service->getGlobalStatistics(),
        AuthorizationException::class,
        'Regular user cannot access admin statistics'
    );

    // ======================================
    // PHASE 6 - PUBLIC DATA PRIVACY
    // ======================================

    echo PHP_EOL;
    echo "===== PUBLIC DATA PRIVACY =====" . PHP_EOL;

    $public = $service->getRecipeReviews(
        $recipeId
    );

    checkTest(
        $public['pagination']['total_records'] === 2,
        'Both ratings publicly available'
    );

    foreach ($public['records'] as $record) {

        checkTest(
            !array_key_exists('email', $record) &&
            !array_key_exists('password', $record) &&
            !array_key_exists('user_id', $record) &&
            !array_key_exists('role', $record),
            'Private account fields not exposed'
        );
    }

    // ======================================
    // PHASE 7 - ADMIN ACCESS
    // ======================================

    echo PHP_EOL;
    echo "===== ADMIN ACCESS =====" . PHP_EOL;

    Session::logout();

    $authenticated = $userModel->authenticate([
        'email' => $admin['email'],
        'password' => $admin['password']
    ]);

    if ($authenticated === null) {

        throw new RuntimeException(
            'Admin authentication failed.'
        );
    }

    Session::login($authenticated);

    checkTest(
        AuthMiddleware::isAdmin(),
        'Administrator authenticated'
    );

    checkTest(
        is_array(
            $service->getGlobalStatistics()
        ),
        'Administrator can access global statistics'
    );

    expectException(
        fn() => $service->deleteRating([
            'rating_review_id' => $ratingOne
        ]),
        AuthorizationException::class,
        'Admin cannot delete another user rating'
    );

    expectException(
        fn() => $service->updateRating([
            'rating_review_id' => $ratingOne,
            'rating' => 1
        ]),
        AuthorizationException::class,
        'Admin cannot update another user rating'
    );

    // ======================================
    // PHASE 8 - DELETE OWN RATING
    // ======================================

    echo PHP_EOL;
    echo "===== DELETE OWN RATING =====" . PHP_EOL;

    Session::logout();

    $authenticated = $userModel->authenticate([
        'email' => $userOne['email'],
        'password' => $userOne['password']
    ]);

    if ($authenticated === null) {

        throw new RuntimeException(
            'User authentication failed.'
        );
    }

    Session::login($authenticated);

    $deleted = $service->deleteRating([
        'rating_review_id' => $ratingOne
    ]);

    checkTest(
        $deleted['action'] === 'deleted',
        'Owner successfully deletes rating'
    );

    checkTest(
        $service->getMyRating($recipeId) === null,
        'Deleted rating no longer available'
    );

    checkTest(
        !$service->hasRated($recipeId),
        'Rating status updated'
    );

    checkTest(
        $deleted['statistics']['average_rating'] === 2.0,
        'Statistics reflect deletion'
    );

    checkTest(
        $ratingModel->getById($ratingTwo) !== null,
        'Other user rating preserved'
    );

    expectException(
        fn() => $service->deleteRating([
            'rating_review_id' => $ratingOne
        ]),
        AuthorizationException::class,
        'Repeated deletion rejected'
    );

    // ======================================
    // PHASE 9 - SESSION EXPIRATION
    // ======================================

    echo PHP_EOL;
    echo "===== SESSION EXPIRATION =====" . PHP_EOL;

    $_SESSION['last_activity'] = time() - 1900;

    expectException(
        fn() => $service->getMyRatings(),
        AuthenticationException::class,
        'Expired session cannot access personal data'
    );

    checkTest(
        $service->getRecipeStatistics($recipeId)
            ['total_ratings'] === 1,
        'Public statistics remain accessible'
    );

} catch (Throwable $e) {

    $failed++;

    echo '[ERROR] '
        . $e->getMessage() . PHP_EOL;

} finally {

    echo PHP_EOL;
    echo "===== AUTOMATIC CLEANUP =====" . PHP_EOL;

    try {

        Session::logout();

    } catch (Throwable $e) {

        $failed++;

        echo '[SESSION ERROR] '
            . $e->getMessage() . PHP_EOL;
    }

    if ($userModel !== null) {

        foreach ($temporaryUsers as $userId) {

            try {

                $userModel->delete($userId);

                checkTest(
                    $userModel->getById($userId) === null,
                    'Temporary user removed'
                );

            } catch (Throwable $e) {

                $failed++;

                echo '[CLEANUP ERROR] '
                    . $e->getMessage() . PHP_EOL;
            }
        }
    }

    if ($recipeModel !== null) {

        foreach ($temporaryRecipes as $recipeId) {

            try {

                $recipeModel->delete($recipeId);

                checkTest(
                    $recipeModel->getById($recipeId)
                        === null,
                    'Temporary recipe removed'
                );

            } catch (Throwable $e) {

                $failed++;

                echo '[CLEANUP ERROR] '
                    . $e->getMessage() . PHP_EOL;
            }
        }
    }

    if (isset($initialCounts)) {

        try {

            checkTest(
                getCounts($pdo) === $initialCounts,
                'Original database counts preserved'
            );

        } catch (Throwable $e) {

            $failed++;

            echo '[VERIFICATION ERROR] '
                . $e->getMessage() . PHP_EOL;
        }
    }
}

echo PHP_EOL;
echo "==========================================" . PHP_EOL;
echo "              TEST SUMMARY               " . PHP_EOL;
echo "==========================================" . PHP_EOL;

echo "Total tests: "
    . ($passed + $failed) . PHP_EOL;

echo "Passed: " . $passed . PHP_EOL;

echo "Failed: " . $failed . PHP_EOL;

$success = $failed === 0 && $passed === 56;

echo PHP_EOL;

echo $success
    ? "ALL RATING REVIEW SERVICE TESTS PASSED!"
    : "RATING REVIEW SERVICE TESTS FAILED OR INCOMPLETE.";

echo PHP_EOL;

ob_end_flush();

exit($success ? 0 : 1);