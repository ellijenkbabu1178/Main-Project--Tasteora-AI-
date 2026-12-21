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
    '/../../backend/services/RatingReviewService.php';

$passed = 0;
$failed = 0;

$pdo = null;
$baseline = null;
$testUsers = [];
$testEmails = [];

function check(
    string $label,
    bool $condition
): void {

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
| Verify expected rejection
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
    string $name
): array {

    global $testUsers, $testEmails;

    $email = 'rating.create.' .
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
            (:name, :email, :password, 'user')
    ");

    $statement->execute([
        'name' => $name,
        'email' => $email,
        'password' => $password
    ]);

    $id = (int) $pdo->lastInsertId();

    $testUsers[] = $id;
    $testEmails[$id] = $email;

    return [
        'id' => $id,
        'name' => $name,
        'email' => $email,
        'role' => 'user'
    ];
}

/*
|--------------------------------------------------------------------------
| Retrieve stored rating
|--------------------------------------------------------------------------
*/

function findRating(
    PDO $pdo,
    int $userId,
    int $recipeId
): ?array {

    $statement = $pdo->prepare("
        SELECT *
        FROM ratings_reviews
        WHERE user_id = :user_id
          AND recipe_id = :recipe_id
    ");

    $statement->execute([
        'user_id' => $userId,
        'recipe_id' => $recipeId
    ]);

    $record = $statement->fetch(
        PDO::FETCH_ASSOC
    );

    return $record === false
        ? null
        : $record;
}

/*
|--------------------------------------------------------------------------
| Initialize test session before printing output
|--------------------------------------------------------------------------
*/

Session::start();

ob_start();

echo "========================================\n";
echo "CREATE RATING AND REVIEW TESTS\n";
echo "========================================\n";

try {

    $pdo = getDatabaseConnection();

    $baseline = snapshot($pdo);

    check(
        'Database connection established',
        $pdo instanceof PDO
    );

    /*
    |--------------------------------------------------------------------------
    | Retrieve existing recipes
    |--------------------------------------------------------------------------
    */

    $recipes = $pdo->query("
        SELECT id
        FROM recipes
        ORDER BY id ASC
        LIMIT 3
    ")->fetchAll(PDO::FETCH_COLUMN);

    if (count($recipes) < 3) {

        throw new RuntimeException(
            'At least three recipes are required.'
        );
    }

    $recipeOne = (int) $recipes[0];
    $recipeTwo = (int) $recipes[1];
    $recipeThree = (int) $recipes[2];

    check(
        'Three existing recipes available',
        count($recipes) === 3
    );

    $service = new RatingReviewService();

    /*
    |--------------------------------------------------------------------------
    | 1. Guest access
    |--------------------------------------------------------------------------
    */

    echo "\nGUEST ACCESS\n";
    echo "----------------------------------------\n";

    Session::logout();

    expectRejection(
        'Guest cannot create rating',

        fn() => $service->createRating([
            'recipe_id' => $recipeOne,
            'rating' => 5
        ]),

        [AuthenticationException::class]
    );

    /*
    |--------------------------------------------------------------------------
    | 2. Create temporary users
    |--------------------------------------------------------------------------
    */

    $userA = createTestUser(
        $pdo,
        'Temporary Rating User A'
    );

    $userB = createTestUser(
        $pdo,
        'Temporary Rating User B'
    );

    check(
        'Temporary users created',
        $userA['id'] !== $userB['id']
    );

    Session::login($userA);

    check(
        'User A authenticated',
        Session::getUserId() === $userA['id']
    );

    /*
    |--------------------------------------------------------------------------
    | 3. Create rating with review
    |--------------------------------------------------------------------------
    */

    echo "\nVALID RATING CREATION\n";
    echo "----------------------------------------\n";

    $reviewText =
        'Excellent traditional Kerala recipe.';

    $result = $service->createRating([
        'recipe_id' => $recipeOne,
        'rating' => 5,
        'review' => $reviewText
    ]);

    check(
        'Create rating returned a result',
        $result !== null && $result !== false
    );

    $stored = findRating(
        $pdo,
        $userA['id'],
        $recipeOne
    );

    check(
        'Rating stored in database',
        $stored !== null
    );

    check(
        'Rating value equals five',
        (int) ($stored['rating'] ?? 0) === 5
    );

    check(
        'Written review stored correctly',
        ($stored['review'] ?? null)
            === $reviewText
    );

    check(
        'Rating belongs to authenticated user',
        (int) ($stored['user_id'] ?? 0)
            === $userA['id']
    );

    check(
        'Rating linked to correct recipe',
        (int) ($stored['recipe_id'] ?? 0)
            === $recipeOne
    );

    check(
        'Personal rating status is true',
        $service->hasRated($recipeOne) === true
    );

    /*
    |--------------------------------------------------------------------------
    | 4. Duplicate rating prevention
    |--------------------------------------------------------------------------
    */

    echo "\nDUPLICATE PREVENTION\n";
    echo "----------------------------------------\n";

    expectRejection(
        'Duplicate rating rejected',

        fn() => $service->createRating([
            'recipe_id' => $recipeOne,
            'rating' => 3
        ]),

        [
            InvalidArgumentException::class,
            RuntimeException::class
        ]
    );

    $stored = findRating(
        $pdo,
        $userA['id'],
        $recipeOne
    );

    check(
        'Original rating remains unchanged',
        (int) ($stored['rating'] ?? 0) === 5
    );

    /*
    |--------------------------------------------------------------------------
    | 5. Rating without written review
    |--------------------------------------------------------------------------
    */

    $service->createRating([
        'recipe_id' => $recipeTwo,
        'rating' => 4
    ]);

    $stored = findRating(
        $pdo,
        $userA['id'],
        $recipeTwo
    );

    check(
        'Rating without review accepted',
        $stored !== null
    );

    check(
        'Optional review stored as null',
        $stored !== null &&
        $stored['review'] === null
    );

    check(
        'User A has two ratings',
        $service->getMyRatingCount() === 2
    );

    /*
    |--------------------------------------------------------------------------
    | 6. Invalid rating payloads
    |--------------------------------------------------------------------------
    */

    echo "\nINVALID PAYLOAD TESTS\n";
    echo "----------------------------------------\n";

    $invalidCases = [

        'Zero rating rejected' => [
            'recipe_id' => $recipeThree,
            'rating' => 0
        ],

        'Rating above five rejected' => [
            'recipe_id' => $recipeThree,
            'rating' => 6
        ],

        'Negative rating rejected' => [
            'recipe_id' => $recipeThree,
            'rating' => -1
        ],

        'Decimal rating rejected' => [
            'recipe_id' => $recipeThree,
            'rating' => 3.5
        ],

        'Invalid string rating rejected' => [
            'recipe_id' => $recipeThree,
            'rating' => 'excellent'
        ],

        'Boolean rating rejected' => [
            'recipe_id' => $recipeThree,
            'rating' => true
        ],

        'Null rating rejected' => [
            'recipe_id' => $recipeThree,
            'rating' => null
        ],

        'Missing rating rejected' => [
            'recipe_id' => $recipeThree
        ],

        'Missing recipe ID rejected' => [
            'rating' => 5
        ],

        'Invalid recipe ID rejected' => [
            'recipe_id' => 0,
            'rating' => 5
        ],

        'Oversized review rejected' => [
            'recipe_id' => $recipeThree,
            'rating' => 5,
            'review' => str_repeat('A', 2001)
        ],

        'Array review rejected' => [
            'recipe_id' => $recipeThree,
            'rating' => 5,
            'review' => ['invalid']
        ],

        'Spoofed user ID rejected' => [
            'recipe_id' => $recipeThree,
            'rating' => 5,
            'user_id' => $userB['id']
        ],

        'Unknown field rejected' => [
            'recipe_id' => $recipeThree,
            'rating' => 5,
            'unknown_field' => 'invalid'
        ]
    ];

    foreach ($invalidCases as $label => $data) {

        expectRejection(
            $label,

            fn() => $service->createRating(
                $data
            ),

            [InvalidArgumentException::class]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 7. Nonexistent recipe
    |--------------------------------------------------------------------------
    */

    $missingRecipeId = 2147483647;

    $statement = $pdo->prepare("
        SELECT COUNT(*)
        FROM recipes
        WHERE id = ?
    ");

    $statement->execute([$missingRecipeId]);

    if ((int) $statement->fetchColumn() !== 0) {

        throw new RuntimeException(
            'Missing recipe test ID already exists.'
        );
    }

    expectRejection(
        'Nonexistent recipe rejected',

        fn() => $service->createRating([
            'recipe_id' => $missingRecipeId,
            'rating' => 5
        ]),

        [
            InvalidArgumentException::class,
            RuntimeException::class
        ]
    );

    check(
        'Invalid requests created no ratings',
        $service->getMyRatingCount() === 2
    );

    check(
        'Third recipe remains unrated by user A',
        $service->hasRated($recipeThree) === false
    );

    /*
    |--------------------------------------------------------------------------
    | 8. Different user rates same recipe
    |--------------------------------------------------------------------------
    */

    echo "\nMULTI-USER ISOLATION\n";
    echo "----------------------------------------\n";

    Session::logout();

    Session::login($userB);

    check(
        'User B authenticated',
        Session::getUserId() === $userB['id']
    );

    check(
        'User B initially has no ratings',
        $service->getMyRatingCount() === 0
    );

    check(
        'User A rating does not affect user B status',
        $service->hasRated($recipeOne) === false
    );

    $service->createRating([
        'recipe_id' => $recipeOne,
        'rating' => 3,
        'review' => 'Good recipe.'
    ]);

    $ratingA = findRating(
        $pdo,
        $userA['id'],
        $recipeOne
    );

    $ratingB = findRating(
        $pdo,
        $userB['id'],
        $recipeOne
    );

    check(
        'Different users can rate the same recipe',
        $ratingA !== null &&
        $ratingB !== null
    );

    check(
        'User A rating remains five',
        (int) ($ratingA['rating'] ?? 0) === 5
    );

    check(
        'User B rating equals three',
        (int) ($ratingB['rating'] ?? 0) === 3
    );

    check(
        'Rating records have different IDs',
        $ratingA !== null &&
        $ratingB !== null &&
        $ratingA['id'] !== $ratingB['id']
    );

    check(
        'User B has exactly one rating',
        $service->getMyRatingCount() === 1
    );

    /*
    |--------------------------------------------------------------------------
    | 9. Verify database integrity
    |--------------------------------------------------------------------------
    */

    echo "\nDATABASE INTEGRITY\n";
    echo "----------------------------------------\n";

    $statement = $pdo->prepare("
        SELECT COUNT(*)
        FROM ratings_reviews
        WHERE user_id IN (?, ?)
    ");

    $statement->execute([
        $userA['id'],
        $userB['id']
    ]);

    check(
        'Exactly three temporary ratings created',
        (int) $statement->fetchColumn() === 3
    );

    $duplicates = (int) $pdo->query("
        SELECT COUNT(*)
        FROM (
            SELECT user_id, recipe_id
            FROM ratings_reviews
            GROUP BY user_id, recipe_id
            HAVING COUNT(*) > 1
        ) AS duplicates
    ")->fetchColumn();

    check(
        'No duplicate rating relationships',
        $duplicates === 0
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
    | 10. Cleanup temporary test data
    |--------------------------------------------------------------------------
    */

    echo "\nTEST DATA CLEANUP\n";
    echo "----------------------------------------\n";

    try {

        Session::logout();

        if ($pdo instanceof PDO) {

            foreach ($testUsers as $userId) {

                $statement = $pdo->prepare("
                    DELETE FROM users
                    WHERE id = :id
                      AND email = :email
                ");

                $statement->execute([
                    'id' => $userId,
                    'email' => $testEmails[$userId]
                ]);

                check(
                    "Temporary user {$userId} removed",
                    $statement->rowCount() === 1
                );

                $statement = $pdo->prepare("
                    SELECT COUNT(*)
                    FROM ratings_reviews
                    WHERE user_id = ?
                ");

                $statement->execute([$userId]);

                check(
                    "Temporary ratings for user {$userId} removed",
                    (int) $statement->fetchColumn() === 0
                );
            }

            if ($baseline !== null) {

                $after = snapshot($pdo);

                foreach ($baseline as $table => $count) {

                    check(
                        "{$table} record count restored",
                        $after[$table] === $count
                    );
                }
            }
        }

    } catch (Throwable $exception) {

        check(
            'Temporary data cleanup completed',
            false
        );

        echo "Cleanup failed: " .
            get_class($exception) .
            PHP_EOL;
    }
}

/*
|--------------------------------------------------------------------------
| Final results
|--------------------------------------------------------------------------
*/

echo "\n";
echo "========================================\n";
echo "CREATE RATING TEST RESULTS\n";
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
