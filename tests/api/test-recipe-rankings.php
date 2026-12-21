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
| Expected rejection
|--------------------------------------------------------------------------
*/

function expectRejection(
    string $label,
    callable $callback
): void {

    try {

        $callback();

        check($label, false);

    } catch (InvalidArgumentException $exception) {

        check($label, true);

    } catch (Throwable $exception) {

        check($label, false);

        echo "Unexpected exception: " .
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
            ->query(
                "SELECT COUNT(*) FROM `{$table}`"
            )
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
    string $name
): array {

    global $testUsers;

    $email = 'rating.ranking.' .
        bin2hex(random_bytes(12)) .
        '@example.com';

    $statement = $pdo->prepare("
        INSERT INTO users
            (name, email, password, role)
        VALUES
            (?, ?, ?, 'user')
    ");

    $statement->execute([
        $name,
        $email,
        password_hash(
            bin2hex(random_bytes(24)),
            PASSWORD_BCRYPT
        )
    ]);

    $user = [
        'id' => (int) $pdo->lastInsertId(),
        'name' => $name,
        'email' => $email,
        'role' => 'user'
    ];

    $testUsers[] = $user;

    return $user;
}

/*
|--------------------------------------------------------------------------
| Create temporary recipe
|--------------------------------------------------------------------------
*/

function createTestRecipe(
    PDO $pdo,
    string $label
): int {

    global $testRecipes;

    $title = 'Temporary Ranking Test ' .
        $label . ' ' .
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
            'Temporary ranking test recipe.',
            'Temporary testing instructions.',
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
| Extract ranking records
|--------------------------------------------------------------------------
*/

function getRecords(array $result): array
{
    if (
        isset($result['records']) &&
        is_array($result['records'])
    ) {

        return $result['records'];
    }

    if (array_is_list($result)) {

        return $result;
    }

    throw new RuntimeException(
        'Unknown ranking response structure. Keys: ' .
        implode(', ', array_keys($result))
    );
}

/*
|--------------------------------------------------------------------------
| Extract recipe ID
|--------------------------------------------------------------------------
*/

function getRecipeId(array $record): int
{
    $id = $record['recipe_id']
        ?? $record['id']
        ?? null;

    if (
        !is_numeric($id) ||
        (int) $id < 1
    ) {

        throw new RuntimeException(
            'Recipe identifier missing from ranking.'
        );
    }

    return (int) $id;
}

/*
|--------------------------------------------------------------------------
| Extract recipe identifiers
|--------------------------------------------------------------------------
*/

function getRecipeIds(array $records): array
{
    return array_map(
        fn(array $record): int =>
            getRecipeId($record),
        $records
    );
}

/*
|--------------------------------------------------------------------------
| Independent SQL rating statistics
|--------------------------------------------------------------------------
*/

function getSqlStatistics(
    PDO $pdo,
    int $recipeId
): array {

    $statement = $pdo->prepare("
        SELECT
            COUNT(*) AS total_ratings,
            AVG(rating) AS average_rating
        FROM ratings_reviews
        WHERE recipe_id = ?
    ");

    $statement->execute([$recipeId]);

    $result = $statement->fetch(
        PDO::FETCH_ASSOC
    );

    return [
        'total_ratings' =>
            (int) $result['total_ratings'],

        'average_rating' =>
            $result['average_rating'] === null
                ? null
                : (float) $result['average_rating']
    ];
}

/*
|--------------------------------------------------------------------------
| Retrieve rating identifier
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
            'Temporary rating not found.'
        );
    }

    return (int) $id;
}

/*
|--------------------------------------------------------------------------
| Filter temporary recipes from global rankings
|--------------------------------------------------------------------------
*/

function filterTestRecipes(
    array $records,
    array $recipeIds
): array {

    return array_values(
        array_filter(
            $records,

            fn(array $record): bool =>
                in_array(
                    getRecipeId($record),
                    $recipeIds,
                    true
                )
        )
    );
}

/*
|--------------------------------------------------------------------------
| Validate ranking privacy
|--------------------------------------------------------------------------
*/

function checkPrivacy(
    array $records,
    string $label
): void {

    $privateFields = [
        'password',
        'password_hash',
        'email',
        'user_email',
        'session_id',
        'csrf_token'
    ];

    $safe = true;

    foreach ($records as $record) {

        foreach ($privateFields as $field) {

            if (array_key_exists($field, $record)) {

                $safe = false;
            }
        }
    }

    check($label, $safe);
}

/*
|--------------------------------------------------------------------------
| Validate descending ranking order
|--------------------------------------------------------------------------
*/

function checkRankingOrder(
    PDO $pdo,
    array $records,
    string $metric,
    string $label
): void {

    $previous = INF;

    $valid = true;

    foreach ($records as $record) {

        $stats = getSqlStatistics(
            $pdo,
            getRecipeId($record)
        );

        $current = $stats[$metric];

        if (
            $current === null ||
            $current > $previous
        ) {

            $valid = false;
        }

        $previous = $current;
    }

    check($label, $valid);
}

/*
|--------------------------------------------------------------------------
| Start tests
|--------------------------------------------------------------------------
*/

ob_start();

echo "========================================\n";
echo "RECIPE RANKING TESTS\n";
echo "========================================\n";

try {

    Session::start();

    $pdo = getDatabaseConnection();

    $baseline = snapshot($pdo);

    check(
        'Database connection established',
        $pdo instanceof PDO
    );

    $service = new RatingReviewService();

    $statistics = new RatingStatistics();

    /*
    |--------------------------------------------------------------------------
    | 1. Prepare temporary recipes
    |--------------------------------------------------------------------------
    */

    $recipeA = createTestRecipe($pdo, 'A');
    $recipeB = createTestRecipe($pdo, 'B');
    $recipeC = createTestRecipe($pdo, 'C');
    $recipeD = createTestRecipe($pdo, 'D');
    $recipeE = createTestRecipe($pdo, 'E');

    $recipeIds = [
        $recipeA,
        $recipeB,
        $recipeC,
        $recipeD,
        $recipeE
    ];

    check(
        'Five isolated recipes created',

        count(array_unique($recipeIds)) === 5
    );

    /*
    |--------------------------------------------------------------------------
    | 2. Create eight temporary reviewers
    |--------------------------------------------------------------------------
    */

    $reviewers = [];

    for ($index = 0; $index < 8; $index++) {

        $reviewers[] = createTestUser(
            $pdo,
            'Ranking Reviewer ' . ($index + 1)
        );
    }

    check(
        'Eight temporary reviewers created',

        count($reviewers) === 8
    );

    /*
    |--------------------------------------------------------------------------
    | 3. Controlled ranking dataset
    |--------------------------------------------------------------------------
    */

    $fixtures = [

        $recipeA => [5, 5, 5, 5, 4],

        $recipeB => [4, 4, 4, 4, 4, 4, 4, 4],

        $recipeC => [5, 5, 5],

        $recipeD => [5],

        $recipeE => []
    ];

    $ratingIds = [];

    foreach ($fixtures as $recipeId => $ratings) {

        foreach ($ratings as $index => $stars) {

            $user = $reviewers[$index];

            loginAs($user);

            $service->createRating([
                'recipe_id' => $recipeId,
                'rating' => $stars,
                'review' => 'Temporary ranking review.'
            ]);

            $ratingIds[$recipeId][$index] =
                getRatingId(
                    $pdo,
                    $user['id'],
                    $recipeId
                );
        }
    }

    check(
        'Seventeen temporary ratings created',

        array_sum(
            array_map('count', $ratingIds)
        ) === 17
    );

    /*
    |--------------------------------------------------------------------------
    | 4. Verify fixture statistics
    |--------------------------------------------------------------------------
    */

    echo "\nFIXTURE STATISTICS\n";
    echo "----------------------------------------\n";

    $expected = [

        $recipeA => [5, 4.8],

        $recipeB => [8, 4.0],

        $recipeC => [3, 5.0],

        $recipeD => [1, 5.0],

        $recipeE => [0, null]
    ];

    foreach ($expected as $recipeId => $values) {

        $stats = getSqlStatistics(
            $pdo,
            $recipeId
        );

        check(
            "Recipe {$recipeId} rating count correct",

            $stats['total_ratings']
                === $values[0]
        );

        $averageCorrect = $values[1] === null

            ? $stats['average_rating'] === null

            : (
                $stats['average_rating'] !== null &&
                abs(
                    $stats['average_rating'] -
                    $values[1]
                ) < 0.011
            );

        check(
            "Recipe {$recipeId} average correct",

            $averageCorrect
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 5. Public access
    |--------------------------------------------------------------------------
    */

    Session::logout();

    check(
        'Guest session established',

        !Session::isLoggedIn()
    );

    /*
     * Use the supported maximum list size.
     * Existing recipes remain part of global rankings.
     */

    $limit = 100;

    /*
    |--------------------------------------------------------------------------
    | 6. Highest-rated recipes
    |--------------------------------------------------------------------------
    */

    echo "\nHIGHEST-RATED RECIPES\n";
    echo "----------------------------------------\n";

    $highest = getRecords(
        $service->getHighestRatedRecipes(
            $limit,
            3
        )
    );

    check(
        'Guest can retrieve highest-rated recipes',

        is_array($highest)
    );

    check(
        'Highest-rated list respects limit',

        count($highest) <= $limit
    );

    checkRankingOrder(
        $pdo,
        $highest,
        'average_rating',
        'Highest-rated recipes sorted by average'
    );

    $minimumCorrect = true;

    foreach ($highest as $record) {

        $stats = getSqlStatistics(
            $pdo,
            getRecipeId($record)
        );

        if ($stats['total_ratings'] < 3) {

            $minimumCorrect = false;
        }
    }

    check(
        'Every highest-rated recipe has at least three ratings',

        $minimumCorrect
    );

    $highestFixtures = filterTestRecipes(
        $highest,
        $recipeIds
    );

    check(
        'Temporary highest-rated recipes ordered C, A, B',

        getRecipeIds($highestFixtures) === [
            $recipeC,
            $recipeA,
            $recipeB
        ]
    );

    check(
        'Single-rating recipe excluded',

        !in_array(
            $recipeD,
            getRecipeIds($highest),
            true
        )
    );

    check(
        'Unrated recipe excluded',

        !in_array(
            $recipeE,
            getRecipeIds($highest),
            true
        )
    );

    checkPrivacy(
        $highest,
        'Highest-rated list contains no sensitive fields'
    );

    echo json_encode(
        $highestFixtures,
        JSON_PRETTY_PRINT |
        JSON_UNESCAPED_UNICODE |
        JSON_THROW_ON_ERROR
    ) . PHP_EOL;

    /*
    |--------------------------------------------------------------------------
    | 7. Most-rated recipes
    |--------------------------------------------------------------------------
    */

    echo "\nMOST-RATED RECIPES\n";
    echo "----------------------------------------\n";

    $mostRated = getRecords(
        $service->getMostRatedRecipes(
            $limit,
            1
        )
    );

    check(
        'Guest can retrieve most-rated recipes',

        is_array($mostRated)
    );

    checkRankingOrder(
        $pdo,
        $mostRated,
        'total_ratings',
        'Most-rated recipes sorted by rating count'
    );

    $popularFixtures = filterTestRecipes(
        $mostRated,
        $recipeIds
    );

    check(
        'Temporary most-rated recipes ordered B, A, C, D',

        getRecipeIds($popularFixtures) === [
            $recipeB,
            $recipeA,
            $recipeC,
            $recipeD
        ]
    );

    check(
        'Most-rated list respects limit',

        count($mostRated) <= $limit
    );

    check(
        'Unrated recipe excluded from popularity list',

        !in_array(
            $recipeE,
            getRecipeIds($mostRated),
            true
        )
    );

    checkPrivacy(
        $mostRated,
        'Most-rated list contains no sensitive fields'
    );

    /*
    |--------------------------------------------------------------------------
    | 8. Minimum rating requirements
    |--------------------------------------------------------------------------
    */

    echo "\nMINIMUM RATING REQUIREMENTS\n";
    echo "----------------------------------------\n";

    $minimumFive = getRecords(
        $service->getHighestRatedRecipes(
            $limit,
            5
        )
    );

    check(
        'Minimum five ratings returns fixtures A and B',

        getRecipeIds(
            filterTestRecipes(
                $minimumFive,
                $recipeIds
            )
        ) === [
            $recipeA,
            $recipeB
        ]
    );

    $minimumEight = getRecords(
        $service->getMostRatedRecipes(
            $limit,
            8
        )
    );

    check(
        'Minimum eight ratings returns fixture B only',

        getRecipeIds(
            filterTestRecipes(
                $minimumEight,
                $recipeIds
            )
        ) === [
            $recipeB
        ]
    );

    $minimumNine = getRecords(
        $service->getHighestRatedRecipes(
            $limit,
            9
        )
    );

    check(
        'Minimum nine ratings excludes all fixtures',

        filterTestRecipes(
            $minimumNine,
            $recipeIds
        ) === []
    );

    /*
    |--------------------------------------------------------------------------
    | 9. Ranking limits
    |--------------------------------------------------------------------------
    */

    echo "\nRANKING LIMITS\n";
    echo "----------------------------------------\n";

    foreach ([1, 2, 3, 5, 10] as $size) {

        $top = getRecords(
            $service->getHighestRatedRecipes(
                $size,
                1
            )
        );

        $popular = getRecords(
            $service->getMostRatedRecipes(
                $size,
                1
            )
        );

        check(
            "Highest-rated limit {$size} respected",

            count($top) <= $size
        );

        check(
            "Most-rated limit {$size} respected",

            count($popular) <= $size
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 10. Unrated recipes
    |--------------------------------------------------------------------------
    */

    echo "\nUNRATED RECIPES\n";
    echo "----------------------------------------\n";

    $unrated = getRecords(
        $service->getUnratedRecipes($limit)
    );

    check(
        'Guest can retrieve unrated recipes',

        is_array($unrated)
    );

    check(
        'Unrated list respects limit',

        count($unrated) <= $limit
    );

    $allUnrated = true;

    foreach ($unrated as $record) {

        $stats = getSqlStatistics(
            $pdo,
            getRecipeId($record)
        );

        if ($stats['total_ratings'] !== 0) {

            $allUnrated = false;
        }
    }

    check(
        'Every returned unrated recipe has zero ratings',

        $allUnrated
    );

    check(
        'Unrated fixture E appears in results',

        in_array(
            $recipeE,
            getRecipeIds($unrated),
            true
        )
    );

    check(
        'Rated fixtures excluded from unrated list',

        getRecipeIds(
            filterTestRecipes(
                $unrated,
                $recipeIds
            )
        ) === [$recipeE]
    );

    checkPrivacy(
        $unrated,
        'Unrated list contains no sensitive fields'
    );

    /*
    |--------------------------------------------------------------------------
    | 11. Verify tied ratings
    |--------------------------------------------------------------------------
    */

    echo "\nRANKING TIES\n";
    echo "----------------------------------------\n";

    $withSingleRatings = getRecords(
        $service->getHighestRatedRecipes(
            $limit,
            1
        )
    );

    $tieFixtures = filterTestRecipes(
        $withSingleRatings,
        [$recipeC, $recipeD]
    );

    $tieIds = getRecipeIds($tieFixtures);

    sort($tieIds);

    $expectedTieIds = [
        $recipeC,
        $recipeD
    ];

    sort($expectedTieIds);

    check(
        'Both five-star tied recipes included',

        $tieIds === $expectedTieIds
    );

    check(
        'No duplicate recipes in highest-rated results',

        count(
            array_unique(
                getRecipeIds($withSingleRatings)
            )
        ) === count($withSingleRatings)
    );

    $repeat = getRecords(
        $service->getHighestRatedRecipes(
            $limit,
            1
        )
    );

    check(
        'Repeated ranking returns consistent order',

        getRecipeIds($repeat) ===
            getRecipeIds($withSingleRatings)
    );

    /*
    |--------------------------------------------------------------------------
    | 12. Ranking after rating update
    |--------------------------------------------------------------------------
    */

    echo "\nRANKING AFTER UPDATE\n";
    echo "----------------------------------------\n";

    loginAs($reviewers[0]);

    $service->updateRating([
        'rating_review_id' =>
            $ratingIds[$recipeC][0],

        'rating' => 1
    ]);

    Session::logout();

    $updatedStats = getSqlStatistics(
        $pdo,
        $recipeC
    );

    check(
        'Recipe C average decreases to 3.67',

        abs(
            $updatedStats['average_rating'] -
            (11 / 3)
        ) < 0.011
    );

    $updatedHighest = getRecords(
        $service->getHighestRatedRecipes(
            $limit,
            3
        )
    );

    check(
        'Updated ranking changes to A, B, C',

        getRecipeIds(
            filterTestRecipes(
                $updatedHighest,
                $recipeIds
            )
        ) === [
            $recipeA,
            $recipeB,
            $recipeC
        ]
    );

    /*
    |--------------------------------------------------------------------------
    | 13. Ranking after rating deletion
    |--------------------------------------------------------------------------
    */

    echo "\nRANKING AFTER DELETION\n";
    echo "----------------------------------------\n";

    loginAs($reviewers[0]);

    $service->deleteRating([
        'rating_review_id' =>
            $ratingIds[$recipeC][0]
    ]);

    Session::logout();

    $deletedStats = getSqlStatistics(
        $pdo,
        $recipeC
    );

    check(
        'Recipe C now has two ratings',

        $deletedStats['total_ratings'] === 2
    );

    $afterDeletion = getRecords(
        $service->getHighestRatedRecipes(
            $limit,
            3
        )
    );

    check(
        'Recipe C excluded below minimum rating count',

        !in_array(
            $recipeC,
            getRecipeIds($afterDeletion),
            true
        )
    );

    /*
    |--------------------------------------------------------------------------
    | 14. Move recipe into unrated category
    |--------------------------------------------------------------------------
    */

    loginAs($reviewers[0]);

    $service->deleteRating([
        'rating_review_id' =>
            $ratingIds[$recipeD][0]
    ]);

    Session::logout();

    $newUnrated = getRecords(
        $service->getUnratedRecipes($limit)
    );

    check(
        'Recipe D becomes unrated after last deletion',

        getSqlStatistics(
            $pdo,
            $recipeD
        )['total_ratings'] === 0
    );

    check(
        'Recipe D appears in unrated discovery',

        in_array(
            $recipeD,
            getRecipeIds($newUnrated),
            true
        )
    );

    /*
    |--------------------------------------------------------------------------
    | 15. Move unrated recipe into rated category
    |--------------------------------------------------------------------------
    */

    loginAs($reviewers[0]);

    $service->createRating([
        'recipe_id' => $recipeE,
        'rating' => 5
    ]);

    Session::logout();

    $finalUnrated = getRecords(
        $service->getUnratedRecipes($limit)
    );

    check(
        'Recipe E removed from unrated discovery',

        !in_array(
            $recipeE,
            getRecipeIds($finalUnrated),
            true
        )
    );

    $finalPopular = getRecords(
        $service->getMostRatedRecipes(
            $limit,
            1
        )
    );

    check(
        'Newly rated recipe E enters popularity ranking',

        in_array(
            $recipeE,
            getRecipeIds($finalPopular),
            true
        )
    );

    /*
    |--------------------------------------------------------------------------
    | 16. Model and service consistency
    |--------------------------------------------------------------------------
    */

    echo "\nMODEL AND SERVICE CONSISTENCY\n";
    echo "----------------------------------------\n";

    $modelHighest = getRecords(
        $statistics->getHighestRatedRecipes(
            10,
            3
        )
    );

    $serviceHighest = getRecords(
        $service->getHighestRatedRecipes(
            10,
            3
        )
    );

    check(
        'Highest-rated model and service agree',

        getRecipeIds($modelHighest) ===
            getRecipeIds($serviceHighest)
    );

    $modelPopular = getRecords(
        $statistics->getMostRatedRecipes(
            10,
            1
        )
    );

    $servicePopular = getRecords(
        $service->getMostRatedRecipes(
            10,
            1
        )
    );

    check(
        'Most-rated model and service agree',

        getRecipeIds($modelPopular) ===
            getRecipeIds($servicePopular)
    );

    $modelUnrated = getRecords(
        $statistics->getUnratedRecipes(10)
    );

    $serviceUnrated = getRecords(
        $service->getUnratedRecipes(10)
    );

    check(
        'Unrated model and service agree',

        getRecipeIds($modelUnrated) ===
            getRecipeIds($serviceUnrated)
    );

    /*
    |--------------------------------------------------------------------------
    | 17. Invalid parameters
    |--------------------------------------------------------------------------
    */

    echo "\nINVALID PARAMETERS\n";
    echo "----------------------------------------\n";

    expectRejection(
        'Highest-rated zero limit rejected',

        fn() => $service
            ->getHighestRatedRecipes(0, 3)
    );

    expectRejection(
        'Highest-rated negative limit rejected',

        fn() => $service
            ->getHighestRatedRecipes(-1, 3)
    );

    expectRejection(
        'Highest-rated excessive limit rejected',

        fn() => $service
            ->getHighestRatedRecipes(101, 3)
    );

    expectRejection(
        'Highest-rated zero minimum rejected',

        fn() => $service
            ->getHighestRatedRecipes(10, 0)
    );

    expectRejection(
        'Most-rated zero limit rejected',

        fn() => $service
            ->getMostRatedRecipes(0, 1)
    );

    expectRejection(
        'Most-rated excessive limit rejected',

        fn() => $service
            ->getMostRatedRecipes(101, 1)
    );

    expectRejection(
        'Most-rated negative minimum rejected',

        fn() => $service
            ->getMostRatedRecipes(10, -1)
    );

    expectRejection(
        'Unrated zero limit rejected',

        fn() => $service
            ->getUnratedRecipes(0)
    );

    expectRejection(
        'Unrated excessive limit rejected',

        fn() => $service
            ->getUnratedRecipes(101)
    );

    /*
    |--------------------------------------------------------------------------
    | 18. Public access remains available
    |--------------------------------------------------------------------------
    */

    check(
        'Ranking retrieval does not require login',

        !Session::isLoggedIn()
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
    | 19. Cleanup temporary records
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
                    "Temporary ratings for {$user['id']} removed",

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
echo "RECIPE RANKING TEST RESULTS\n";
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
