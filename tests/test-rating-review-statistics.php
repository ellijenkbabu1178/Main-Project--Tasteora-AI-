<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI access only.');
}

require_once __DIR__ . '/../backend/models/RatingStatistics.php';
require_once __DIR__ . '/../backend/models/RatingReview.php';
require_once __DIR__ . '/../backend/models/User.php';
require_once __DIR__ . '/../backend/models/Recipe.php';

$passed = 0;
$failed = 0;

$temporaryUsers = [];
$temporaryRecipes = [];

$userModel = null;
$recipeModel = null;
$ratingModel = null;

// ==========================================
// TEST HELPERS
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

        echo $e->getMessage() . PHP_EOL;
    }
}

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
echo " TASTEORA AI RATING STATISTICS TEST " . PHP_EOL;
echo "==========================================" . PHP_EOL;

try {

    $pdo = getDatabaseConnection();

    $userModel = new User();
    $recipeModel = new Recipe();
    $ratingModel = new RatingReview();
    $statistics = new RatingStatistics();

    $initialCounts = getDatabaseCounts($pdo);

    $initialGlobal =
        $statistics->getGlobalStatistics();

    // ======================================
    // PHASE 1 - TEST ENVIRONMENT
    // ======================================

    echo PHP_EOL;
    echo "===== TEST ENVIRONMENT =====" . PHP_EOL;

    for ($i = 1; $i <= 2; $i++) {

        $recipeId = $recipeModel->create([

            'title' =>
                'Statistics Test Recipe '
                . $i . ' '
                . bin2hex(random_bytes(6)),

            'description' =>
                'Temporary recipe for analytics testing.',

            'instructions' =>
                'Temporary testing instructions.',

            'prep_time' => 10,

            'cooking_time' => 15,

            'servings' => 2,

            'difficulty' => 'Easy',

            'region' => 'Kerala',

            'category' => 'Breakfast',

            'dietary_type' => 'Vegan'
        ]);

        $temporaryRecipes[] = $recipeId;
    }

    $recipeOne = $temporaryRecipes[0];
    $recipeTwo = $temporaryRecipes[1];

    checkTest(
        $recipeOne !== $recipeTwo,
        'Two temporary recipes created'
    );

    for ($i = 1; $i <= 5; $i++) {

        $password = bin2hex(random_bytes(24));

        $userId = $userModel->create([

            'name' =>
                'Statistics Test User ' . $i,

            'email' =>
                'rating-statistics-'
                . bin2hex(random_bytes(10))
                . '@example.com',

            'password' => $password,

            'confirm_password' => $password
        ]);

        $temporaryUsers[] = $userId;
    }

    checkTest(
        count(array_unique($temporaryUsers)) === 5,
        'Five temporary users created'
    );

    // ======================================
    // PHASE 2 - UNRATED RECIPE
    // ======================================

    echo PHP_EOL;
    echo "===== UNRATED RECIPE =====" . PHP_EOL;

    $empty = $statistics->getRecipeStatistics(
        $recipeOne
    );

    checkTest(
        $empty !== null,
        'Unrated recipe statistics available'
    );

    checkTest(
        $empty['total_ratings'] === 0,
        'Unrated recipe has zero ratings'
    );

    checkTest(
        $empty['average_rating'] === null,
        'Unrated recipe average is NULL'
    );

    checkTest(
        $empty['lowest_rating'] === null,
        'Unrated recipe minimum is NULL'
    );

    checkTest(
        $empty['highest_rating'] === null,
        'Unrated recipe maximum is NULL'
    );

    checkTest(
        $empty['total_rating_score'] === 0,
        'Unrated recipe score is zero'
    );

    checkTest(
        count($empty['distribution']) === 5,
        'All five star levels available'
    );

    checkTest(
        array_sum(
            array_column($empty['distribution'], 'count')
        ) === 0,
        'All distribution counts are zero'
    );

    checkTest(
        $empty['positive_percentage'] === 0.0,
        'Zero ratings handled without division error'
    );

    // ======================================
    // PHASE 3 - CREATE TEST RATINGS
    // ======================================

    echo PHP_EOL;
    echo "===== CREATE TEST RATINGS =====" . PHP_EOL;

    $ratings = [5, 5, 4, 3, 1];

    $reviews = [
        'Excellent recipe!',
        null,
        'Very good.',
        'Average recipe.',
        null
    ];

    $ratingIds = [];

    foreach ($ratings as $index => $rating) {

        $ratingIds[] = $ratingModel->create([

            'user_id' => $temporaryUsers[$index],

            'recipe_id' => $recipeOne,

            'rating' => $rating,

            'review' => $reviews[$index]
        ]);
    }

    checkTest(
        count($ratingIds) === 5,
        'Five test ratings created'
    );

    checkTest(
        $ratingModel->countByRecipe($recipeOne) === 5,
        'Five ratings stored in database'
    );

    // ======================================
    // PHASE 4 - RECIPE STATISTICS
    // ======================================

    echo PHP_EOL;
    echo "===== RECIPE STATISTICS =====" . PHP_EOL;

    $result = $statistics->getRecipeStatistics(
        $recipeOne
    );

    checkTest(
        $result['recipe_id'] === $recipeOne,
        'Correct recipe returned'
    );

    checkTest(
        $result['total_ratings'] === 5,
        'Total rating count is five'
    );

    checkTest(
        $result['average_rating'] === 3.6,
        'Average rating is 3.6'
    );

    checkTest(
        $result['total_rating_score'] === 18,
        'Total rating score is 18'
    );

    checkTest(
        $result['lowest_rating'] === 1,
        'Lowest rating is one'
    );

    checkTest(
        $result['highest_rating'] === 5,
        'Highest rating is five'
    );

    checkTest(
        $result['written_reviews'] === 3,
        'Three written reviews counted'
    );

    checkTest(
        $result['ratings_without_reviews'] === 2,
        'Two ratings without reviews counted'
    );

    checkTest(
        $result['positive_ratings'] === 3,
        'Three positive ratings counted'
    );

    checkTest(
        $result['neutral_ratings'] === 1,
        'One neutral rating counted'
    );

    checkTest(
        $result['negative_ratings'] === 1,
        'One negative rating counted'
    );

    checkTest(
        $result['positive_percentage'] === 60.0,
        'Positive rating percentage is 60%'
    );

    checkTest(
        $result['neutral_percentage'] === 20.0,
        'Neutral rating percentage is 20%'
    );

    checkTest(
        $result['negative_percentage'] === 20.0,
        'Negative rating percentage is 20%'
    );

    checkTest(
        $result['written_review_percentage'] === 60.0,
        'Written review percentage is 60%'
    );

    // ======================================
    // PHASE 5 - DISTRIBUTION
    // ======================================

    echo PHP_EOL;
    echo "===== RATING DISTRIBUTION =====" . PHP_EOL;

    $distribution =
        $statistics->getRatingDistribution($recipeOne);

    $expectedDistribution = [

        5 => 2,
        4 => 1,
        3 => 1,
        2 => 0,
        1 => 1
    ];

    foreach ($distribution as $item) {

        $star = $item['rating'];

        checkTest(
            $item['count'] ===
                $expectedDistribution[$star],
            $star . '-star count is correct'
        );

        checkTest(
            $item['percentage'] === round(
                ($expectedDistribution[$star] / 5) * 100,
                2
            ),
            $star . '-star percentage is correct'
        );
    }

    checkTest(
        array_sum(
            array_column($distribution, 'count')
        ) === 5,
        'Distribution count matches total ratings'
    );

    checkTest(
        abs(
            array_sum(
                array_column($distribution, 'percentage')
            ) - 100
        ) < 0.01,
        'Distribution percentages total 100%'
    );

    checkTest(
        $statistics->getAverageRating($recipeOne) === 3.6,
        'Average rating helper returns correct value'
    );

    // ======================================
    // PHASE 6 - RECIPE RANKINGS
    // ======================================

    echo PHP_EOL;
    echo "===== RECIPE RANKINGS =====" . PHP_EOL;

    $secondRecipeRatings = [];

    for ($i = 0; $i < 3; $i++) {

        $secondRecipeRatings[] = $ratingModel->create([

            'user_id' => $temporaryUsers[$i],

            'recipe_id' => $recipeTwo,

            'rating' => 5
        ]);
    }

    checkTest(
        $statistics->getAverageRating($recipeTwo) === 5.0,
        'Second recipe has five-star average'
    );

    $highest = $statistics->getHighestRatedRecipes(
        100,
        3
    );

    $highestIds = array_column(
        $highest,
        'recipe_id'
    );

    $firstPosition = array_search(
        $recipeOne,
        $highestIds,
        true
    );

    $secondPosition = array_search(
        $recipeTwo,
        $highestIds,
        true
    );

    checkTest(
        $firstPosition !== false &&
        $secondPosition !== false,
        'Both test recipes included in rankings'
    );

    checkTest(
        $firstPosition !== false &&
        $secondPosition !== false &&
        $secondPosition < $firstPosition,
        'Higher average recipe ranked first'
    );

    $popular = $statistics->getMostRatedRecipes(100);

    $popularIds = array_column(
        $popular,
        'recipe_id'
    );

    $firstPosition = array_search(
        $recipeOne,
        $popularIds,
        true
    );

    $secondPosition = array_search(
        $recipeTwo,
        $popularIds,
        true
    );

    checkTest(
        $firstPosition !== false &&
        $secondPosition !== false &&
        $firstPosition < $secondPosition,
        'Recipe with more ratings ranked first'
    );

    $filtered =
        $statistics->getHighestRatedRecipes(100, 5);

    $filteredIds = array_column(
        $filtered,
        'recipe_id'
    );

    checkTest(
        in_array($recipeOne, $filteredIds, true),
        'Recipe meeting minimum threshold included'
    );

    checkTest(
        !in_array($recipeTwo, $filteredIds, true),
        'Recipe below minimum threshold excluded'
    );

    checkTest(
        count(
            $statistics->getHighestRatedRecipes(1, 1)
        ) <= 1,
        'Ranking limit respected'
    );

    // ======================================
    // PHASE 7 - GLOBAL STATISTICS
    // ======================================

    echo PHP_EOL;
    echo "===== GLOBAL STATISTICS =====" . PHP_EOL;

    $global = $statistics->getGlobalStatistics();

    checkTest(
        $global['total_ratings'] ===
            $initialGlobal['total_ratings'] + 8,
        'Global rating count increased by eight'
    );

    checkTest(
        $global['total_rating_score'] ===
            $initialGlobal['total_rating_score'] + 33,
        'Global rating score increased by 33'
    );

    checkTest(
        $global['written_reviews'] ===
            $initialGlobal['written_reviews'] + 3,
        'Global written review count increased'
    );

    checkTest(
        $global['rated_recipes'] ===
            $initialGlobal['rated_recipes'] + 2,
        'Two additional rated recipes counted'
    );

    checkTest(
        $global['active_reviewers'] ===
            $initialGlobal['active_reviewers'] + 5,
        'Five additional reviewers counted'
    );

    checkTest(
        $global['total_recipes'] ===
            $initialGlobal['total_recipes'] + 2,
        'Global recipe count is correct'
    );

    checkTest(
        $global['total_users'] ===
            $initialGlobal['total_users'] + 5,
        'Global user count is correct'
    );

    checkTest(
        $global['unrated_recipes'] ===
            $initialGlobal['unrated_recipes'],
        'Original unrated recipe count preserved'
    );

    $expectedAverage = round(
        ($initialGlobal['total_rating_score'] + 33)
        /
        ($initialGlobal['total_ratings'] + 8),
        2
    );

    checkTest(
        $global['average_rating'] === $expectedAverage,
        'Global average calculated correctly'
    );

    // ======================================
    // PHASE 8 - DYNAMIC UPDATE
    // ======================================

    echo PHP_EOL;
    echo "===== DYNAMIC UPDATE =====" . PHP_EOL;

    checkTest(
        $ratingModel->update(
            $ratingIds[4],
            $temporaryUsers[4],
            [
                'rating' => 5,
                'review' => 'Updated excellent rating.'
            ]
        ),
        'Rating updated successfully'
    );

    $updated = $statistics->getRecipeStatistics(
        $recipeOne
    );

    checkTest(
        $updated['average_rating'] === 4.4,
        'Average automatically changes to 4.4'
    );

    checkTest(
        $updated['total_ratings'] === 5,
        'Rating count unchanged after update'
    );

    checkTest(
        $updated['written_reviews'] === 4,
        'Written review count automatically updated'
    );

    checkTest(
        $updated['positive_percentage'] === 80.0,
        'Positive percentage automatically updated'
    );

    checkTest(
        $updated['negative_ratings'] === 0,
        'Negative rating count automatically updated'
    );

    // ======================================
    // PHASE 9 - DYNAMIC DELETION
    // ======================================

    echo PHP_EOL;
    echo "===== DYNAMIC DELETION =====" . PHP_EOL;

    checkTest(
        $ratingModel->delete(
            $ratingIds[3],
            $temporaryUsers[3]
        ),
        'Three-star rating deleted'
    );

    $afterDelete =
        $statistics->getRecipeStatistics($recipeOne);

    checkTest(
        $afterDelete['total_ratings'] === 4,
        'Rating count decreased to four'
    );

    checkTest(
        $afterDelete['average_rating'] === 4.75,
        'Average automatically changes to 4.75'
    );

    checkTest(
        $afterDelete['written_reviews'] === 3,
        'Written review count decreased'
    );

    checkTest(
        $afterDelete['positive_percentage'] === 100.0,
        'Remaining ratings are all positive'
    );

    // ======================================
    // PHASE 10 - UNRATED RECIPE LIST
    // ======================================

    echo PHP_EOL;
    echo "===== UNRATED RECIPE LIST =====" . PHP_EOL;

    foreach ($secondRecipeRatings as $index => $id) {

        $ratingModel->delete(
            $id,
            $temporaryUsers[$index]
        );
    }

    $unrated = $statistics->getUnratedRecipes(100);

    $unratedIds = array_column(
        $unrated,
        'recipe_id'
    );

    checkTest(
        in_array($recipeTwo, $unratedIds, true),
        'Recipe becomes unrated after all ratings removed'
    );

    checkTest(
        !in_array($recipeOne, $unratedIds, true),
        'Rated recipe excluded from unrated list'
    );

    checkTest(
        $statistics->getAverageRating($recipeTwo) === null,
        'Average returns NULL after all ratings removed'
    );

    // ======================================
    // PHASE 11 - INVALID INPUTS
    // ======================================

    echo PHP_EOL;
    echo "===== INVALID INPUTS =====" . PHP_EOL;

    $invalidOperations = [

        'Zero recipe ID' =>
            fn() => $statistics->getRecipeStatistics(0),

        'Negative recipe ID' =>
            fn() => $statistics->getRecipeStatistics(-1),

        'Boolean recipe ID' =>
            fn() => $statistics->getRecipeStatistics(true),

        'Null recipe ID' =>
            fn() => $statistics->getRecipeStatistics(null),

        'Decimal recipe ID' =>
            fn() => $statistics->getRecipeStatistics(1.5),

        'SQL-like recipe ID' =>
            fn() => $statistics->getRecipeStatistics(
                '1 OR 1=1'
            ),

        'Zero ranking limit' =>
            fn() => $statistics->getHighestRatedRecipes(0),

        'Oversized ranking limit' =>
            fn() => $statistics->getHighestRatedRecipes(101),

        'Negative minimum ratings' =>
            fn() => $statistics->getHighestRatedRecipes(10, -1),

        'Zero minimum ratings' =>
            fn() => $statistics->getMostRatedRecipes(10, 0),

        'Boolean ranking limit' =>
            fn() => $statistics->getMostRatedRecipes(true),

        'Invalid unrated limit' =>
            fn() => $statistics->getUnratedRecipes(101)
    ];

    foreach ($invalidOperations as $message => $operation) {

        expectRejected(
            $operation,
            $message . ' rejected'
        );
    }

    // ======================================
    // PHASE 12 - NONEXISTENT RECIPE
    // ======================================

    echo PHP_EOL;
    echo "===== NONEXISTENT RECIPE =====" . PHP_EOL;

    $missingId = 2147483647;

    while (
        $missingId > 0 &&
        $ratingModel->recipeExists($missingId)
    ) {
        $missingId--;
    }

    if ($missingId < 1) {
        throw new RuntimeException(
            'No unused recipe ID available.'
        );
    }

    checkTest(
        $statistics->getRecipeStatistics($missingId)
            === null,
        'Missing recipe statistics return NULL'
    );

    checkTest(
        $statistics->getAverageRating($missingId)
            === null,
        'Missing recipe average returns NULL'
    );

    checkTest(
        $statistics->getRatingDistribution($missingId)
            === null,
        'Missing recipe distribution returns NULL'
    );

    echo PHP_EOL;
    echo "Final recipe statistics:" . PHP_EOL;

    echo json_encode(
        $afterDelete,
        JSON_PRETTY_PRINT |
        JSON_UNESCAPED_UNICODE |
        JSON_THROW_ON_ERROR
    ) . PHP_EOL;

} catch (Throwable $e) {

    $failed++;

    echo '[ERROR] '
        . $e->getMessage() . PHP_EOL;

} finally {

    // ======================================
    // PHASE 13 - AUTOMATIC CLEANUP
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
                    $ratingModel->countByUser($userId) === 0,
                    'Temporary user ratings removed'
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
                    $recipeModel->getById($recipeId) === null,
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

            $finalCounts = getDatabaseCounts($pdo);

            foreach ($initialCounts as $key => $value) {

                checkTest(
                    (int) $finalCounts[$key] === (int) $value,
                    $key . ' preserved'
                );
            }

            checkTest(
                $statistics->getGlobalStatistics()
                    === $initialGlobal,
                'Original global statistics restored'
            );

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
    2,  // Test environment
    9,  // Unrated recipe
    2,  // Create test ratings
    15, // Recipe statistics
    13, // Distribution
    7,  // Recipe rankings
    9,  // Global statistics
    6,  // Dynamic update
    5,  // Dynamic deletion
    3,  // Unrated recipe list
    12, // Invalid inputs
    3,  // Nonexistent recipe
    18  // Automatic cleanup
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

    echo "ALL RATING STATISTICS TESTS PASSED!"
        . PHP_EOL;

    exit(0);
}

echo PHP_EOL;

echo "RATING STATISTICS TESTS FAILED OR INCOMPLETE."
    . PHP_EOL;

exit(1);