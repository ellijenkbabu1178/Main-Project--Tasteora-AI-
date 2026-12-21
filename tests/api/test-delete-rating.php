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
    '/../../backend/models/RatingReview.php';

require_once __DIR__ .
    '/../../backend/models/RatingStatistics.php';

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
    array $expectedExceptions
): void {

    try {

        $callback();

        check($label, false);

    } catch (Throwable $exception) {

        $expected = false;

        foreach ($expectedExceptions as $class) {

            if ($exception instanceof $class) {

                $expected = true;
                break;
            }
        }

        check($label, $expected);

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
| Create temporary test user
|--------------------------------------------------------------------------
*/

function createTestUser(
    PDO $pdo,
    string $name,
    string $role = 'user'
): array {

    global $testUsers;

    $email = 'rating.delete.' .
        bin2hex(random_bytes(12)) .
        '@example.com';

    $password = password_hash(
        bin2hex(random_bytes(24)),
        PASSWORD_BCRYPT
    );

    $statement = $pdo->prepare("
        INSERT INTO users
            (name, email, password, role)
        VALUES
            (:name, :email, :password, :role)
    ");

    $statement->execute([
        'name' => $name,
        'email' => $email,
        'password' => $password,
        'role' => $role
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
| Retrieve rating record
|--------------------------------------------------------------------------
*/

function getRating(
    PDO $pdo,
    int $ratingId
): ?array {

    $statement = $pdo->prepare("
        SELECT *
        FROM ratings_reviews
        WHERE id = ?
    ");

    $statement->execute([$ratingId]);

    $record = $statement->fetch(
        PDO::FETCH_ASSOC
    );

    return $record === false
        ? null
        : $record;
}

/*
|--------------------------------------------------------------------------
| Retrieve rating ID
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
| Calculate independent rating statistics
|--------------------------------------------------------------------------
*/

function calculateStatistics(
    PDO $pdo,
    int $recipeId
): array {

    $statement = $pdo->prepare("
        SELECT
            COUNT(*) AS total,
            COALESCE(SUM(rating), 0) AS rating_sum,
            AVG(rating) AS average_rating,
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
        'total' => (int) $record['total'],

        'rating_sum' =>
            (int) $record['rating_sum'],

        'average_rating' =>
            $record['average_rating'] === null
                ? null
                : (float) $record['average_rating'],

        'written_reviews' =>
            (int) $record['written_reviews']
    ];
}

/*
|--------------------------------------------------------------------------
| Start tests
|--------------------------------------------------------------------------
*/

ob_start();

echo "========================================\n";
echo "DELETE RATING AND REVIEW TESTS\n";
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
        SELECT id
        FROM recipes
        ORDER BY id ASC
        LIMIT 2
    ")->fetchAll(PDO::FETCH_COLUMN);

    if (count($recipes) < 2) {

        throw new RuntimeException(
            'At least two recipes are required.'
        );
    }

    $recipeOne = (int) $recipes[0];
    $recipeTwo = (int) $recipes[1];

    check(
        'Two existing recipes available',
        $recipeOne !== $recipeTwo
    );

    $originalStatistics = calculateStatistics(
        $pdo,
        $recipeOne
    );

    /*
    |--------------------------------------------------------------------------
    | 2. Create temporary accounts
    |--------------------------------------------------------------------------
    */

    $userA = createTestUser(
        $pdo,
        'Temporary Delete User A'
    );

    $userB = createTestUser(
        $pdo,
        'Temporary Delete User B'
    );

    $admin = createTestUser(
        $pdo,
        'Temporary Delete Admin',
        'admin'
    );

    check(
        'Three temporary accounts created',
        count($testUsers) === 3
    );

    $service = new RatingReviewService();

    /*
    |--------------------------------------------------------------------------
    | 3. Create ratings belonging to user A
    |--------------------------------------------------------------------------
    */

    Session::login($userA);

    $service->createRating([
        'recipe_id' => $recipeOne,
        'rating' => 5,
        'review' => 'Temporary review for deletion.'
    ]);

    $service->createRating([
        'recipe_id' => $recipeTwo,
        'rating' => 4
    ]);

    $ratingA = getRatingId(
        $pdo,
        $userA['id'],
        $recipeOne
    );

    $secondRatingA = getRatingId(
        $pdo,
        $userA['id'],
        $recipeTwo
    );

    check(
        'User A has two ratings',
        $service->getMyRatingCount() === 2
    );

    $originalRatingA = getRating(
        $pdo,
        $ratingA
    );

    $originalSecondRating = getRating(
        $pdo,
        $secondRatingA
    );

    check(
        'Rating with written review exists',
        $originalRatingA !== null &&
        $originalRatingA['review']
            === 'Temporary review for deletion.'
    );

    /*
    |--------------------------------------------------------------------------
    | 4. Create rating belonging to user B
    |--------------------------------------------------------------------------
    */

    Session::logout();

    Session::login($userB);

    $service->createRating([
        'recipe_id' => $recipeOne,
        'rating' => 3,
        'review' => 'User B independent review.'
    ]);

    $ratingB = getRatingId(
        $pdo,
        $userB['id'],
        $recipeOne
    );

    $originalRatingB = getRating(
        $pdo,
        $ratingB
    );

    check(
        'User B has one independent rating',
        $service->getMyRatingCount() === 1
    );

    $beforeDeletion = calculateStatistics(
        $pdo,
        $recipeOne
    );

    check(
        'Two temporary ratings added to recipe',
        $beforeDeletion['total']
            === $originalStatistics['total'] + 2
    );

    check(
        'Rating sum increased by eight',
        $beforeDeletion['rating_sum']
            === $originalStatistics['rating_sum'] + 8
    );

    /*
    |--------------------------------------------------------------------------
    | 5. Guest deletion protection
    |--------------------------------------------------------------------------
    */

    echo "\nGUEST ACCESS PROTECTION\n";
    echo "----------------------------------------\n";

    Session::logout();

    expectRejection(
        'Guest cannot delete rating',

        fn() => $service->deleteRating([
            'rating_review_id' => $ratingA
        ]),

        [AuthenticationException::class]
    );

    check(
        'Guest attempt preserved rating',
        getRating($pdo, $ratingA)
            === $originalRatingA
    );

    /*
    |--------------------------------------------------------------------------
    | 6. Other user deletion protection
    |--------------------------------------------------------------------------
    */

    echo "\nOWNERSHIP PROTECTION\n";
    echo "----------------------------------------\n";

    Session::login($userB);

    expectRejection(
        'User B cannot delete user A rating',

        fn() => $service->deleteRating([
            'rating_review_id' => $ratingA
        ]),

        [
            AuthorizationException::class,
            InvalidArgumentException::class,
            RuntimeException::class
        ]
    );

    check(
        'User A rating remains unchanged',
        getRating($pdo, $ratingA)
            === $originalRatingA
    );

    check(
        'User B own rating remains unchanged',
        getRating($pdo, $ratingB)
            === $originalRatingB
    );

    /*
    |--------------------------------------------------------------------------
    | 7. Administrator ownership protection
    |--------------------------------------------------------------------------
    */

    Session::logout();

    Session::login($admin);

    expectRejection(
        'Admin cannot delete another user rating',

        fn() => $service->deleteRating([
            'rating_review_id' => $ratingA
        ]),

        [
            AuthorizationException::class,
            InvalidArgumentException::class,
            RuntimeException::class
        ]
    );

    check(
        'Admin attempt preserved rating',
        getRating($pdo, $ratingA)
            === $originalRatingA
    );

    /*
    |--------------------------------------------------------------------------
    | 8. Invalid deletion payloads
    |--------------------------------------------------------------------------
    */

    echo "\nINVALID DELETION PAYLOADS\n";
    echo "----------------------------------------\n";

    Session::logout();

    Session::login($userA);

    $invalidCases = [

        'Missing rating ID rejected' => [],

        'Zero rating ID rejected' => [
            'rating_review_id' => 0
        ],

        'Negative rating ID rejected' => [
            'rating_review_id' => -1
        ],

        'Decimal rating ID rejected' => [
            'rating_review_id' => 1.5
        ],

        'Boolean rating ID rejected' => [
            'rating_review_id' => true
        ],

        'Null rating ID rejected' => [
            'rating_review_id' => null
        ],

        'Invalid string ID rejected' => [
            'rating_review_id' => 'invalid'
        ],

        'Array rating ID rejected' => [
            'rating_review_id' => [$ratingA]
        ],

        'Spoofed user ID rejected' => [
            'rating_review_id' => $ratingA,
            'user_id' => $userB['id']
        ],

        'Unknown field rejected' => [
            'rating_review_id' => $ratingA,
            'unknown_field' => 'invalid'
        ]
    ];

    foreach ($invalidCases as $label => $payload) {

        expectRejection(
            $label,

            fn() => $service->deleteRating(
                $payload
            ),

            [InvalidArgumentException::class]
        );
    }

    check(
        'Invalid requests preserved rating',
        getRating($pdo, $ratingA)
            === $originalRatingA
    );

    /*
    |--------------------------------------------------------------------------
    | 9. Nonexistent rating
    |--------------------------------------------------------------------------
    */

    $missingId = 2147483647;

    if (getRating($pdo, $missingId) !== null) {

        throw new RuntimeException(
            'Missing rating test ID already exists.'
        );
    }

    expectRejection(
        'Nonexistent rating deletion rejected',

        fn() => $service->deleteRating([
            'rating_review_id' => $missingId
        ]),

        [
            InvalidArgumentException::class,
            RuntimeException::class
        ]
    );

    /*
    |--------------------------------------------------------------------------
    | 10. Valid deletion
    |--------------------------------------------------------------------------
    */

    echo "\nVALID RATING DELETION\n";
    echo "----------------------------------------\n";

    $result = $service->deleteRating([
        'rating_review_id' => $ratingA
    ]);

    echo "Deletion response: " .
        json_encode(
            $result,
            JSON_UNESCAPED_UNICODE
        ) .
        PHP_EOL;

    check(
        'Rating record deleted',
        getRating($pdo, $ratingA) === null
    );

    check(
        'Personal rating status is false',
        $service->hasRated($recipeOne)
            === false
    );

    check(
        'Personal rating retrieval returns null',
        $service->getMyRating($recipeOne)
            === null
    );

    check(
        'Personal rating count decreased to one',
        $service->getMyRatingCount() === 1
    );

    check(
        'Second rating remains unchanged',
        getRating($pdo, $secondRatingA)
            === $originalSecondRating
    );

    check(
        'Other user rating remains unchanged',
        getRating($pdo, $ratingB)
            === $originalRatingB
    );

    /*
    |--------------------------------------------------------------------------
    | 11. Verify rating statistics recalculation
    |--------------------------------------------------------------------------
    */

    echo "\nRATING STATISTICS RECALCULATION\n";
    echo "----------------------------------------\n";

    $afterDeletion = calculateStatistics(
        $pdo,
        $recipeOne
    );

    check(
        'Total rating count decreased by one',
        $afterDeletion['total']
            === $beforeDeletion['total'] - 1
    );

    check(
        'Rating sum decreased by five',
        $afterDeletion['rating_sum']
            === $beforeDeletion['rating_sum'] - 5
    );

    check(
        'Written review count decreased by one',
        $afterDeletion['written_reviews']
            === $beforeDeletion['written_reviews'] - 1
    );

    $expectedAverage =

        $afterDeletion['rating_sum'] /
        $afterDeletion['total'];

    check(
        'Database average rating recalculated correctly',

        $afterDeletion['average_rating'] !== null &&

        abs(
            $afterDeletion['average_rating'] -
            $expectedAverage
        ) < 0.0001
    );

    $statistics = $service->getRecipeStatistics(
        $recipeOne
    );

    check(
        'Public rating statistics remain available',
        is_array($statistics)
    );

    echo "Statistics response: " .
        json_encode(
            $statistics,
            JSON_UNESCAPED_UNICODE
        ) .
        PHP_EOL;

    /*
    |--------------------------------------------------------------------------
    | 12. Repeated deletion protection
    |--------------------------------------------------------------------------
    */

    expectRejection(
        'Repeated deletion rejected',

        fn() => $service->deleteRating([
            'rating_review_id' => $ratingA
        ]),

        [
            InvalidArgumentException::class,
            RuntimeException::class
        ]
    );

    check(
        'Repeated deletion preserved other ratings',
        getRating($pdo, $ratingB)
            === $originalRatingB
    );

    /*
    |--------------------------------------------------------------------------
    | 13. Recreate rating after deletion
    |--------------------------------------------------------------------------
    */

    echo "\nRECREATE DELETED RATING\n";
    echo "----------------------------------------\n";

    $service->createRating([
        'recipe_id' => $recipeOne,
        'rating' => 2,
        'review' => 'New rating after deletion.'
    ]);

    $newRatingId = getRatingId(
        $pdo,
        $userA['id'],
        $recipeOne
    );

    $newRating = getRating(
        $pdo,
        $newRatingId
    );

    check(
        'User can rate recipe again after deletion',
        $newRating !== null
    );

    check(
        'Recreated rating has new primary key',
        $newRatingId !== $ratingA
    );

    check(
        'Recreated rating contains new star value',
        (int) ($newRating['rating'] ?? 0) === 2
    );

    check(
        'Recreated rating contains new review',
        ($newRating['review'] ?? null)
            === 'New rating after deletion.'
    );

    check(
        'Personal rating count restored to two',
        $service->getMyRatingCount() === 2
    );

    /*
    |--------------------------------------------------------------------------
    | 14. Delete rating without written review
    |--------------------------------------------------------------------------
    */

    $service->deleteRating([
        'rating_review_id' => $secondRatingA
    ]);

    check(
        'Rating without review deleted successfully',
        getRating($pdo, $secondRatingA)
            === null
    );

    check(
        'Remaining personal rating count equals one',
        $service->getMyRatingCount() === 1
    );

    /*
    |--------------------------------------------------------------------------
    | 15. Verify parent records remain intact
    |--------------------------------------------------------------------------
    */

    echo "\nPARENT RECORD INTEGRITY\n";
    echo "----------------------------------------\n";

    $statement = $pdo->prepare("
        SELECT COUNT(*)
        FROM recipes
        WHERE id IN (?, ?)
    ");

    $statement->execute([
        $recipeOne,
        $recipeTwo
    ]);

    check(
        'Both original recipes remain available',
        (int) $statement->fetchColumn() === 2
    );

    $statement = $pdo->prepare("
        SELECT COUNT(*)
        FROM users
        WHERE id IN (?, ?, ?)
    ");

    $statement->execute([
        $userA['id'],
        $userB['id'],
        $admin['id']
    ]);

    check(
        'Rating deletion preserved all user accounts',
        (int) $statement->fetchColumn() === 3
    );

    /*
    |--------------------------------------------------------------------------
    | 16. Remove remaining temporary ratings
    |--------------------------------------------------------------------------
    */

    $service->deleteRating([
        'rating_review_id' => $newRatingId
    ]);

    check(
        'User A has no remaining ratings',
        $service->getMyRatingCount() === 0
    );

    Session::logout();

    Session::login($userB);

    $service->deleteRating([
        'rating_review_id' => $ratingB
    ]);

    check(
        'User B can delete own rating',
        getRating($pdo, $ratingB) === null
    );

    check(
        'User B has no remaining ratings',
        $service->getMyRatingCount() === 0
    );

    $restoredStatistics = calculateStatistics(
        $pdo,
        $recipeOne
    );

    check(
        'Original recipe statistics restored',
        $restoredStatistics === $originalStatistics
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
    | 17. Cleanup temporary test data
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
                    "No remaining ratings for {$user['id']}",
                    (int) $statement->fetchColumn() === 0
                );

            } catch (Throwable $exception) {

                check(
                    "Cleanup for user {$user['id']}",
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
echo "DELETE RATING TEST RESULTS\n";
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
