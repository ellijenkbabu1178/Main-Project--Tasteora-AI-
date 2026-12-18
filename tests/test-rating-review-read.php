<?php

if (PHP_SAPI !== 'cli') {

    http_response_code(403);

    exit('CLI access only.');
}

require_once __DIR__ .
    '/../backend/models/RatingReview.php';

require_once __DIR__ .
    '/../backend/models/User.php';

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

        echo '[PASS] ' .
            $message . PHP_EOL;

    } else {

        $failed++;

        echo '[FAIL] ' .
            $message . PHP_EOL;
    }
}

// ==========================================
// EXPECT INVALID INPUT EXCEPTION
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

        echo 'Unexpected exception: ' .
            $e->getMessage() . PHP_EOL;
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

            (SELECT COUNT(*) FROM ratings_reviews)
                AS total_ratings
    ")->fetch();
}

echo PHP_EOL;

echo "==========================================" .
    PHP_EOL;

echo " TASTEORA AI RATING REVIEW RETRIEVAL TEST " .
    PHP_EOL;

echo "==========================================" .
    PHP_EOL;

try {

    $pdo = getDatabaseConnection();

    $userModel = new User();

    $model = new RatingReview();

    $initialCounts = getDatabaseCounts($pdo);

    // ======================================
    // PHASE 1 - TEST ENVIRONMENT
    // ======================================

    echo PHP_EOL;
    echo "===== TEST ENVIRONMENT =====" .
        PHP_EOL;

    // Select recipes without existing ratings

    $recipes = $pdo->query("
        SELECT r.id

        FROM recipes r

        WHERE NOT EXISTS (
            SELECT 1

            FROM ratings_reviews rr

            WHERE rr.recipe_id = r.id
        )

        ORDER BY r.id

        LIMIT 3
    ")->fetchAll(PDO::FETCH_COLUMN);

    if (count($recipes) < 3) {

        throw new RuntimeException(
            'Three unrated recipes are required.'
        );
    }

    $recipeOne = (int) $recipes[0];

    $recipeTwo = (int) $recipes[1];

    $recipeThree = (int) $recipes[2];

    checkTest(
        count($recipes) === 3,
        'Three unrated recipes available'
    );

    $password = bin2hex(random_bytes(24));

    for ($i = 1; $i <= 5; $i++) {

        $userId = $userModel->create([

            'name' => 'Review Test User ' . $i,

            'email' =>
                'rating-read-' .
                $i . '-' .
                bin2hex(random_bytes(8)) .
                '@example.com',

            'password' => $password,

            'confirm_password' => $password
        ]);

        $temporaryUsers[] = $userId;
    }

    checkTest(
        count($temporaryUsers) === 5,
        'Five temporary users created'
    );

    $testRatings = [

        [
            'rating' => 5,
            'review' => 'Excellent recipe!'
        ],

        [
            'rating' => 4,
            'review' => 'Easy to prepare.'
        ],

        [
            'rating' => 3,
            'review' => 'Good recipe.'
        ],

        [
            'rating' => 5,
            'review' =>
                'വളരെ രുചികരമായ വിഭവം 😊'
        ],

        [
            'rating' => 2,
            'review' => null
        ]
    ];

    $ratingIds = [];

    foreach ($testRatings as $index => $data) {

        $ratingIds[] = $model->create([

            'user_id' =>
                $temporaryUsers[$index],

            'recipe_id' =>
                $recipeOne,

            'rating' =>
                $data['rating'],

            'review' =>
                $data['review']
        ]);
    }

    $secondRecipeRatingId = $model->create([

        'user_id' => $temporaryUsers[0],

        'recipe_id' => $recipeTwo,

        'rating' => 4,

        'review' => 'Another excellent recipe.'
    ]);

    checkTest(
        $model->countByRecipe($recipeOne) === 5,
        'First recipe has five ratings'
    );

    checkTest(
        $model->countByRecipe($recipeTwo) === 1,
        'Second recipe has one rating'
    );

    checkTest(
        $model->countAll() ===
            (int) $initialCounts['total_ratings']
            + 6,
        'Six temporary ratings created'
    );

    // ======================================
    // PHASE 2 - PUBLIC RECIPE REVIEWS
    // ======================================

    echo PHP_EOL;
    echo "===== PUBLIC REVIEWS =====" .
        PHP_EOL;

    $result = $model->getByRecipeId(
        $recipeOne
    );

    $records = $result['records'];

    $pagination = $result['pagination'];

    checkTest(
        count($records) === 5,
        'All five recipe ratings retrieved'
    );

    checkTest(
        $pagination['total_records'] === 5,
        'Correct total record count'
    );

    checkTest(
        $pagination['page'] === 1,
        'Default page is one'
    );

    checkTest(
        $pagination['limit'] === 10,
        'Default limit is ten'
    );

    checkTest(
        $pagination['total_pages'] === 1,
        'Correct total page count'
    );

    checkTest(
        isset($records[0]['reviewer_name']),
        'Reviewer name included'
    );

    checkTest(
        !array_key_exists(
            'email',
            $records[0]
        ),
        'Reviewer email excluded'
    );

    checkTest(
        !array_key_exists(
            'password',
            $records[0]
        ),
        'Reviewer password excluded'
    );

    checkTest(
        !array_key_exists(
            'role',
            $records[0]
        ),
        'Reviewer role excluded'
    );

    checkTest(
        !array_key_exists(
            'user_id',
            $records[0]
        ),
        'Internal user ID excluded'
    );

    // ======================================
    // PHASE 3 - SORTING
    // ======================================

    echo PHP_EOL;
    echo "===== SORTING =====" . PHP_EOL;

    $newest = $model->getByRecipeId(
        $recipeOne,
        1,
        10,
        'newest'
    )['records'];

    checkTest(
        $newest[0]['id'] === $ratingIds[4],
        'Newest rating appears first'
    );

    $oldest = $model->getByRecipeId(
        $recipeOne,
        1,
        10,
        'oldest'
    )['records'];

    checkTest(
        $oldest[0]['id'] === $ratingIds[0],
        'Oldest rating appears first'
    );

    $highest = $model->getByRecipeId(
        $recipeOne,
        1,
        10,
        'highest'
    )['records'];

    checkTest(
        array_column($highest, 'rating')
            === [5, 5, 4, 3, 2],
        'Highest rating sorting correct'
    );

    $lowest = $model->getByRecipeId(
        $recipeOne,
        1,
        10,
        'lowest'
    )['records'];

    checkTest(
        array_column($lowest, 'rating')
            === [2, 3, 4, 5, 5],
        'Lowest rating sorting correct'
    );

    checkTest(
        $highest[0]['id'] === $ratingIds[3],
        'Equal ratings use deterministic ordering'
    );

    // ======================================
    // PHASE 4 - RATING FILTERS
    // ======================================

    echo PHP_EOL;
    echo "===== RATING FILTERS =====" .
        PHP_EOL;

    $fiveStars = $model->getByRecipeId(
        $recipeOne,
        1,
        10,
        'newest',
        5
    );

    checkTest(
        count($fiveStars['records']) === 2,
        'Five-star filter returns two records'
    );

    checkTest(
        $fiveStars['pagination']['total_records']
            === 2,
        'Filtered pagination count correct'
    );

    $fourStars = $model->getByRecipeId(
        $recipeOne,
        1,
        10,
        'newest',
        '4'
    );

    checkTest(
        count($fourStars['records']) === 1,
        'Numeric string filter accepted'
    );

    $oneStar = $model->getByRecipeId(
        $recipeOne,
        1,
        10,
        'newest',
        1
    );

    checkTest(
        $oneStar['records'] === [],
        'Unmatched rating filter returns empty array'
    );

    // ======================================
    // PHASE 5 - WRITTEN REVIEW FILTER
    // ======================================

    echo PHP_EOL;
    echo "===== WRITTEN REVIEWS =====" .
        PHP_EOL;

    $written = $model->getByRecipeId(
        $recipeOne,
        1,
        10,
        'newest',
        null,
        true
    );

    checkTest(
        count($written['records']) === 4,
        'Written-only filter excludes rating-only record'
    );

    checkTest(
        $model->getWrittenReviewCount(
            $recipeOne
        ) === 4,
        'Written review count correct'
    );

    $combined = $model->getByRecipeId(
        $recipeOne,
        1,
        10,
        'newest',
        2,
        true
    );

    checkTest(
        $combined['records'] === [],
        'Combined filters work correctly'
    );

    // ======================================
    // PHASE 6 - PAGINATION
    // ======================================

    echo PHP_EOL;
    echo "===== PAGINATION =====" .
        PHP_EOL;

    $pageOne = $model->getByRecipeId(
        $recipeOne,
        1,
        2
    );

    $pageTwo = $model->getByRecipeId(
        $recipeOne,
        2,
        2
    );

    $pageThree = $model->getByRecipeId(
        $recipeOne,
        3,
        2
    );

    $pageFour = $model->getByRecipeId(
        $recipeOne,
        4,
        2
    );

    checkTest(
        count($pageOne['records']) === 2,
        'First page contains two records'
    );

    checkTest(
        count($pageTwo['records']) === 2,
        'Second page contains two records'
    );

    checkTest(
        count($pageThree['records']) === 1,
        'Last page contains one record'
    );

    checkTest(
        $pageFour['records'] === [],
        'Out-of-range page returns empty array'
    );

    checkTest(
        $pageOne['pagination']['total_pages']
            === 3,
        'Pagination calculates three pages'
    );

    checkTest(
        $pageOne['pagination']['has_next']
            === true,
        'First page has next page'
    );

    checkTest(
        $pageOne['pagination']['has_previous']
            === false,
        'First page has no previous page'
    );

    checkTest(
        $pageThree['pagination']['has_next']
            === false,
        'Last page has no next page'
    );

    checkTest(
        $pageThree['pagination']['has_previous']
            === true,
        'Last page has previous page'
    );

    $combinedIds = array_merge(

        array_column(
            $pageOne['records'],
            'id'
        ),

        array_column(
            $pageTwo['records'],
            'id'
        ),

        array_column(
            $pageThree['records'],
            'id'
        )
    );

    checkTest(
        count(array_unique($combinedIds)) === 5,
        'No duplicate records across pages'
    );

    // ======================================
    // PHASE 7 - PERSONAL RATING HISTORY
    // ======================================

    echo PHP_EOL;
    echo "===== PERSONAL HISTORY =====" .
        PHP_EOL;

    $history = $model->getByUserId(
        $temporaryUsers[0]
    );

    checkTest(
        count($history['records']) === 2,
        'User history contains two ratings'
    );

    checkTest(
        $history['pagination']['total_records']
            === 2,
        'Personal history total correct'
    );

    checkTest(
        isset(
            $history['records'][0]['recipe_title']
        ),
        'Recipe title included'
    );

    checkTest(
        array_key_exists(
            'recipe_image',
            $history['records'][0]
        ),
        'Recipe image field included'
    );

    checkTest(
        count(array_filter(
            $history['records'],
            fn($record) =>
                $record['user_id']
                    !== $temporaryUsers[0]
        )) === 0,
        'History contains only requested user records'
    );

    $historyPage = $model->getByUserId(
        $temporaryUsers[0],
        1,
        1
    );

    checkTest(
        count($historyPage['records']) === 1,
        'Personal history pagination works'
    );

    // ======================================
    // PHASE 8 - RECENT REVIEWS
    // ======================================

    echo PHP_EOL;
    echo "===== RECENT REVIEWS =====" .
        PHP_EOL;

    $recent = $model->getRecentReviews(100);

    $temporaryWrittenIds = [

        $ratingIds[0],
        $ratingIds[1],
        $ratingIds[2],
        $ratingIds[3],
        $secondRecipeRatingId
    ];

    $recentTestRecords = array_values(
        array_filter(
            $recent,
            fn($record) => in_array(
                $record['id'],
                $temporaryWrittenIds,
                true
            )
        )
    );

    checkTest(
        count($recentTestRecords) === 5,
        'Five temporary written reviews retrieved'
    );

    checkTest(
        !in_array(
            $ratingIds[4],
            array_column($recent, 'id'),
            true
        ),
        'Rating-only record excluded'
    );

    checkTest(
        count($model->getRecentReviews(2)) === 2,
        'Recent review limit respected'
    );

    checkTest(
        isset($recentTestRecords[0]['recipe_title']),
        'Recent review includes recipe title'
    );

    checkTest(
        isset($recentTestRecords[0]['reviewer_name']),
        'Recent review includes reviewer name'
    );

    // ======================================
    // PHASE 9 - EMPTY RESULTS AND UNICODE
    // ======================================

    echo PHP_EOL;
    echo "===== EMPTY RESULTS AND UNICODE =====" .
        PHP_EOL;

    $empty = $model->getByRecipeId(
        $recipeThree
    );

    checkTest(
        $empty['records'] === [],
        'Unrated recipe returns empty array'
    );

    checkTest(
        $empty['pagination']['total_records']
            === 0,
        'Unrated recipe has zero records'
    );

    checkTest(
        $empty['pagination']['total_pages']
            === 0,
        'Unrated recipe has zero pages'
    );

    checkTest(
        $empty['pagination']['has_next']
            === false &&
        $empty['pagination']['has_previous']
            === false,
        'Empty pagination navigation disabled'
    );

    $malayalamRecords = array_values(
        array_filter(
            $records,
            fn($record) =>
                $record['id'] === $ratingIds[3]
        )
    );

    checkTest(
        count($malayalamRecords) === 1 &&
        $malayalamRecords[0]['review'] ===
            'വളരെ രുചികരമായ വിഭവം 😊',
        'Malayalam and emoji retrieved correctly'
    );

    // ======================================
    // PHASE 10 - INVALID INPUTS
    // ======================================

    echo PHP_EOL;
    echo "===== INVALID INPUTS =====" .
        PHP_EOL;

    $invalidOperations = [

        'Invalid recipe ID' =>
            fn() => $model->getByRecipeId(0),

        'Invalid user ID' =>
            fn() => $model->getByUserId(-1),

        'Zero page' =>
            fn() => $model->getByRecipeId(
                $recipeOne, 0
            ),

        'Negative page' =>
            fn() => $model->getByRecipeId(
                $recipeOne, -1
            ),

        'Decimal page' =>
            fn() => $model->getByRecipeId(
                $recipeOne, 1.5
            ),

        'Oversized page' =>
            fn() => $model->getByRecipeId(
                $recipeOne, 100001
            ),

        'Zero limit' =>
            fn() => $model->getByRecipeId(
                $recipeOne, 1, 0
            ),

        'Oversized limit' =>
            fn() => $model->getByRecipeId(
                $recipeOne, 1, 101
            ),

        'Boolean limit' =>
            fn() => $model->getByRecipeId(
                $recipeOne, 1, true
            ),

        'Invalid sorting option' =>
            fn() => $model->getByRecipeId(
                $recipeOne, 1, 10, 'random'
            ),

        'SQL-like sorting input' =>
            fn() => $model->getByRecipeId(
                $recipeOne,
                1,
                10,
                'rating DESC; SELECT 1'
            ),

        'Invalid rating filter' =>
            fn() => $model->getByRecipeId(
                $recipeOne, 1, 10, 'newest', 6
            ),

        'Boolean rating filter' =>
            fn() => $model->getByRecipeId(
                $recipeOne, 1, 10, 'newest', true
            ),

        'Invalid written review filter' =>
            fn() => $model->getByRecipeId(
                $recipeOne,
                1,
                10,
                'newest',
                null,
                'true'
            ),

        'Invalid recent review limit' =>
            fn() => $model->getRecentReviews(101),

        'Invalid written review count ID' =>
            fn() => $model->getWrittenReviewCount(
                null
            )
    ];

    foreach (
        $invalidOperations as $message => $operation
    ) {

        expectRejected(
            $operation,
            $message . ' rejected'
        );
    }

    // ======================================
    // PHASE 11 - RESPONSE DEMONSTRATION
    // ======================================

    echo PHP_EOL;

    echo "Example paginated response:" .
        PHP_EOL;

    echo json_encode(
        $pageOne,
        JSON_PRETTY_PRINT |
        JSON_UNESCAPED_UNICODE |
        JSON_THROW_ON_ERROR
    ) . PHP_EOL;

} catch (Throwable $e) {

    $failed++;

    echo '[ERROR] ' .
        $e->getMessage() . PHP_EOL;

} finally {

    // ======================================
    // PHASE 12 - AUTOMATIC CLEANUP
    // ======================================

    echo PHP_EOL;
    echo "===== AUTOMATIC CLEANUP =====" .
        PHP_EOL;

    if ($userModel !== null) {

        foreach ($temporaryUsers as $userId) {

            try {

                $userModel->delete($userId);

                checkTest(
                    $userModel->getById(
                        $userId
                    ) === null,
                    'Temporary user removed'
                );

                checkTest(
                    $model->countByUser(
                        $userId
                    ) === 0,
                    'Temporary ratings removed'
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

            foreach (
                $initialCounts as $key => $value
            ) {

                checkTest(
                    (int) $finalCounts[$key]
                        === (int) $value,

                    $key . ' preserved'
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

$expectedTests = array_sum([

    5,  // Test environment
    10, // Public reviews
    5,  // Sorting
    4,  // Rating filters
    3,  // Written reviews
    10, // Pagination
    6,  // Personal history
    5,  // Recent reviews
    5,  // Empty results and Unicode
    16, // Invalid inputs
    13  // Automatic cleanup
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

if (
    $failed === 0 &&
    $passed === $expectedTests
) {

    echo PHP_EOL;

    echo "ALL RATING REVIEW RETRIEVAL TESTS PASSED!"
        . PHP_EOL;

    exit(0);
}

echo PHP_EOL;

echo "RATING REVIEW RETRIEVAL TESTS FAILED "
    . "OR INCOMPLETE." . PHP_EOL;

exit(1);