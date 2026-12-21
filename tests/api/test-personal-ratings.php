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

    $email = 'rating.personal.' .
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
| Retrieve records from paginated response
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

/*
|--------------------------------------------------------------------------
| Retrieve pagination metadata
|--------------------------------------------------------------------------
*/

function getPagination(array $result): array
{
    if (
        !isset($result['pagination']) ||
        !is_array($result['pagination'])
    ) {

        throw new RuntimeException(
            'Expected pagination metadata missing.'
        );
    }

    return $result['pagination'];
}

/*
|--------------------------------------------------------------------------
| Retrieve rating ID from database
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
            'Expected test rating not found.'
        );
    }

    return (int) $id;
}

/*
|--------------------------------------------------------------------------
| Verify personal rating ownership
|--------------------------------------------------------------------------
*/

function checkOwnership(
    PDO $pdo,
    array $records,
    int $expectedUserId,
    string $label
): void {

    $valid = true;

    $statement = $pdo->prepare("
        SELECT user_id
        FROM ratings_reviews
        WHERE id = ?
    ");

    foreach ($records as $record) {

        if (!isset($record['id'])) {

            $valid = false;
            continue;
        }

        $statement->execute([
            $record['id']
        ]);

        $owner = $statement->fetchColumn();

        if (
            $owner === false ||
            (int) $owner !== $expectedUserId
        ) {

            $valid = false;
        }
    }

    check($label, $valid);
}

/*
|--------------------------------------------------------------------------
| Verify sensitive information is not exposed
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
        'reviewer_email',
        'session_id',
        'csrf_token',
        'role'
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
echo "PERSONAL RATING HISTORY TESTS\n";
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
    | 1. Retrieve existing recipes
    |--------------------------------------------------------------------------
    */

    $recipes = $pdo->query("
        SELECT id, title
        FROM recipes
        ORDER BY id ASC
        LIMIT 5
    ")->fetchAll(PDO::FETCH_ASSOC);

    if (count($recipes) < 5) {

        throw new RuntimeException(
            'At least five recipes are required.'
        );
    }

    $recipeIds = array_map(
        'intval',
        array_column($recipes, 'id')
    );

    check(
        'Five existing recipes available',
        count($recipeIds) === 5
    );

    $service = new RatingReviewService();

    /*
    |--------------------------------------------------------------------------
    | 2. Guest access protection
    |--------------------------------------------------------------------------
    */

    echo "\nGUEST ACCESS PROTECTION\n";
    echo "----------------------------------------\n";

    Session::logout();

    expectRejection(
        'Guest cannot retrieve personal ratings',

        fn() => $service->getMyRatings(
            1, 10, 'newest'
        ),

        AuthenticationException::class
    );

    expectRejection(
        'Guest cannot retrieve personal rating count',

        fn() => $service->getMyRatingCount(),

        AuthenticationException::class
    );

    expectRejection(
        'Guest cannot retrieve personal recipe rating',

        fn() => $service->getMyRating(
            $recipeIds[0]
        ),

        AuthenticationException::class
    );

    expectRejection(
        'Guest cannot retrieve personal rating status',

        fn() => $service->hasRated(
            $recipeIds[0]
        ),

        AuthenticationException::class
    );

    /*
    |--------------------------------------------------------------------------
    | 3. Create temporary users
    |--------------------------------------------------------------------------
    */

    $userA = createTestUser(
        $pdo,
        'Temporary Personal User A'
    );

    $userB = createTestUser(
        $pdo,
        'Temporary Personal User B'
    );

    $admin = createTestUser(
        $pdo,
        'Temporary Personal Admin',
        'admin'
    );

    check(
        'Three temporary accounts created',
        count($testUsers) === 3
    );

    /*
    |--------------------------------------------------------------------------
    | 4. Empty personal history
    |--------------------------------------------------------------------------
    */

    echo "\nEMPTY PERSONAL HISTORY\n";
    echo "----------------------------------------\n";

    loginAs($userA);

    $empty = $service->getMyRatings(
        1, 10, 'newest'
    );

    check(
        'New user has empty rating history',
        getRecords($empty) === []
    );

    check(
        'New user has zero ratings',
        $service->getMyRatingCount() === 0
    );

    check(
        'New user pagination total equals zero',

        (int) (
            getPagination($empty)['total_records']
            ?? -1
        ) === 0
    );

    check(
        'Personal rating returns null before creation',

        $service->getMyRating(
            $recipeIds[0]
        ) === null
    );

    check(
        'Personal rating status initially false',

        $service->hasRated(
            $recipeIds[0]
        ) === false
    );

    /*
    |--------------------------------------------------------------------------
    | 5. Create four ratings for user A
    |--------------------------------------------------------------------------
    */

    echo "\nCREATE PERSONAL RATING HISTORY\n";
    echo "----------------------------------------\n";

    $fixtures = [
        [
            'rating' => 5,
            'review' => 'Excellent traditional recipe.'
        ],
        [
            'rating' => 3,
            'review' => 'Good recipe.'
        ],
        [
            'rating' => 4,
            'review' => null
        ],
        [
            'rating' => 2,
            'review' => 'Needs improvement.'
        ]
    ];

    $ratingIdsA = [];

    foreach ($fixtures as $index => $fixture) {

        $recipeId = $recipeIds[$index];

        $service->createRating([
            'recipe_id' => $recipeId,
            'rating' => $fixture['rating'],
            'review' => $fixture['review']
        ]);

        $ratingId = getRatingId(
            $pdo,
            $userA['id'],
            $recipeId
        );

        $ratingIdsA[] = $ratingId;

        /*
         * Set distinct timestamps for
         * deterministic chronological sorting.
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
            $userA['id']
        ]);
    }

    check(
        'Four personal ratings created',
        count($ratingIdsA) === 4
    );

    check(
        'Personal rating count equals four',
        $service->getMyRatingCount() === 4
    );

    /*
    |--------------------------------------------------------------------------
    | 6. Retrieve complete personal history
    |--------------------------------------------------------------------------
    */

    echo "\nPERSONAL HISTORY RETRIEVAL\n";
    echo "----------------------------------------\n";

    $history = $service->getMyRatings(
        1, 10, 'newest'
    );

    $records = getRecords($history);

    check(
        'Personal history contains four ratings',
        count($records) === 4
    );

    checkOwnership(
        $pdo,
        $records,
        $userA['id'],
        'Every personal rating belongs to user A'
    );

    checkPrivacy(
        $records,
        'Personal history exposes no sensitive fields'
    );

    check(
        'Personal history total records equals four',

        (int) (
            getPagination($history)['total_records']
            ?? -1
        ) === 4
    );

    /*
    |--------------------------------------------------------------------------
    | 7. Verify recipe metadata
    |--------------------------------------------------------------------------
    */

    echo "\nRECIPE METADATA\n";
    echo "----------------------------------------\n";

    $recipeTitles = [];

    foreach ($recipes as $recipe) {

        $recipeTitles[(int) $recipe['id']] =
            $recipe['title'];
    }

    foreach ($records as $index => $record) {

        $requiredFields = [
            'id',
            'recipe_id',
            'recipe_title',
            'recipe_image',
            'category',
            'dietary_type',
            'rating',
            'review',
            'created_at',
            'updated_at'
        ];

        foreach ($requiredFields as $field) {

            check(
                "Record {$index} contains {$field}",

                array_key_exists(
                    $field,
                    $record
                )
            );
        }

        $recipeId = (int) (
            $record['recipe_id'] ?? 0
        );

        check(
            "Record {$index} has correct recipe title",

            isset($recipeTitles[$recipeId]) &&

            ($record['recipe_title'] ?? null)
                === $recipeTitles[$recipeId]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 8. Retrieve individual personal ratings
    |--------------------------------------------------------------------------
    */

    echo "\nINDIVIDUAL PERSONAL RATINGS\n";
    echo "----------------------------------------\n";

    foreach ($fixtures as $index => $fixture) {

        $recipeId = $recipeIds[$index];

        $personal = $service->getMyRating(
            $recipeId
        );

        check(
            "Personal rating {$index} exists",
            is_array($personal)
        );

        check(
            "Personal rating {$index} value correct",

            (int) ($personal['rating'] ?? 0)
                === $fixture['rating']
        );

        check(
            "Personal rating {$index} review correct",

            is_array($personal) &&

            array_key_exists('review', $personal) &&

            $personal['review']
                === $fixture['review']
        );

        check(
            "Personal rating {$index} status true",

            $service->hasRated($recipeId)
                === true
        );

        check(
            "Personal rating {$index} identity correct",

            (int) ($personal['id'] ?? 0)
                === $ratingIdsA[$index]
        );
    }

    check(
        'Fifth recipe personal rating returns null',

        $service->getMyRating(
            $recipeIds[4]
        ) === null
    );

    check(
        'Fifth recipe personal rating status false',

        $service->hasRated(
            $recipeIds[4]
        ) === false
    );

    /*
    |--------------------------------------------------------------------------
    | 9. Pagination
    |--------------------------------------------------------------------------
    */

    echo "\nPERSONAL HISTORY PAGINATION\n";
    echo "----------------------------------------\n";

    $pageOne = $service->getMyRatings(
        1, 2, 'newest'
    );

    $pageTwo = $service->getMyRatings(
        2, 2, 'newest'
    );

    $firstRecords = getRecords($pageOne);

    $secondRecords = getRecords($pageTwo);

    check(
        'First page contains two ratings',
        count($firstRecords) === 2
    );

    check(
        'Second page contains two ratings',
        count($secondRecords) === 2
    );

    $firstPagination = getPagination($pageOne);

    $secondPagination = getPagination($pageTwo);

    check(
        'Total pages equals two',

        (int) (
            $firstPagination['total_pages']
            ?? 0
        ) === 2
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
        'Second page has no next page',

        ($secondPagination['has_next'] ?? null)
            === false
    );

    check(
        'Second page has previous page',

        ($secondPagination['has_previous'] ?? null)
            === true
    );

    $combinedIds = array_map(
        'intval',
        array_column(
            array_merge(
                $firstRecords,
                $secondRecords
            ),
            'id'
        )
    );

    check(
        'No duplicate ratings across pages',

        count(array_unique($combinedIds)) === 4
    );

    $expectedIds = $ratingIdsA;

    sort($expectedIds);
    sort($combinedIds);

    check(
        'Pagination includes all four personal ratings',

        $combinedIds === $expectedIds
    );

    $outOfRange = $service->getMyRatings(
        3, 2, 'newest'
    );

    check(
        'Out-of-range page returns empty records',

        getRecords($outOfRange) === []
    );

    /*
    |--------------------------------------------------------------------------
    | 10. Sorting
    |--------------------------------------------------------------------------
    */

    echo "\nPERSONAL HISTORY SORTING\n";
    echo "----------------------------------------\n";

    $newest = getRecords(
        $service->getMyRatings(
            1, 10, 'newest'
        )
    );

    $oldest = getRecords(
        $service->getMyRatings(
            1, 10, 'oldest'
        )
    );

    $highest = getRecords(
        $service->getMyRatings(
            1, 10, 'highest'
        )
    );

    $lowest = getRecords(
        $service->getMyRatings(
            1, 10, 'lowest'
        )
    );

    check(
        'Newest sorting correct',

        array_map(
            'intval',
            array_column($newest, 'id')
        ) === array_reverse($ratingIdsA)
    );

    check(
        'Oldest sorting correct',

        array_map(
            'intval',
            array_column($oldest, 'id')
        ) === $ratingIdsA
    );

    check(
        'Highest rating sorting correct',

        array_map(
            'intval',
            array_column($highest, 'rating')
        ) === [5, 4, 3, 2]
    );

    check(
        'Lowest rating sorting correct',

        array_map(
            'intval',
            array_column($lowest, 'rating')
        ) === [2, 3, 4, 5]
    );

    /*
    |--------------------------------------------------------------------------
    | 11. User B isolation
    |--------------------------------------------------------------------------
    */

    echo "\nMULTI-USER ISOLATION\n";
    echo "----------------------------------------\n";

    loginAs($userB);

    check(
        'User B initially has zero ratings',
        $service->getMyRatingCount() === 0
    );

    check(
        'User B cannot see user A history',

        getRecords(
            $service->getMyRatings(
                1, 10, 'newest'
            )
        ) === []
    );

    check(
        'User B cannot retrieve user A personal rating',

        $service->getMyRating(
            $recipeIds[0]
        ) === null
    );

    check(
        'User A rating does not affect user B status',

        $service->hasRated(
            $recipeIds[0]
        ) === false
    );

    $service->createRating([
        'recipe_id' => $recipeIds[0],
        'rating' => 1,
        'review' => 'Independent user B review.'
    ]);

    $service->createRating([
        'recipe_id' => $recipeIds[4],
        'rating' => 5
    ]);

    check(
        'User B has exactly two ratings',

        $service->getMyRatingCount() === 2
    );

    $historyB = getRecords(
        $service->getMyRatings(
            1, 10, 'newest'
        )
    );

    check(
        'User B history contains two records',
        count($historyB) === 2
    );

    checkOwnership(
        $pdo,
        $historyB,
        $userB['id'],
        'Every user B rating belongs to user B'
    );

    $personalB = $service->getMyRating(
        $recipeIds[0]
    );

    check(
        'User B retrieves own one-star rating',

        (int) ($personalB['rating'] ?? 0) === 1
    );

    /*
    |--------------------------------------------------------------------------
    | 12. Administrator isolation
    |--------------------------------------------------------------------------
    */

    echo "\nADMINISTRATOR PERSONAL HISTORY\n";
    echo "----------------------------------------\n";

    loginAs($admin);

    check(
        'Admin personal history initially empty',

        getRecords(
            $service->getMyRatings(
                1, 10, 'newest'
            )
        ) === []
    );

    check(
        'Admin personal rating count initially zero',

        $service->getMyRatingCount() === 0
    );

    check(
        'Admin cannot retrieve other user personal rating',

        $service->getMyRating(
            $recipeIds[0]
        ) === null
    );

    $service->createRating([
        'recipe_id' => $recipeIds[0],
        'rating' => 4,
        'review' => 'Administrator personal review.'
    ]);

    $adminHistory = getRecords(
        $service->getMyRatings(
            1, 10, 'newest'
        )
    );

    check(
        'Admin personal history contains one rating',

        count($adminHistory) === 1
    );

    checkOwnership(
        $pdo,
        $adminHistory,
        $admin['id'],
        'Admin history contains only own rating'
    );

    /*
    |--------------------------------------------------------------------------
    | 13. Return to user A
    |--------------------------------------------------------------------------
    */

    loginAs($userA);

    check(
        'User A rating count remains four',

        $service->getMyRatingCount() === 4
    );

    $personalA = $service->getMyRating(
        $recipeIds[0]
    );

    check(
        'User A original five-star rating preserved',

        (int) ($personalA['rating'] ?? 0) === 5
    );

    check(
        'User B fifth-recipe rating remains isolated',

        $service->hasRated(
            $recipeIds[4]
        ) === false
    );

    /*
    |--------------------------------------------------------------------------
    | 14. Update reflected in personal history
    |--------------------------------------------------------------------------
    */

    echo "\nPERSONAL HISTORY AFTER UPDATE\n";
    echo "----------------------------------------\n";

    $service->updateRating([
        'rating_review_id' => $ratingIdsA[0],
        'rating' => 4,
        'review' => 'Updated personal review.'
    ]);

    $updated = $service->getMyRating(
        $recipeIds[0]
    );

    check(
        'Updated star rating reflected in history',

        (int) ($updated['rating'] ?? 0) === 4
    );

    check(
        'Updated written review reflected in history',

        ($updated['review'] ?? null)
            === 'Updated personal review.'
    );

    check(
        'Rating count unchanged after update',

        $service->getMyRatingCount() === 4
    );

    /*
    |--------------------------------------------------------------------------
    | 15. Deletion reflected in personal history
    |--------------------------------------------------------------------------
    */

    echo "\nPERSONAL HISTORY AFTER DELETION\n";
    echo "----------------------------------------\n";

    $service->deleteRating([
        'rating_review_id' => $ratingIdsA[0]
    ]);

    check(
        'Personal rating count decreased to three',

        $service->getMyRatingCount() === 3
    );

    check(
        'Deleted personal rating returns null',

        $service->getMyRating(
            $recipeIds[0]
        ) === null
    );

    check(
        'Deleted personal rating status false',

        $service->hasRated(
            $recipeIds[0]
        ) === false
    );

    $remaining = getRecords(
        $service->getMyRatings(
            1, 10, 'newest'
        )
    );

    check(
        'Personal history contains three remaining ratings',

        count($remaining) === 3
    );

    check(
        'Deleted rating absent from history',

        !in_array(
            $ratingIdsA[0],
            array_map(
                'intval',
                array_column($remaining, 'id')
            ),
            true
        )
    );

    /*
    |--------------------------------------------------------------------------
    | 16. Invalid retrieval parameters
    |--------------------------------------------------------------------------
    */

    echo "\nINVALID PARAMETERS\n";
    echo "----------------------------------------\n";

    expectRejection(
        'Zero page rejected',

        fn() => $service->getMyRatings(
            0, 10, 'newest'
        ),

        InvalidArgumentException::class
    );

    expectRejection(
        'Negative page rejected',

        fn() => $service->getMyRatings(
            -1, 10, 'newest'
        ),

        InvalidArgumentException::class
    );

    expectRejection(
        'Excessive page rejected',

        fn() => $service->getMyRatings(
            100001, 10, 'newest'
        ),

        InvalidArgumentException::class
    );

    expectRejection(
        'Zero limit rejected',

        fn() => $service->getMyRatings(
            1, 0, 'newest'
        ),

        InvalidArgumentException::class
    );

    expectRejection(
        'Excessive limit rejected',

        fn() => $service->getMyRatings(
            1, 101, 'newest'
        ),

        InvalidArgumentException::class
    );

    expectRejection(
        'Invalid sort rejected',

        fn() => $service->getMyRatings(
            1, 10, 'invalid'
        ),

        InvalidArgumentException::class
    );

    expectRejection(
        'Invalid personal recipe ID rejected',

        fn() => $service->getMyRating(0),

        InvalidArgumentException::class
    );

    expectRejection(
        'Invalid status recipe ID rejected',

        fn() => $service->hasRated(0),

        InvalidArgumentException::class
    );

    /*
    |--------------------------------------------------------------------------
    | 17. Verify other users remain unaffected
    |--------------------------------------------------------------------------
    */

    loginAs($userB);

    check(
        'User B still has two ratings',

        $service->getMyRatingCount() === 2
    );

    check(
        'User B rating remains available',

        $service->hasRated(
            $recipeIds[0]
        ) === true
    );

    loginAs($admin);

    check(
        'Admin still has one personal rating',

        $service->getMyRatingCount() === 1
    );

    /*
    |--------------------------------------------------------------------------
    | 18. Logout protection
    |--------------------------------------------------------------------------
    */

    echo "\nLOGOUT PROTECTION\n";
    echo "----------------------------------------\n";

    Session::logout();

    expectRejection(
        'Personal history blocked after logout',

        fn() => $service->getMyRatings(
            1, 10, 'newest'
        ),

        AuthenticationException::class
    );

    expectRejection(
        'Personal count blocked after logout',

        fn() => $service->getMyRatingCount(),

        AuthenticationException::class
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
    | 19. Cleanup temporary users and ratings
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
echo "PERSONAL RATING HISTORY RESULTS\n";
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
