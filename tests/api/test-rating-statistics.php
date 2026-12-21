<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../../backend/config/database.php';

require_once __DIR__ .
    '/../../backend/config/session.php';

require_once __DIR__ .
    '/../../backend/models/RatingStatistics.php';

require_once __DIR__ .
    '/../../backend/services/RatingReviewService.php';

$passed = 0;
$failed = 0;

$pdo = null;
$baseline = null;

$testUsers = [];
$testRecipes = [];

/*
|--------------------------------------------------------------------------
| Assertion helper
|--------------------------------------------------------------------------
*/

function check(string $label, bool $condition): void
{
    global $passed, $failed;

    if ($condition) {
        echo "[PASS] {$label}\n";
        $passed++;
    } else {
        echo "[FAIL] {$label}\n";
        $failed++;
    }
}

/*
|--------------------------------------------------------------------------
| Numeric comparison
|--------------------------------------------------------------------------
*/

function approximatelyEqual(
    mixed $actual,
    float $expected,
    float $tolerance = 0.011
): bool {

    return is_numeric($actual) &&
        abs((float) $actual - $expected)
            <= $tolerance;
}

/*
|--------------------------------------------------------------------------
| Expected rejection
|--------------------------------------------------------------------------
*/

function expectRejection(
    string $label,
    callable $callback,
    string $expectedClass
): void {

    try {

        $callback();

        check($label, false);

    } catch (Throwable $exception) {

        check(
            $label,
            $exception instanceof $expectedClass
        );

        echo "       Exception: " .
            get_class($exception) .
            PHP_EOL;
    }
}

/*
|--------------------------------------------------------------------------
| Database snapshot
|--------------------------------------------------------------------------
*/

function snapshot(PDO $pdo): array
{
    $tables = [
        'users',
        'recipes',
        'ingredients',
        'recipe_ingredients',
        'favourites',
        'ratings_reviews',
        'recipe_submissions'
    ];

    $counts = [];

    foreach ($tables as $table) {

        $counts[$table] = (int) $pdo
            ->query("SELECT COUNT(*) FROM `{$table}`")
            ->fetchColumn();
    }

    return $counts;
}

/*
|--------------------------------------------------------------------------
| Create temporary user
|--------------------------------------------------------------------------
*/

function createTestUser(
    PDO $pdo,
    string $name,
    string $role = 'user'
): array {

    global $testUsers;

    $email = 'rating.statistics.' .
        bin2hex(random_bytes(12)) .
        '@example.com';

    $statement = $pdo->prepare("
        INSERT INTO users
            (name, email, password, role)
        VALUES
            (?, ?, ?, ?)
    ");

    $statement->execute([
        $name,
        $email,
        password_hash(
            bin2hex(random_bytes(24)),
            PASSWORD_BCRYPT
        ),
        $role
    ]);

    $user = [
        'id' => (int) $pdo->lastInsertId(),
        'name' => $name,
        'email' => $email,
        'role' => $role
    ];

    $testUsers[] = $user;

    return $user;
}

/*
|--------------------------------------------------------------------------
| Create isolated temporary recipe
|--------------------------------------------------------------------------
*/

function createTestRecipe(PDO $pdo): int
{
    global $testRecipes;

    $title = 'Temporary Rating Statistics Test ' .
        bin2hex(random_bytes(12));

    $statement = $pdo->prepare("
        INSERT INTO recipes (
            title,
            description,
            instructions,
            prep_time,
            cooking_time,
            servings,
            difficulty,
            region,
            category,
            dietary_type
        )
        VALUES (
            ?,
            'Temporary statistics test recipe.',
            'Temporary test instructions.',
            10,
            20,
            2,
            'Easy',
            'Kerala',
            'Breakfast',
            'Vegetarian'
        )
    ");

    $statement->execute([$title]);

    $id = (int) $pdo->lastInsertId();

    $testRecipes[$id] = $title;

    return $id;
}

/*
|--------------------------------------------------------------------------
| Switch authenticated user
|--------------------------------------------------------------------------
*/

function loginAs(array $user): void
{
    Session::logout();

    Session::login($user);
}

/*
|--------------------------------------------------------------------------
| Independent SQL statistics
|--------------------------------------------------------------------------
*/

function calculateStatistics(
    PDO $pdo,
    int $recipeId
): array {

    $statement = $pdo->prepare("
        SELECT
            COUNT(*) AS total_ratings,
            COALESCE(SUM(rating), 0) AS rating_sum,
            AVG(rating) AS average_rating,
            MIN(rating) AS minimum_rating,
            MAX(rating) AS maximum_rating,

            COALESCE(
                SUM(
                    CASE
                        WHEN review IS NOT NULL
                         AND TRIM(review) <> ''
                        THEN 1
                        ELSE 0
                    END
                ),
                0
            ) AS written_reviews

        FROM ratings_reviews
        WHERE recipe_id = ?
    ");

    $statement->execute([$recipeId]);

    $record = $statement->fetch(
        PDO::FETCH_ASSOC
    );

    return [
        'total_ratings' =>
            (int) $record['total_ratings'],

        'rating_sum' =>
            (int) $record['rating_sum'],

        'average_rating' =>
            $record['average_rating'] === null
                ? null
                : (float) $record['average_rating'],

        'minimum_rating' =>
            $record['minimum_rating'] === null
                ? null
                : (int) $record['minimum_rating'],

        'maximum_rating' =>
            $record['maximum_rating'] === null
                ? null
                : (int) $record['maximum_rating'],

        'written_reviews' =>
            (int) $record['written_reviews']
    ];
}

/*
|--------------------------------------------------------------------------
| Independent star distribution
|--------------------------------------------------------------------------
*/

function calculateDistribution(
    PDO $pdo,
    int $recipeId
): array {

    $statement = $pdo->prepare("
        SELECT rating, COUNT(*) AS total
        FROM ratings_reviews
        WHERE recipe_id = ?
        GROUP BY rating
    ");

    $statement->execute([$recipeId]);

    $distribution = [
        1 => 0,
        2 => 0,
        3 => 0,
        4 => 0,
        5 => 0
    ];

    foreach (
        $statement->fetchAll(PDO::FETCH_ASSOC)
        as $record
    ) {

        $distribution[(int) $record['rating']] =
            (int) $record['total'];
    }

    return $distribution;
}

/*
|--------------------------------------------------------------------------
| Retrieve temporary rating ID
|--------------------------------------------------------------------------
*/

function getRatingId(
    PDO $pdo,
    int $userId,
    int $recipeId
): int {

    $statement = $pdo->prepare("
        SELECT id
        FROM ratings_reviews
        WHERE user_id = ?
          AND recipe_id = ?
    ");

    $statement->execute([
        $userId,
        $recipeId
    ]);

    $id = $statement->fetchColumn();

    if ($id === false) {

        throw new RuntimeException(
            'Expected rating not found.'
        );
    }

    return (int) $id;
}

/*
|--------------------------------------------------------------------------
| Display actual service response
|--------------------------------------------------------------------------
*/

function displayResponse(
    string $label,
    mixed $response
): void {

    echo "\n{$label}\n";

    echo json_encode(
        $response,
        JSON_PRETTY_PRINT |
        JSON_UNESCAPED_UNICODE |
        JSON_THROW_ON_ERROR
    ) . PHP_EOL;
}

/*
|--------------------------------------------------------------------------
| Start tests
|--------------------------------------------------------------------------
*/

ob_start();

echo "========================================\n";
echo "RATING STATISTICS TESTS\n";
echo "========================================\n";

try {

    Session::start();

    $pdo = getDatabaseConnection();

    $baseline = snapshot($pdo);

    check(
        'Database connection established',
        $pdo instanceof PDO
    );

    $statistics = new RatingStatistics();

    $service = new RatingReviewService();

    /*
    |--------------------------------------------------------------------------
    | 1. Prepare isolated recipes
    |--------------------------------------------------------------------------
    */

    $recipeId = createTestRecipe($pdo);

    $unratedRecipeId = createTestRecipe($pdo);

    check(
        'Two isolated test recipes created',
        $recipeId !== $unratedRecipeId
    );

    /*
    |--------------------------------------------------------------------------
    | 2. Unrated recipe statistics
    |--------------------------------------------------------------------------
    */

    echo "\nUNRATED RECIPE STATISTICS\n";
    echo "----------------------------------------\n";

    Session::logout();

    $emptyStatistics =
        $statistics->getRecipeStatistics(
            $unratedRecipeId
        );

    displayResponse(
        'Unrated recipe model response:',
        $emptyStatistics
    );

    check(
        'Unrated recipe statistics available',
        is_array($emptyStatistics)
    );

    check(
        'Unrated recipe average returns null',

        $statistics->getAverageRating(
            $unratedRecipeId
        ) === null
    );

    $emptySql = calculateStatistics(
        $pdo,
        $unratedRecipeId
    );

    check(
        'Unrated recipe has zero ratings',
        $emptySql['total_ratings'] === 0
    );

    check(
        'Unrated recipe has zero rating sum',
        $emptySql['rating_sum'] === 0
    );

    check(
        'Unrated recipe minimum is null',
        $emptySql['minimum_rating'] === null
    );

    check(
        'Unrated recipe maximum is null',
        $emptySql['maximum_rating'] === null
    );

    check(
        'Unrated recipe has zero written reviews',
        $emptySql['written_reviews'] === 0
    );

    /*
    |--------------------------------------------------------------------------
    | 3. Create controlled rating dataset
    |--------------------------------------------------------------------------
    */

    echo "\nCREATE STATISTICS DATASET\n";
    echo "----------------------------------------\n";

    $fixtures = [
        5, 5, 5, 5,
        4, 4, 4,
        3,
        2,
        1
    ];

    $ratingIds = [];

    $reviewers = [];

    foreach ($fixtures as $index => $stars) {

        $user = createTestUser(
            $pdo,
            'Statistics Reviewer ' . ($index + 1)
        );

        $reviewers[] = $user;

        loginAs($user);

        /*
         * Six written reviews and
         * four rating-only records.
         */

        $review = $index < 6
            ? 'Temporary review ' . ($index + 1)
            : null;

        $service->createRating([
            'recipe_id' => $recipeId,
            'rating' => $stars,
            'review' => $review
        ]);

        $ratingIds[] = getRatingId(
            $pdo,
            $user['id'],
            $recipeId
        );
    }

    check(
        'Ten temporary reviewers created',
        count($reviewers) === 10
    );

    check(
        'Ten temporary ratings created',
        count($ratingIds) === 10
    );

    /*
    |--------------------------------------------------------------------------
    | 4. Verify independent SQL calculations
    |--------------------------------------------------------------------------
    */

    echo "\nDATABASE STATISTICS\n";
    echo "----------------------------------------\n";

    $sqlStatistics = calculateStatistics(
        $pdo,
        $recipeId
    );

    check(
        'Total rating count equals ten',
        $sqlStatistics['total_ratings'] === 10
    );

    check(
        'Rating sum equals thirty-eight',
        $sqlStatistics['rating_sum'] === 38
    );

    check(
        'Average rating equals 3.8',

        approximatelyEqual(
            $sqlStatistics['average_rating'],
            3.8
        )
    );

    check(
        'Minimum rating equals one',
        $sqlStatistics['minimum_rating'] === 1
    );

    check(
        'Maximum rating equals five',
        $sqlStatistics['maximum_rating'] === 5
    );

    check(
        'Written review count equals six',
        $sqlStatistics['written_reviews'] === 6
    );

    /*
    |--------------------------------------------------------------------------
    | 5. Verify model average
    |--------------------------------------------------------------------------
    */

    echo "\nSTATISTICS MODEL\n";
    echo "----------------------------------------\n";

    $modelAverage =
        $statistics->getAverageRating(
            $recipeId
        );

    check(
        'Model average matches expected average',

        approximatelyEqual(
            $modelAverage,
            3.8
        )
    );

    $modelResponse =
        $statistics->getRecipeStatistics(
            $recipeId
        );

    check(
        'Model statistics response available',
        is_array($modelResponse)
    );

    displayResponse(
        'Complete model statistics response:',
        $modelResponse
    );

    /*
    |--------------------------------------------------------------------------
    | 6. Verify star distribution
    |--------------------------------------------------------------------------
    */

    echo "\nSTAR DISTRIBUTION\n";
    echo "----------------------------------------\n";

    $expectedDistribution = [
        1 => 1,
        2 => 1,
        3 => 1,
        4 => 3,
        5 => 4
    ];

    $actualDistribution =
        calculateDistribution(
            $pdo,
            $recipeId
        );

    foreach (
        $expectedDistribution as $stars => $count
    ) {

        check(
            "{$stars}-star rating count correct",

            $actualDistribution[$stars]
                === $count
        );

        $percentage =
            $actualDistribution[$stars] /
            $sqlStatistics['total_ratings'] *
            100;

        check(
            "{$stars}-star percentage correct",

            approximatelyEqual(
                $percentage,
                $count * 10
            )
        );
    }

    check(
        'Distribution count equals total ratings',

        array_sum($actualDistribution)
            === 10
    );

    $percentageSum = 0.0;

    foreach ($actualDistribution as $count) {

        $percentageSum +=
            $count /
            $sqlStatistics['total_ratings'] *
            100;
    }

    check(
        'Distribution percentages total 100 percent',

        approximatelyEqual(
            $percentageSum,
            100.0
        )
    );

    $modelDistribution =
        $statistics->getRatingDistribution(
            $recipeId
        );

    check(
        'Model distribution response available',

        is_array($modelDistribution)
    );

    displayResponse(
        'Actual model distribution response:',
        $modelDistribution
    );

    /*
    |--------------------------------------------------------------------------
    | 7. Public statistics access
    |--------------------------------------------------------------------------
    */

    echo "\nPUBLIC STATISTICS ACCESS\n";
    echo "----------------------------------------\n";

    Session::logout();

    check(
        'Guest session established',
        !Session::isLoggedIn()
    );

    $publicStatistics =
        $service->getRecipeStatistics(
            $recipeId
        );

    check(
        'Guest can retrieve recipe statistics',

        is_array($publicStatistics)
    );

    displayResponse(
        'Public service statistics response:',
        $publicStatistics
    );

    $publicEmpty =
        $service->getRecipeStatistics(
            $unratedRecipeId
        );

    check(
        'Guest can retrieve unrated recipe statistics',

        is_array($publicEmpty)
    );

    /*
    |--------------------------------------------------------------------------
    | 8. Statistics after rating update
    |--------------------------------------------------------------------------
    */

    echo "\nSTATISTICS AFTER UPDATE\n";
    echo "----------------------------------------\n";

    loginAs($reviewers[0]);

    $service->updateRating([
        'rating_review_id' => $ratingIds[0],
        'rating' => 1
    ]);

    $updated = calculateStatistics(
        $pdo,
        $recipeId
    );

    check(
        'Rating count remains ten',
        $updated['total_ratings'] === 10
    );

    check(
        'Rating sum decreases to thirty-four',
        $updated['rating_sum'] === 34
    );

    check(
        'Average decreases to 3.4',

        approximatelyEqual(
            $updated['average_rating'],
            3.4
        )
    );

    check(
        'Model average reflects rating update',

        approximatelyEqual(
            $statistics->getAverageRating(
                $recipeId
            ),
            3.4
        )
    );

    $updatedDistribution =
        calculateDistribution(
            $pdo,
            $recipeId
        );

    check(
        'Five-star count decreases to three',

        $updatedDistribution[5] === 3
    );

    check(
        'One-star count increases to two',

        $updatedDistribution[1] === 2
    );

    /*
    |--------------------------------------------------------------------------
    | 9. Statistics after clearing review
    |--------------------------------------------------------------------------
    */

    $service->updateRating([
        'rating_review_id' => $ratingIds[0],
        'review' => null
    ]);

    $cleared = calculateStatistics(
        $pdo,
        $recipeId
    );

    check(
        'Written review count decreases to five',

        $cleared['written_reviews'] === 5
    );

    check(
        'Clearing review preserves rating count',

        $cleared['total_ratings'] === 10
    );

    check(
        'Clearing review preserves rating sum',

        $cleared['rating_sum'] === 34
    );

    /*
    |--------------------------------------------------------------------------
    | 10. Statistics after rating deletion
    |--------------------------------------------------------------------------
    */

    echo "\nSTATISTICS AFTER DELETION\n";
    echo "----------------------------------------\n";

    $service->deleteRating([
        'rating_review_id' => $ratingIds[0]
    ]);

    $deleted = calculateStatistics(
        $pdo,
        $recipeId
    );

    check(
        'Rating count decreases to nine',

        $deleted['total_ratings'] === 9
    );

    check(
        'Rating sum decreases to thirty-three',

        $deleted['rating_sum'] === 33
    );

    check(
        'Average recalculated after deletion',

        approximatelyEqual(
            $deleted['average_rating'],
            33 / 9
        )
    );

    check(
        'Model average reflects rating deletion',

        approximatelyEqual(
            $statistics->getAverageRating(
                $recipeId
            ),
            33 / 9
        )
    );

    /*
    |--------------------------------------------------------------------------
    | 11. Administrator statistics security
    |--------------------------------------------------------------------------
    */

    echo "\nADMINISTRATOR STATISTICS SECURITY\n";
    echo "----------------------------------------\n";

    Session::logout();

    expectRejection(
        'Guest cannot access global statistics',

        fn() => $service->getGlobalStatistics(),

        AuthenticationException::class
    );

    loginAs($reviewers[1]);

    expectRejection(
        'Regular user cannot access global statistics',

        fn() => $service->getGlobalStatistics(),

        AuthorizationException::class
    );

    $admin = createTestUser(
        $pdo,
        'Temporary Statistics Administrator',
        'admin'
    );

    loginAs($admin);

    $global =
        $service->getGlobalStatistics();

    check(
        'Administrator can access global statistics',

        is_array($global)
    );

    displayResponse(
        'Administrator statistics response:',
        $global
    );

    /*
    |--------------------------------------------------------------------------
    | 12. Independent global statistics
    |--------------------------------------------------------------------------
    */

    echo "\nGLOBAL DATABASE STATISTICS\n";
    echo "----------------------------------------\n";

    $totalRecipes = (int) $pdo->query("
        SELECT COUNT(*)
        FROM recipes
    ")->fetchColumn();

    $ratedRecipes = (int) $pdo->query("
        SELECT COUNT(DISTINCT recipe_id)
        FROM ratings_reviews
    ")->fetchColumn();

    $totalRatings = (int) $pdo->query("
        SELECT COUNT(*)
        FROM ratings_reviews
    ")->fetchColumn();

    $activeReviewers = (int) $pdo->query("
        SELECT COUNT(DISTINCT user_id)
        FROM ratings_reviews
    ")->fetchColumn();

    $unratedRecipes =
        $totalRecipes - $ratedRecipes;

    $coverage = $totalRecipes > 0
        ? $ratedRecipes / $totalRecipes * 100
        : 0.0;

    check(
        'Two temporary recipes included',

        $totalRecipes ===
            $baseline['recipes'] + 2
    );

    check(
        'Nine temporary ratings remain',

        $totalRatings ===
            $baseline['ratings_reviews'] + 9
    );

    check(
        'Rated recipe count is valid',

        $ratedRecipes >= 1 &&
        $ratedRecipes <= $totalRecipes
    );

    check(
        'Unrated recipe count is valid',

        $unratedRecipes >= 1
    );

    check(
        'At least nine active reviewers exist',

        $activeReviewers >= 9
    );

    check(
        'Recipe rating coverage is valid',

        $coverage >= 0 &&
        $coverage <= 100
    );

    displayResponse(
        'Independent SQL global statistics:',
        [
            'total_recipes' => $totalRecipes,
            'rated_recipes' => $ratedRecipes,
            'unrated_recipes' => $unratedRecipes,
            'total_ratings' => $totalRatings,
            'active_reviewers' => $activeReviewers,
            'recipe_rating_coverage' => $coverage
        ]
    );

    /*
    |--------------------------------------------------------------------------
    | 13. Remove remaining test ratings
    |--------------------------------------------------------------------------
    */

    echo "\nRETURN RECIPE TO UNRATED STATE\n";
    echo "----------------------------------------\n";

    for ($index = 1; $index < 10; $index++) {

        loginAs($reviewers[$index]);

        $service->deleteRating([
            'rating_review_id' =>
                $ratingIds[$index]
        ]);
    }

    $final = calculateStatistics(
        $pdo,
        $recipeId
    );

    check(
        'All temporary ratings removed',

        $final['total_ratings'] === 0
    );

    check(
        'Average returns null after last deletion',

        $statistics->getAverageRating(
            $recipeId
        ) === null
    );

    check(
        'Rating sum returns to zero',

        $final['rating_sum'] === 0
    );

    check(
        'Minimum returns null',

        $final['minimum_rating'] === null
    );

    check(
        'Maximum returns null',

        $final['maximum_rating'] === null
    );

    check(
        'Written review count returns to zero',

        $final['written_reviews'] === 0
    );

    check(
        'All star distribution counts return to zero',

        calculateDistribution(
            $pdo,
            $recipeId
        ) === [
            1 => 0,
            2 => 0,
            3 => 0,
            4 => 0,
            5 => 0
        ]
    );

    /*
    |--------------------------------------------------------------------------
    | 14. Final public access verification
    |--------------------------------------------------------------------------
    */

    Session::logout();

    $finalPublic =
        $service->getRecipeStatistics(
            $recipeId
        );

    check(
        'Public statistics remain available after deletion',

        is_array($finalPublic)
    );

    displayResponse(
        'Final unrated statistics response:',
        $finalPublic
    );

} catch (Throwable $exception) {

    check(
        'Test execution completed without unexpected errors',
        false
    );

    echo "\nUnexpected exception: " .
        get_class($exception) .
        PHP_EOL;

    echo $exception->getMessage() .
        PHP_EOL;

} finally {

    /*
    |--------------------------------------------------------------------------
    | 15. Cleanup temporary data
    |--------------------------------------------------------------------------
    */

    echo "\nTEST DATA CLEANUP\n";
    echo "----------------------------------------\n";

    try {

        Session::logout();

    } catch (Throwable $exception) {

        check(
            'Session cleanup completed',
            false
        );
    }

    if ($pdo instanceof PDO) {

        foreach ($testUsers as $user) {

            try {

                $statement = $pdo->prepare("
                    DELETE FROM users
                    WHERE id = ?
                      AND email = ?
                ");

                $statement->execute([
                    $user['id'],
                    $user['email']
                ]);

                check(
                    "Temporary user {$user['id']} removed",

                    $statement->rowCount() === 1
                );

                $statement = $pdo->prepare("
                    SELECT COUNT(*)
                    FROM ratings_reviews
                    WHERE user_id = ?
                ");

                $statement->execute([
                    $user['id']
                ]);

                check(
                    "No ratings remain for {$user['id']}",

                    (int) $statement->fetchColumn() === 0
                );

            } catch (Throwable $exception) {

                check(
                    "Cleanup user {$user['id']}",
                    false
                );
            }
        }

        foreach ($testRecipes as $id => $title) {

            try {

                $statement = $pdo->prepare("
                    DELETE FROM recipes
                    WHERE id = ?
                      AND title = ?
                ");

                $statement->execute([
                    $id,
                    $title
                ]);

                check(
                    "Temporary recipe {$id} removed",

                    $statement->rowCount() === 1
                );

            } catch (Throwable $exception) {

                check(
                    "Cleanup recipe {$id}",
                    false
                );
            }
        }

        if ($baseline !== null) {

            try {

                $after = snapshot($pdo);

                foreach ($baseline as $table => $count) {

                    check(
                        "{$table} record count restored",

                        $after[$table] === $count
                    );
                }

            } catch (Throwable $exception) {

                check(
                    'Database snapshot verification',
                    false
                );
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| Final test report
|--------------------------------------------------------------------------
*/

echo "\n";
echo "========================================\n";
echo "RATING STATISTICS TEST RESULTS\n";
echo "========================================\n";

echo "Total tests : " .
    ($passed + $failed) .
    PHP_EOL;

echo "Passed      : {$passed}\n";

echo "Failed      : {$failed}\n";

echo "Status      : " .
    ($failed === 0 ? 'PASSED' : 'FAILED') .
    PHP_EOL;

echo "========================================\n";

ob_end_flush();

exit($failed === 0 ? 0 : 1);
