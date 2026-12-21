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
| Expected exception helper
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
| Create temporary user
|--------------------------------------------------------------------------
*/

function createTestUser(
    PDO $pdo,
    string $name,
    string $role = 'user'
): array {

    global $testUsers;

    $email = 'rating.update.' .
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
| Retrieve rating by ID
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
            'Test rating not found.'
        );
    }

    return (int) $id;
}

/*
|--------------------------------------------------------------------------
| Start test session
|--------------------------------------------------------------------------
*/

ob_start();

echo "========================================\n";
echo "UPDATE RATING AND REVIEW TESTS\n";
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
    | 1. Prepare test recipes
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

    /*
    |--------------------------------------------------------------------------
    | 2. Create temporary users
    |--------------------------------------------------------------------------
    */

    $userA = createTestUser(
        $pdo,
        'Temporary Update User A'
    );

    $userB = createTestUser(
        $pdo,
        'Temporary Update User B'
    );

    $admin = createTestUser(
        $pdo,
        'Temporary Update Admin',
        'admin'
    );

    check(
        'Three temporary accounts created',
        count($testUsers) === 3
    );

    $service = new RatingReviewService();

    Session::login($userA);

    /*
    |--------------------------------------------------------------------------
    | 3. Create original rating
    |--------------------------------------------------------------------------
    */

    echo "\nORIGINAL RATING\n";
    echo "----------------------------------------\n";

    $service->createRating([
        'recipe_id' => $recipeOne,
        'rating' => 5,
        'review' => 'Original written review.'
    ]);

    $ratingId = getRatingId(
        $pdo,
        $userA['id'],
        $recipeOne
    );

    $original = getRating(
        $pdo,
        $ratingId
    );

    if ($original === null) {

        throw new RuntimeException(
            'Original rating missing.'
        );
    }

    check(
        'Original rating created',
        $ratingId > 0
    );

    check(
        'Original rating equals five',
        (int) $original['rating'] === 5
    );

    check(
        'Original review stored',
        $original['review']
            === 'Original written review.'
    );

    /*
    |--------------------------------------------------------------------------
    | 4. Update star rating only
    |--------------------------------------------------------------------------
    */

    echo "\nUPDATE STAR RATING\n";
    echo "----------------------------------------\n";

    $service->updateRating([
        'rating_review_id' => $ratingId,
        'rating' => 4
    ]);

    $updated = getRating(
        $pdo,
        $ratingId
    );

    check(
        'Rating changed from five to four',
        (int) ($updated['rating'] ?? 0) === 4
    );

    check(
        'Existing written review preserved',
        ($updated['review'] ?? null)
            === 'Original written review.'
    );

    check(
        'Updated timestamp populated',
        !empty($updated['updated_at'])
    );

    /*
    |--------------------------------------------------------------------------
    | 5. Update written review only
    |--------------------------------------------------------------------------
    */

    echo "\nUPDATE WRITTEN REVIEW\n";
    echo "----------------------------------------\n";

    $service->updateRating([
        'rating_review_id' => $ratingId,
        'review' => 'Updated written review.'
    ]);

    $updated = getRating(
        $pdo,
        $ratingId
    );

    check(
        'Written review updated',
        ($updated['review'] ?? null)
            === 'Updated written review.'
    );

    check(
        'Existing star rating preserved',
        (int) ($updated['rating'] ?? 0) === 4
    );

    /*
    |--------------------------------------------------------------------------
    | 6. Update both fields
    |--------------------------------------------------------------------------
    */

    $service->updateRating([
        'rating_review_id' => $ratingId,
        'rating' => 3,
        'review' => 'Both fields updated.'
    ]);

    $updated = getRating(
        $pdo,
        $ratingId
    );

    check(
        'Combined rating update successful',
        (int) ($updated['rating'] ?? 0) === 3
    );

    check(
        'Combined review update successful',
        ($updated['review'] ?? null)
            === 'Both fields updated.'
    );

    /*
    |--------------------------------------------------------------------------
    | 7. Clear written review
    |--------------------------------------------------------------------------
    */

    echo "\nCLEAR OPTIONAL REVIEW\n";
    echo "----------------------------------------\n";

    $service->updateRating([
        'rating_review_id' => $ratingId,
        'review' => null
    ]);

    $updated = getRating(
        $pdo,
        $ratingId
    );

    check(
        'Written review cleared',
        $updated !== null &&
        $updated['review'] === null
    );

    check(
        'Rating preserved after clearing review',
        (int) ($updated['rating'] ?? 0) === 3
    );

    /*
    |--------------------------------------------------------------------------
    | 8. Unicode review
    |--------------------------------------------------------------------------
    */

    $malayalamReview = 'വളരെ നല്ല പാചകക്കുറിപ്പ്.';

    $service->updateRating([
        'rating_review_id' => $ratingId,
        'review' => $malayalamReview
    ]);

    $updated = getRating(
        $pdo,
        $ratingId
    );

    check(
        'Malayalam review stored correctly',
        ($updated['review'] ?? null)
            === $malayalamReview
    );

    /*
    |--------------------------------------------------------------------------
    | 9. Maximum review length
    |--------------------------------------------------------------------------
    */

    $maximumReview = str_repeat('A', 2000);

    $service->updateRating([
        'rating_review_id' => $ratingId,
        'review' => $maximumReview
    ]);

    $updated = getRating(
        $pdo,
        $ratingId
    );

    check(
        '2000-character review accepted',
        ($updated['review'] ?? null)
            === $maximumReview
    );

    /*
    |--------------------------------------------------------------------------
    | 10. Invalid updates
    |--------------------------------------------------------------------------
    */

    echo "\nINVALID UPDATE PAYLOADS\n";
    echo "----------------------------------------\n";

    $beforeInvalid = getRating(
        $pdo,
        $ratingId
    );

    $invalidCases = [

        'Zero rating rejected' => [
            'rating' => 0
        ],

        'Rating above five rejected' => [
            'rating' => 6
        ],

        'Negative rating rejected' => [
            'rating' => -1
        ],

        'Decimal rating rejected' => [
            'rating' => 4.5
        ],

        'Boolean rating rejected' => [
            'rating' => true
        ],

        'Null rating rejected' => [
            'rating' => null
        ],

        'Invalid string rating rejected' => [
            'rating' => 'excellent'
        ],

        'Oversized review rejected' => [
            'review' => str_repeat('B', 2001)
        ],

        'Array review rejected' => [
            'review' => ['invalid']
        ],

        'User ID modification rejected' => [
            'user_id' => $userB['id']
        ],

        'Recipe ID modification rejected' => [
            'recipe_id' => $recipeTwo
        ],

        'Unknown field rejected' => [
            'unknown_field' => 'invalid'
        ],

        'Empty update rejected' => []
    ];

    foreach ($invalidCases as $label => $changes) {

        $payload = array_merge(
            ['rating_review_id' => $ratingId],
            $changes
        );

        expectRejection(
            $label,

            fn() => $service->updateRating(
                $payload
            ),

            [InvalidArgumentException::class]
        );
    }

    check(
        'Invalid updates preserved original record',
        getRating($pdo, $ratingId)
            === $beforeInvalid
    );

    /*
    |--------------------------------------------------------------------------
    | 11. Invalid rating identifiers
    |--------------------------------------------------------------------------
    */

    expectRejection(
        'Missing rating ID rejected',

        fn() => $service->updateRating([
            'rating' => 4
        ]),

        [InvalidArgumentException::class]
    );

    expectRejection(
        'Zero rating ID rejected',

        fn() => $service->updateRating([
            'rating_review_id' => 0,
            'rating' => 4
        ]),

        [InvalidArgumentException::class]
    );

    $missingId = 2147483647;

    if (getRating($pdo, $missingId) !== null) {

        throw new RuntimeException(
            'Missing rating test ID already exists.'
        );
    }

    expectRejection(
        'Nonexistent rating rejected',

        fn() => $service->updateRating([
            'rating_review_id' => $missingId,
            'rating' => 4
        ]),

        [
            InvalidArgumentException::class,
            RuntimeException::class
        ]
    );

    /*
    |--------------------------------------------------------------------------
    | 12. Guest access protection
    |--------------------------------------------------------------------------
    */

    echo "\nAUTHENTICATION AND OWNERSHIP\n";
    echo "----------------------------------------\n";

    Session::logout();

    expectRejection(
        'Guest cannot update rating',

        fn() => $service->updateRating([
            'rating_review_id' => $ratingId,
            'rating' => 1
        ]),

        [AuthenticationException::class]
    );

    /*
    |--------------------------------------------------------------------------
    | 13. Another user cannot modify rating
    |--------------------------------------------------------------------------
    */

    Session::login($userB);

    expectRejection(
        'User B cannot modify user A rating',

        fn() => $service->updateRating([
            'rating_review_id' => $ratingId,
            'rating' => 1
        ]),

        [
            AuthorizationException::class,
            InvalidArgumentException::class,
            RuntimeException::class
        ]
    );

    check(
        'User A rating unchanged after user B attempt',
        getRating($pdo, $ratingId)
            === $beforeInvalid
    );

    /*
    |--------------------------------------------------------------------------
    | 14. User B can modify own rating
    |--------------------------------------------------------------------------
    */

    $service->createRating([
        'recipe_id' => $recipeOne,
        'rating' => 2
    ]);

    $ratingBId = getRatingId(
        $pdo,
        $userB['id'],
        $recipeOne
    );

    $service->updateRating([
        'rating_review_id' => $ratingBId,
        'rating' => 4,
        'review' => 'User B updated review.'
    ]);

    $ratingB = getRating(
        $pdo,
        $ratingBId
    );

    check(
        'User B can update own rating',
        (int) ($ratingB['rating'] ?? 0) === 4
    );

    check(
        'User B can update own review',
        ($ratingB['review'] ?? null)
            === 'User B updated review.'
    );

    check(
        'User A rating remains unchanged',
        getRating($pdo, $ratingId)
            === $beforeInvalid
    );

    /*
    |--------------------------------------------------------------------------
    | 15. Administrator ownership restriction
    |--------------------------------------------------------------------------
    */

    Session::logout();

    Session::login($admin);

    expectRejection(
        'Admin cannot update another user rating',

        fn() => $service->updateRating([
            'rating_review_id' => $ratingId,
            'rating' => 1
        ]),

        [
            AuthorizationException::class,
            InvalidArgumentException::class,
            RuntimeException::class
        ]
    );

    check(
        'Admin attempt preserved user rating',
        getRating($pdo, $ratingId)
            === $beforeInvalid
    );

    /*
    |--------------------------------------------------------------------------
    | 16. Verify original record identity
    |--------------------------------------------------------------------------
    */

    echo "\nRECORD INTEGRITY\n";
    echo "----------------------------------------\n";

    Session::logout();

    Session::login($userA);

    $final = getRating(
        $pdo,
        $ratingId
    );

    check(
        'Rating primary key unchanged',
        (int) ($final['id'] ?? 0)
            === $ratingId
    );

    check(
        'Original user ownership unchanged',
        (int) ($final['user_id'] ?? 0)
            === $userA['id']
    );

    check(
        'Original recipe relationship unchanged',
        (int) ($final['recipe_id'] ?? 0)
            === $recipeOne
    );

    check(
        'Original creation timestamp unchanged',
        ($final['created_at'] ?? null)
            === $original['created_at']
    );

    check(
        'User A still has exactly one rating',
        $service->getMyRatingCount() === 1
    );

    $personal = $service->getMyRating(
        $recipeOne
    );

    check(
        'Updated personal rating retrievable',
        $personal !== null
    );

    check(
        'Personal rating status remains true',
        $service->hasRated($recipeOne)
            === true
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
    | 17. Cleanup temporary accounts
    |--------------------------------------------------------------------------
    */

    echo "\nTEST DATA CLEANUP\n";
    echo "----------------------------------------\n";

    try {

        Session::logout();

    } catch (Throwable $exception) {

        check('Session cleanup successful', false);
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
| Final report
|--------------------------------------------------------------------------
*/

echo "\n";
echo "========================================\n";
echo "UPDATE RATING TEST RESULTS\n";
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
