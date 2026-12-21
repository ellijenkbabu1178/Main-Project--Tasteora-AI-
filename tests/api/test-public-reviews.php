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
| Expected rejection helper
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
    string $name
): array {

    global $testUsers;

    $email = 'rating.public.' .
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
| Create isolated temporary recipe
|--------------------------------------------------------------------------
*/

function createTestRecipe(PDO $pdo): int
{
    global $testRecipes;

    $title = 'Temporary Public Review Test ' .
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
            'Temporary testing recipe.',
            'Temporary testing instructions.',
            10,
            15,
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
| Validate paginated response structure
|--------------------------------------------------------------------------
*/

function getRecords(array $result): array
{
    if (
        !isset($result['records']) ||
        !is_array($result['records'])
    ) {

        throw new RuntimeException(
            'Expected records array missing. Keys: ' .
            implode(', ', array_keys($result))
        );
    }

    return $result['records'];
}

function getPagination(array $result): array
{
    if (
        !isset($result['pagination']) ||
        !is_array($result['pagination'])
    ) {

        throw new RuntimeException(
            'Expected pagination array missing.'
        );
    }

    return $result['pagination'];
}

/*
|--------------------------------------------------------------------------
| Check public reviewer privacy
|--------------------------------------------------------------------------
*/

function checkPrivacy(
    array $records,
    string $label
): void {

    $privateFields = [
        'user_id',
        'email',
        'user_email',
        'reviewer_email',
        'password',
        'password_hash',
        'role',
        'session_id',
        'csrf_token'
    ];

    $safe = true;

    foreach ($records as $record) {

        foreach ($privateFields as $field) {

            if (array_key_exists($field, $record)) {

                $safe = false;

                echo "Exposed field: {$field}\n";
            }
        }
    }

    check($label, $safe);
}

/*
|--------------------------------------------------------------------------
| Start tests
|--------------------------------------------------------------------------
*/

ob_start();

echo "========================================\n";
echo "PUBLIC RECIPE REVIEW TESTS\n";
echo "========================================\n";

try {

    Session::start();

    $pdo = getDatabaseConnection();

    $baseline = snapshot($pdo);

    check(
        'Database connection established',
        $pdo instanceof PDO
    );

    /*
    |--------------------------------------------------------------------------
    | 1. Create isolated recipes
    |--------------------------------------------------------------------------
    */

    $recipeId = createTestRecipe($pdo);

    $unratedRecipeId = createTestRecipe($pdo);

    check(
        'Two isolated test recipes created',
        $recipeId !== $unratedRecipeId
    );

    $service = new RatingReviewService();

    /*
    |--------------------------------------------------------------------------
    | 2. Prepare six independent reviewers
    |--------------------------------------------------------------------------
    */

    $fixtures = [

        [
            'name' => 'Public Reviewer A',
            'rating' => 5,
            'review' => 'Excellent Kerala recipe.'
        ],

        [
            'name' => 'Public Reviewer B',
            'rating' => 4,
            'review' => 'Very good recipe.'
        ],

        [
            'name' => 'Public Reviewer C',
            'rating' => 3,
            'review' => 'Good but needs more coconut.'
        ],

        [
            'name' => 'Public Reviewer D',
            'rating' => 5,
            'review' => null
        ],

        [
            'name' => 'Public Reviewer E',
            'rating' => 2,
            'review' => 'Needs improvement.'
        ],

        [
            'name' => 'Public Reviewer F',
            'rating' => 1,
            'review' => null
        ]
    ];

    $createdIds = [];

    foreach ($fixtures as $index => $fixture) {

        $user = createTestUser(
            $pdo,
            $fixture['name']
        );

        Session::logout();

        Session::login($user);

        $service->createRating([
            'recipe_id' => $recipeId,
            'rating' => $fixture['rating'],
            'review' => $fixture['review']
        ]);

        $statement = $pdo->prepare("
            SELECT id
            FROM ratings_reviews
            WHERE user_id = ?
              AND recipe_id = ?
        ");

        $statement->execute([
            $user['id'],
            $recipeId
        ]);

        $id = $statement->fetchColumn();

        if ($id === false) {

            throw new RuntimeException(
                'Temporary rating not found.'
            );
        }

        $ratingId = (int) $id;

        $createdIds[] = $ratingId;

        /*
         * Assign distinct timestamps to make
         * chronological sorting deterministic.
         */

        $timestamp = gmdate(
            'Y-m-d H:i:s',
            time() - (600 - $index * 60)
        );

        $statement = $pdo->prepare("
            UPDATE ratings_reviews
            SET created_at = ?
            WHERE id = ?
              AND user_id = ?
        ");

        $statement->execute([
            $timestamp,
            $ratingId,
            $user['id']
        ]);
    }

    check(
        'Six temporary users created',
        count($testUsers) === 6
    );

    check(
        'Six independent ratings created',
        count($createdIds) === 6
    );

    /*
    |--------------------------------------------------------------------------
    | 3. Guest access
    |--------------------------------------------------------------------------
    */

    echo "\nPUBLIC GUEST ACCESS\n";
    echo "----------------------------------------\n";

    Session::logout();

    check(
        'No authenticated user session',
        !Session::isLoggedIn()
    );

    $result = $service->getRecipeReviews(
        $recipeId,
        1,
        10,
        'newest',
        null,
        false
    );

    $records = getRecords($result);

    $pagination = getPagination($result);

    check(
        'Guest can retrieve recipe reviews',
        is_array($result)
    );

    check(
        'All six ratings returned',
        count($records) === 6
    );

    check(
        'Total record count equals six',
        (int) ($pagination['total_records'] ?? -1)
            === 6
    );

    checkPrivacy(
        $records,
        'Public reviews contain no private account fields'
    );

    /*
    |--------------------------------------------------------------------------
    | 4. Verify public review fields
    |--------------------------------------------------------------------------
    */

    echo "\nPUBLIC RESPONSE STRUCTURE\n";
    echo "----------------------------------------\n";

    $requiredFields = [
        'id',
        'recipe_id',
        'reviewer_name',
        'rating',
        'review',
        'created_at',
        'updated_at'
    ];

    foreach ($records as $index => $record) {

        foreach ($requiredFields as $field) {

            check(
                "Record {$index} contains {$field}",
                array_key_exists($field, $record)
            );
        }

        check(
            "Record {$index} belongs to test recipe",
            (int) ($record['recipe_id'] ?? 0)
                === $recipeId
        );

        check(
            "Record {$index} has valid rating",
            in_array(
                (int) ($record['rating'] ?? 0),
                [1, 2, 3, 4, 5],
                true
            )
        );

        check(
            "Record {$index} has reviewer display name",
            !empty($record['reviewer_name'])
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 5. Pagination
    |--------------------------------------------------------------------------
    */

    echo "\nPAGINATION\n";
    echo "----------------------------------------\n";

    $pageOne = $service->getRecipeReviews(
        $recipeId,
        1,
        2,
        'newest'
    );

    $pageTwo = $service->getRecipeReviews(
        $recipeId,
        2,
        2,
        'newest'
    );

    $pageThree = $service->getRecipeReviews(
        $recipeId,
        3,
        2,
        'newest'
    );

    $firstRecords = getRecords($pageOne);
    $secondRecords = getRecords($pageTwo);
    $thirdRecords = getRecords($pageThree);

    check(
        'First page contains two records',
        count($firstRecords) === 2
    );

    check(
        'Second page contains two records',
        count($secondRecords) === 2
    );

    check(
        'Third page contains two records',
        count($thirdRecords) === 2
    );

    $firstPagination = getPagination($pageOne);

    $lastPagination = getPagination($pageThree);

    check(
        'Total pages equals three',
        (int) ($firstPagination['total_pages'] ?? 0)
            === 3
    );

    check(
        'First page has next page',
        ($firstPagination['has_next'] ?? null)
            === true
    );

    check(
        'First page has no previous page',
        ($firstPagination['has_previous'] ?? null)
            === false
    );

    check(
        'Last page has no next page',
        ($lastPagination['has_next'] ?? null)
            === false
    );

    check(
        'Last page has previous page',
        ($lastPagination['has_previous'] ?? null)
            === true
    );

    $combined = array_merge(
        $firstRecords,
        $secondRecords,
        $thirdRecords
    );

    $combinedIds = array_map(
        'intval',
        array_column($combined, 'id')
    );

    check(
        'No duplicate records across pages',
        count(array_unique($combinedIds)) === 6
    );

    $expectedIds = $createdIds;

    sort($expectedIds);
    sort($combinedIds);

    check(
        'Pagination returns every expected rating',
        $combinedIds === $expectedIds
    );

    $outOfRange = $service->getRecipeReviews(
        $recipeId,
        4,
        2,
        'newest'
    );

    check(
        'Out-of-range page returns empty records',
        getRecords($outOfRange) === []
    );

    /*
    |--------------------------------------------------------------------------
    | 6. Rating filters
    |--------------------------------------------------------------------------
    */

    echo "\nSTAR RATING FILTERS\n";
    echo "----------------------------------------\n";

    $expectedCounts = [
        5 => 2,
        4 => 1,
        3 => 1,
        2 => 1,
        1 => 1
    ];

    foreach ($expectedCounts as $stars => $count) {

        $filtered = $service->getRecipeReviews(
            $recipeId,
            1,
            10,
            'newest',
            $stars,
            false
        );

        $filteredRecords = getRecords($filtered);

        check(
            "{$stars}-star filter returns correct count",
            count($filteredRecords) === $count
        );

        $allMatch = true;

        foreach ($filteredRecords as $record) {

            if ((int) $record['rating'] !== $stars) {

                $allMatch = false;
            }
        }

        check(
            "{$stars}-star filter returns matching ratings",
            $allMatch
        );

        check(
            "{$stars}-star pagination count correct",
            (int) (
                getPagination($filtered)['total_records']
                ?? -1
            ) === $count
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 7. Written reviews only
    |--------------------------------------------------------------------------
    */

    echo "\nWRITTEN REVIEW FILTER\n";
    echo "----------------------------------------\n";

    $written = $service->getRecipeReviews(
        $recipeId,
        1,
        10,
        'newest',
        null,
        true
    );

    $writtenRecords = getRecords($written);

    check(
        'Four written reviews returned',
        count($writtenRecords) === 4
    );

    $allWritten = true;

    foreach ($writtenRecords as $record) {

        if (
            !is_string($record['review']) ||
            trim($record['review']) === ''
        ) {

            $allWritten = false;
        }
    }

    check(
        'All written reviews contain text',
        $allWritten
    );

    $combinedFilter = $service->getRecipeReviews(
        $recipeId,
        1,
        10,
        'newest',
        5,
        true
    );

    $combinedRecords = getRecords(
        $combinedFilter
    );

    check(
        'Combined filter returns one written five-star review',
        count($combinedRecords) === 1
    );

    check(
        'Combined filter returns correct rating',
        (int) ($combinedRecords[0]['rating'] ?? 0)
            === 5
    );

    /*
    |--------------------------------------------------------------------------
    | 8. Chronological sorting
    |--------------------------------------------------------------------------
    */

    echo "\nSORTING TESTS\n";
    echo "----------------------------------------\n";

    $newest = getRecords(
        $service->getRecipeReviews(
            $recipeId,
            1,
            10,
            'newest'
        )
    );

    $oldest = getRecords(
        $service->getRecipeReviews(
            $recipeId,
            1,
            10,
            'oldest'
        )
    );

    $newestIds = array_map(
        'intval',
        array_column($newest, 'id')
    );

    $oldestIds = array_map(
        'intval',
        array_column($oldest, 'id')
    );

    check(
        'Newest sorting returns latest review first',
        $newestIds === array_reverse($createdIds)
    );

    check(
        'Oldest sorting returns earliest review first',
        $oldestIds === $createdIds
    );

    /*
    |--------------------------------------------------------------------------
    | 9. Star rating sorting
    |--------------------------------------------------------------------------
    */

    $highest = getRecords(
        $service->getRecipeReviews(
            $recipeId,
            1,
            10,
            'highest'
        )
    );

    $lowest = getRecords(
        $service->getRecipeReviews(
            $recipeId,
            1,
            10,
            'lowest'
        )
    );

    $highestRatings = array_map(
        'intval',
        array_column($highest, 'rating')
    );

    $lowestRatings = array_map(
        'intval',
        array_column($lowest, 'rating')
    );

    check(
        'Highest sorting correct',
        $highestRatings === [5, 5, 4, 3, 2, 1]
    );

    check(
        'Lowest sorting correct',
        $lowestRatings === [1, 2, 3, 4, 5, 5]
    );

    /*
    |--------------------------------------------------------------------------
    | 10. Recipe without ratings
    |--------------------------------------------------------------------------
    */

    echo "\nUNRATED RECIPE\n";
    echo "----------------------------------------\n";

    $empty = $service->getRecipeReviews(
        $unratedRecipeId,
        1,
        10,
        'newest'
    );

    check(
        'Unrated recipe returns empty records',
        getRecords($empty) === []
    );

    check(
        'Unrated recipe total count equals zero',
        (int) (
            getPagination($empty)['total_records']
            ?? -1
        ) === 0
    );

    /*
    |--------------------------------------------------------------------------
    | 11. Recent public reviews
    |--------------------------------------------------------------------------
    */

    echo "\nRECENT PUBLIC REVIEWS\n";
    echo "----------------------------------------\n";

    $recent = $service->getRecentReviews(5);

    check(
        'Guest can retrieve recent reviews',
        is_array($recent)
    );

    /*
     * Support either a direct record list or
     * an envelope containing records.
     */

    $recentRecords = isset($recent['records'])
        ? getRecords($recent)
        : $recent;

    check(
        'Recent reviews respect requested limit',
        count($recentRecords) <= 5
    );

    check(
        'Recent reviews are not empty',
        count($recentRecords) > 0
    );

    checkPrivacy(
        $recentRecords,
        'Recent reviews contain no private account fields'
    );

    $recentWrittenOnly = true;

    foreach ($recentRecords as $record) {

        if (
            !is_string($record['review'] ?? null) ||
            trim($record['review']) === ''
        ) {

            $recentWrittenOnly = false;
        }
    }

    check(
        'Recent reviews contain written content',
        $recentWrittenOnly
    );

    /*
    |--------------------------------------------------------------------------
    | 12. Invalid retrieval parameters
    |--------------------------------------------------------------------------
    */

    echo "\nINVALID PARAMETERS\n";
    echo "----------------------------------------\n";

    expectRejection(
        'Invalid recipe ID rejected',
        fn() => $service->getRecipeReviews(0)
    );

    expectRejection(
        'Zero page rejected',
        fn() => $service->getRecipeReviews(
            $recipeId, 0, 10
        )
    );

    expectRejection(
        'Zero limit rejected',
        fn() => $service->getRecipeReviews(
            $recipeId, 1, 0
        )
    );

    expectRejection(
        'Excessive limit rejected',
        fn() => $service->getRecipeReviews(
            $recipeId, 1, 101
        )
    );

    expectRejection(
        'Invalid sort rejected',
        fn() => $service->getRecipeReviews(
            $recipeId, 1, 10, 'invalid'
        )
    );

    expectRejection(
        'Zero star filter rejected',
        fn() => $service->getRecipeReviews(
            $recipeId, 1, 10, 'newest', 0
        )
    );

    expectRejection(
        'Six-star filter rejected',
        fn() => $service->getRecipeReviews(
            $recipeId, 1, 10, 'newest', 6
        )
    );

    expectRejection(
        'Invalid recent review limit rejected',
        fn() => $service->getRecentReviews(0)
    );

    /*
    |--------------------------------------------------------------------------
    | 13. Public retrieval is read-only
    |--------------------------------------------------------------------------
    */

    $statement = $pdo->prepare("
        SELECT COUNT(*)
        FROM ratings_reviews
        WHERE recipe_id = ?
    ");

    $statement->execute([$recipeId]);

    check(
        'Public retrieval preserved all six ratings',
        (int) $statement->fetchColumn() === 6
    );

    check(
        'Public retrieval requires no login',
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
    | 14. Cleanup temporary test data
    |--------------------------------------------------------------------------
    */

    echo "\nTEST DATA CLEANUP\n";
    echo "----------------------------------------\n";

    try {

        Session::logout();

    } catch (Throwable $exception) {

        check('Session cleanup completed', false);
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

                $statement = $pdo->prepare("
                    SELECT COUNT(*)
                    FROM ratings_reviews
                    WHERE recipe_id = ?
                ");

                $statement->execute([$id]);

                check(
                    "Temporary reviews for recipe {$id} removed",
                    (int) $statement->fetchColumn() === 0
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
| Final report
|--------------------------------------------------------------------------
*/

echo "\n";
echo "========================================\n";
echo "PUBLIC REVIEW TEST RESULTS\n";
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
