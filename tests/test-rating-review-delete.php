<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI access only.');
}

require_once __DIR__ . '/../backend/models/RatingReview.php';
require_once __DIR__ . '/../backend/models/User.php';

$passed = 0;
$failed = 0;

$temporaryUsers = [];

$userModel = null;
$model = null;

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
// EXPECT INVALID INPUT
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

    } catch (Throwable $e) {

        checkTest(false, $message);

        echo 'Unexpected exception: '
            . $e->getMessage() . PHP_EOL;
    }
}

// ==========================================
// DATABASE COUNTS
// ==========================================

function getDatabaseCounts(PDO $pdo): array
{
    return $pdo->query("
        SELECT
            (SELECT COUNT(*) FROM users)
                AS total_users,

            (SELECT COUNT(*) FROM recipes)
                AS total_recipes,

            (SELECT COUNT(*) FROM ingredients)
                AS total_ingredients,

            (SELECT COUNT(*) FROM favourites)
                AS total_favourites,

            (SELECT COUNT(*) FROM ratings_reviews)
                AS total_ratings
    ")->fetch();
}

echo PHP_EOL;
echo "==========================================" . PHP_EOL;
echo " TASTEORA AI RATING REVIEW DELETION TEST " . PHP_EOL;
echo "==========================================" . PHP_EOL;

try {

    $pdo = getDatabaseConnection();

    $userModel = new User();
    $model = new RatingReview();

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
        'Two separate recipes available'
    );

    $initialRecipeOneCount =
        $model->countByRecipe($recipeOne);

    $initialRecipeTwoCount =
        $model->countByRecipe($recipeTwo);

    $initialWrittenCount =
        $model->getWrittenReviewCount($recipeOne);

    $password = bin2hex(random_bytes(24));

    for ($i = 1; $i <= 2; $i++) {

        $userId = $userModel->create([
            'name' => 'Rating Delete Test User ' . $i,

            'email' =>
                'rating-delete-' . $i . '-'
                . bin2hex(random_bytes(8))
                . '@example.com',

            'password' => $password,

            'confirm_password' => $password
        ]);

        $temporaryUsers[] = $userId;
    }

    $userOne = $temporaryUsers[0];
    $userTwo = $temporaryUsers[1];

    checkTest(
        $userOne !== $userTwo,
        'Two temporary users created'
    );

    $ratingOne = $model->create([
        'user_id' => $userOne,
        'recipe_id' => $recipeOne,
        'rating' => 5,
        'review' => 'Excellent recipe!'
    ]);

    $ratingTwo = $model->create([
        'user_id' => $userTwo,
        'recipe_id' => $recipeOne,
        'rating' => 4,
        'review' => 'Very good recipe.'
    ]);

    $ratingThree = $model->create([
        'user_id' => $userOne,
        'recipe_id' => $recipeTwo,
        'rating' => 3
    ]);

    checkTest(
        count(array_unique([
            $ratingOne,
            $ratingTwo,
            $ratingThree
        ])) === 3,
        'Three separate ratings created'
    );

    checkTest(
        $model->countByUser($userOne) === 2,
        'First user has two ratings'
    );

    checkTest(
        $model->countByUser($userTwo) === 1,
        'Second user has one rating'
    );

    checkTest(
        $model->countAll() ===
            (int) $initialCounts['total_ratings'] + 3,
        'Three temporary rating records available'
    );

    $originalOne = $model->getById($ratingOne);
    $originalTwo = $model->getById($ratingTwo);
    $originalThree = $model->getById($ratingThree);

    // ======================================
    // PHASE 2 - OWNERSHIP PROTECTION
    // ======================================

    echo PHP_EOL;
    echo "===== OWNERSHIP PROTECTION =====" . PHP_EOL;

    checkTest(
        $model->delete(
            $ratingOne, $userTwo
        ) === false,
        'Second user cannot delete first user rating'
    );

    checkTest(
        $model->delete(
            $ratingTwo, $userOne
        ) === false,
        'First user cannot delete second user rating'
    );

    checkTest(
        $model->getById($ratingOne) === $originalOne,
        'First user rating remains unchanged'
    );

    checkTest(
        $model->getById($ratingTwo) === $originalTwo,
        'Second user rating remains unchanged'
    );

    // ======================================
    // PHASE 3 - DELETE BY RATING ID
    // ======================================

    echo PHP_EOL;
    echo "===== DELETE BY RATING ID =====" . PHP_EOL;

    checkTest(
        $model->delete($ratingOne, $userOne),
        'Owner successfully deletes rating'
    );

    checkTest(
        $model->getById($ratingOne) === null,
        'Deleted rating no longer exists'
    );

    checkTest(
        !$model->exists($userOne, $recipeOne),
        'Deleted user-recipe pair no longer exists'
    );

    checkTest(
        $model->countByUser($userOne) === 1,
        'User rating count decreased'
    );

    checkTest(
        $model->countByRecipe($recipeOne)
            === $initialRecipeOneCount + 1,
        'Recipe rating count decreased'
    );

    checkTest(
        $model->getWrittenReviewCount($recipeOne)
            === $initialWrittenCount + 1,
        'Written review count decreased'
    );

    checkTest(
        $model->getById($ratingTwo) === $originalTwo,
        'Other user rating preserved'
    );

    checkTest(
        $model->getById($ratingThree) === $originalThree,
        'Other recipe rating preserved'
    );

    // ======================================
    // PHASE 4 - REPEATED DELETION
    // ======================================

    echo PHP_EOL;
    echo "===== REPEATED DELETION =====" . PHP_EOL;

    checkTest(
        $model->delete(
            $ratingOne, $userOne
        ) === false,
        'Repeated deletion returns false'
    );

    checkTest(
        $model->deleteByUserAndRecipe(
            $userOne, $recipeOne
        ) === false,
        'Deleted pair returns false'
    );

    // ======================================
    // PHASE 5 - DELETE BY USER AND RECIPE
    // ======================================

    echo PHP_EOL;
    echo "===== DELETE BY USER AND RECIPE =====" . PHP_EOL;

    checkTest(
        $model->deleteByUserAndRecipe(
            (string) $userOne,
            (string) $recipeTwo
        ),
        'Pair deletion accepts valid string IDs'
    );

    checkTest(
        $model->getById($ratingThree) === null,
        'Pair deletion removed correct rating'
    );

    checkTest(
        $model->countByUser($userOne) === 0,
        'First user has no remaining ratings'
    );

    checkTest(
        $model->countByRecipe($recipeTwo)
            === $initialRecipeTwoCount,
        'Second recipe rating count restored'
    );

    checkTest(
        $model->getById($ratingTwo) === $originalTwo,
        'Pair deletion preserves other user rating'
    );

    // ======================================
    // PHASE 6 - CREATE AFTER DELETION
    // ======================================

    echo PHP_EOL;
    echo "===== CREATE AFTER DELETION =====" . PHP_EOL;

    $newRating = $model->create([
        'user_id' => $userOne,
        'recipe_id' => $recipeOne,
        'rating' => 2,
        'review' => 'New rating after deletion.'
    ]);

    checkTest(
        $newRating > 0 && $newRating !== $ratingOne,
        'New rating created after deletion'
    );

    checkTest(
        $model->getById($newRating)['rating'] === 2,
        'New rating contains correct star value'
    );

    checkTest(
        $model->getById($newRating)['updated_at']
            === null,
        'New rating has no modification timestamp'
    );

    checkTest(
        $model->getById($ratingOne) === null,
        'Old rating remains deleted'
    );

    checkTest(
        $model->delete($ratingOne, $userOne) === false,
        'Old rating ID cannot delete replacement'
    );

    // ======================================
    // PHASE 7 - INVALID INPUTS
    // ======================================

    echo PHP_EOL;
    echo "===== INVALID INPUTS =====" . PHP_EOL;

    $invalidOperations = [

        'Zero rating ID' =>
            fn() => $model->delete(0, $userOne),

        'Negative rating ID' =>
            fn() => $model->delete(-1, $userOne),

        'Decimal rating ID' =>
            fn() => $model->delete(1.5, $userOne),

        'Boolean rating ID' =>
            fn() => $model->delete(true, $userOne),

        'Null rating ID' =>
            fn() => $model->delete(null, $userOne),

        'Array rating ID' =>
            fn() => $model->delete([], $userOne),

        'Oversized rating ID' =>
            fn() => $model->delete(
                '2147483648', $userOne
            ),

        'Invalid user ID' =>
            fn() => $model->delete($newRating, 0),

        'Boolean user ID' =>
            fn() => $model->delete($newRating, true),

        'Invalid pair user ID' =>
            fn() => $model->deleteByUserAndRecipe(
                -1, $recipeOne
            ),

        'Invalid pair recipe ID' =>
            fn() => $model->deleteByUserAndRecipe(
                $userOne, 0
            ),

        'Null pair recipe ID' =>
            fn() => $model->deleteByUserAndRecipe(
                $userOne, null
            ),

        'SQL-like rating ID' =>
            fn() => $model->delete(
                '1 OR 1=1', $userOne
            ),

        'SQL-like recipe ID' =>
            fn() => $model->deleteByUserAndRecipe(
                $userOne, '1 OR 1=1'
            )
    ];

    foreach ($invalidOperations as $message => $operation) {

        expectRejected(
            $operation,
            $message . ' rejected'
        );
    }

    checkTest(
        $model->getById($newRating) !== null,
        'Valid rating preserved after invalid requests'
    );

    checkTest(
        $model->getById($ratingTwo) === $originalTwo,
        'Other user rating preserved after invalid requests'
    );

    // ======================================
    // PHASE 8 - RETRIEVAL CONSISTENCY
    // ======================================

    echo PHP_EOL;
    echo "===== RETRIEVAL CONSISTENCY =====" . PHP_EOL;

    $history = $model->getByUserId($userOne);

    checkTest(
        $history['pagination']['total_records'] === 1,
        'Personal history reflects deletion'
    );

    checkTest(
        $history['records'][0]['id'] === $newRating,
        'Personal history contains replacement rating'
    );

    $publicRatings = $model->getByRecipeId($recipeOne);

    checkTest(
        $publicRatings['pagination']['total_records']
            === $initialRecipeOneCount + 2,
        'Public rating count remains correct'
    );

    checkTest(
        !in_array(
            $ratingOne,
            array_column($publicRatings['records'], 'id'),
            true
        ),
        'Deleted rating absent from public results'
    );

    // ======================================
    // PHASE 9 - FINAL DELETION
    // ======================================

    echo PHP_EOL;
    echo "===== FINAL DELETION =====" . PHP_EOL;

    checkTest(
        $model->delete($newRating, $userOne),
        'Replacement rating deleted successfully'
    );

    checkTest(
        $model->deleteByUserAndRecipe(
            $userTwo, $recipeOne
        ),
        'Second user deletes own rating'
    );

    checkTest(
        $model->countAll() ===
            (int) $initialCounts['total_ratings'],
        'Original rating count restored'
    );

    checkTest(
        $model->userExists($userOne) &&
        $model->userExists($userTwo),
        'Rating deletion does not delete users'
    );

    checkTest(
        $model->recipeExists($recipeOne) &&
        $model->recipeExists($recipeTwo),
        'Rating deletion does not delete recipes'
    );

    checkTest(
        $model->getWrittenReviewCount($recipeOne)
            === $initialWrittenCount,
        'Original written review count restored'
    );

} catch (Throwable $e) {

    $failed++;

    echo '[ERROR] '
        . $e->getMessage() . PHP_EOL;

} finally {

    // ======================================
    // PHASE 10 - AUTOMATIC CLEANUP
    // ======================================

    echo PHP_EOL;
    echo "===== AUTOMATIC CLEANUP =====" . PHP_EOL;

    if ($userModel !== null) {

        foreach ($temporaryUsers as $userId) {

            try {

                $userModel->delete($userId);

                checkTest(
                    $userModel->getById($userId) === null,
                    'Temporary user removed'
                );

                checkTest(
                    $model->countByUser($userId) === 0,
                    'Temporary ratings removed'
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

            $finalCounts = getDatabaseCounts($pdo);

            foreach ($initialCounts as $key => $value) {

                checkTest(
                    (int) $finalCounts[$key] === (int) $value,
                    $key . ' preserved'
                );
            }

        } catch (Throwable $e) {

            $failed++;

            echo '[VERIFICATION ERROR] '
                . $e->getMessage() . PHP_EOL;
        }
    }
}

// ==========================================
// TEST SUMMARY
// ==========================================

$expectedTests = array_sum([
    6,  // Test environment
    4,  // Ownership protection
    8,  // Delete by rating ID
    2,  // Repeated deletion
    5,  // Delete by user and recipe
    5,  // Create after deletion
    16, // Invalid inputs
    4,  // Retrieval consistency
    6,  // Final deletion
    9   // Automatic cleanup
]);

echo PHP_EOL;
echo "==========================================" . PHP_EOL;
echo "              TEST SUMMARY               " . PHP_EOL;
echo "==========================================" . PHP_EOL;

echo "Total tests: "
    . ($passed + $failed) . PHP_EOL;

echo "Passed: "
    . $passed . PHP_EOL;

echo "Failed: "
    . $failed . PHP_EOL;

if (
    $failed === 0 &&
    $passed === $expectedTests
) {

    echo PHP_EOL;

    echo "ALL RATING REVIEW DELETION TESTS PASSED!"
        . PHP_EOL;

    exit(0);
}

echo PHP_EOL;

echo "RATING REVIEW DELETION TESTS FAILED OR INCOMPLETE."
    . PHP_EOL;

exit(1);