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
    '/../../backend/models/User.php';

require_once __DIR__ .
    '/../../backend/services/FavouriteService.php';

require_once __DIR__ .
    '/../../backend/middleware/AuthMiddleware.php';

$pdo = getDatabaseConnection();

$passed = 0;
$failed = 0;
$temporaryUsers = [];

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

function expectRejection(
    string $label,
    callable $operation,
    string $exceptionType
): void {

    try {

        $operation();

        check($label, false);

    } catch (Throwable $exception) {

        check(
            $label,
            $exception instanceof $exceptionType
        );

        echo "       Exception: " .
            get_class($exception) .
            PHP_EOL;

        if (!$exception instanceof $exceptionType) {

            echo "       Error: " .
                $exception->getMessage() .
                PHP_EOL;
        }
    }
}

function databaseSnapshot(PDO $pdo): array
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
            ->query("SELECT COUNT(*) FROM {$table}")
            ->fetchColumn();
    }

    return $counts;
}

function createTestUser(
    PDO $pdo,
    string $name
): array {

    global $temporaryUsers;

    $email = 'favourite.summary.' .
        bin2hex(random_bytes(12)) .
        '@example.com';

    $statement = $pdo->prepare("
        INSERT INTO users (
            name,
            email,
            password,
            role
        )
        VALUES (
            :name,
            :email,
            :password,
            'user'
        )
    ");

    $statement->execute([

        'name' => $name,

        'email' => $email,

        'password' => password_hash(
            bin2hex(random_bytes(24)),
            PASSWORD_BCRYPT
        )
    ]);

    $id = (int) $pdo->lastInsertId();

    $temporaryUsers[$id] = $email;

    $model = new User();

    $user = $model->getById($id);

    if ($user === null) {

        throw new RuntimeException(
            'Temporary user not found.'
        );
    }

    return $user;
}

function getDatabaseFavouriteIds(
    PDO $pdo,
    int $userId
): array {

    $statement = $pdo->prepare("
        SELECT recipe_id
        FROM favourites
        WHERE user_id = :user_id
        ORDER BY recipe_id ASC
    ");

    $statement->execute([
        'user_id' => $userId
    ]);

    return array_map(
        'intval',
        $statement->fetchAll(PDO::FETCH_COLUMN)
    );
}

function normaliseIds(array $ids): array
{
    $ids = array_map('intval', $ids);

    sort($ids);

    return array_values($ids);
}

/*
|--------------------------------------------------------------------------
| Verify status and count
|--------------------------------------------------------------------------
*/

function verifyState(
    PDO $pdo,
    FavouriteService $service,
    int $userId,
    array $allRecipeIds,
    array $expectedSavedIds,
    string $label
): void {

    $expectedSavedIds = normaliseIds(
        $expectedSavedIds
    );

    $expectedCount = count(
        $expectedSavedIds
    );

    check(
        "{$label}: correct favourite count",

        $service->getFavouriteCount()
            === $expectedCount
    );

    check(
        "{$label}: correct database records",

        getDatabaseFavouriteIds(
            $pdo,
            $userId
        ) === $expectedSavedIds
    );

    check(
        "{$label}: correct saved recipe IDs",

        normaliseIds(
            $service->getFavouriteRecipeIds()
        ) === $expectedSavedIds
    );

    foreach ($allRecipeIds as $recipeId) {

        $expectedState = in_array(
            $recipeId,
            $expectedSavedIds,
            true
        );

        $actualState = $service->isFavourite([
            'recipe_id' => $recipeId
        ]);

        check(
            "{$label}: recipe {$recipeId} status",

            $actualState === $expectedState
        );
    }
}

/*
|--------------------------------------------------------------------------
| Verify summary response
|--------------------------------------------------------------------------
*/

function verifySummary(
    FavouriteService $service,
    int $expectedCount,
    string $label
): void {

    $summary = $service->getSummary();

    echo "\n{$label} SUMMARY RESPONSE\n";

    echo json_encode(
        $summary,
        JSON_PRETTY_PRINT |
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES |
        JSON_THROW_ON_ERROR
    ) . PHP_EOL;

    check(
        "{$label}: summary returns an array",
        is_array($summary)
    );

    if (!is_array($summary)) {

        throw new RuntimeException(
            'Unexpected summary response.'
        );
    }

    /*
     * Confirm the actual response contract before
     * enforcing a particular summary field name.
     */

    if (array_key_exists(
        'total_favourites',
        $summary
    )) {

        check(
            "{$label}: summary count is correct",

            $summary['total_favourites']
                === $expectedCount
        );

    } else {

        check(
            "{$label}: expected summary count field",
            false
        );

        echo "Inspect the summary response above.\n";
    }

    check(
        "{$label}: summary does not expose password",

        !array_key_exists(
            'password',
            $summary
        )
    );

    check(
        "{$label}: summary does not expose password hash",

        !array_key_exists(
            'password_hash',
            $summary
        )
    );
}

function runTests(PDO $pdo): void
{
    /*
    |--------------------------------------------------------------------------
    | 1. Prepare existing recipes
    |--------------------------------------------------------------------------
    */

    $recipeIds = array_map(
        'intval',
        $pdo->query("
            SELECT id
            FROM recipes
            ORDER BY id ASC
            LIMIT 3
        ")->fetchAll(PDO::FETCH_COLUMN)
    );

    if (count($recipeIds) < 3) {

        throw new RuntimeException(
            'At least three recipes are required.'
        );
    }

    [$firstRecipe, $secondRecipe, $thirdRecipe] =
        $recipeIds;

    check(
        'Three existing recipes available',
        count($recipeIds) === 3
    );

    /*
    |--------------------------------------------------------------------------
    | 2. Create temporary users
    |--------------------------------------------------------------------------
    */

    $userA = createTestUser(
        $pdo,
        'Temporary Summary Test A'
    );

    $userB = createTestUser(
        $pdo,
        'Temporary Summary Test B'
    );

    $userAId = (int) $userA['id'];
    $userBId = (int) $userB['id'];

    check(
        'Temporary users are independent',
        $userAId !== $userBId
    );

    /*
    |--------------------------------------------------------------------------
    | 3. Guest authentication protection
    |--------------------------------------------------------------------------
    */

    Session::start();

    $service = new FavouriteService();

    check(
        'Initial session is unauthenticated',
        !AuthMiddleware::isAuthenticated()
    );

    expectRejection(

        'Guest cannot retrieve favourite count',

        fn() => $service->getFavouriteCount(),

        AuthenticationException::class
    );

    expectRejection(

        'Guest cannot retrieve summary',

        fn() => $service->getSummary(),

        AuthenticationException::class
    );

    expectRejection(

        'Guest cannot retrieve favourite status',

        fn() => $service->isFavourite([
            'recipe_id' => $firstRecipe
        ]),

        AuthenticationException::class
    );

    /*
    |--------------------------------------------------------------------------
    | 4. Empty favourites
    |--------------------------------------------------------------------------
    */

    Session::login($userA);

    $serviceA = new FavouriteService();

    verifyState(
        $pdo,
        $serviceA,
        $userAId,
        $recipeIds,
        [],
        'Empty collection'
    );

    verifySummary(
        $serviceA,
        0,
        'Empty collection'
    );

    /*
    |--------------------------------------------------------------------------
    | 5. Add first favourite
    |--------------------------------------------------------------------------
    */

    $serviceA->addFavourite([
        'recipe_id' => $firstRecipe
    ]);

    verifyState(
        $pdo,
        $serviceA,
        $userAId,
        $recipeIds,
        [$firstRecipe],
        'First favourite added'
    );

    verifySummary(
        $serviceA,
        1,
        'First favourite added'
    );

    /*
    |--------------------------------------------------------------------------
    | 6. Duplicate add
    |--------------------------------------------------------------------------
    */

    $serviceA->addFavourite([
        'recipe_id' => $firstRecipe
    ]);

    verifyState(
        $pdo,
        $serviceA,
        $userAId,
        $recipeIds,
        [$firstRecipe],
        'Duplicate add'
    );

    verifySummary(
        $serviceA,
        1,
        'Duplicate add'
    );

    /*
    |--------------------------------------------------------------------------
    | 7. Add second favourite
    |--------------------------------------------------------------------------
    */

    $serviceA->addFavourite([
        'recipe_id' => $secondRecipe
    ]);

    verifyState(
        $pdo,
        $serviceA,
        $userAId,
        $recipeIds,
        [$firstRecipe, $secondRecipe],
        'Two favourites'
    );

    verifySummary(
        $serviceA,
        2,
        'Two favourites'
    );

    /*
    |--------------------------------------------------------------------------
    | 8. Toggle third favourite
    |--------------------------------------------------------------------------
    */

    $serviceA->toggleFavourite([
        'recipe_id' => $thirdRecipe
    ]);

    verifyState(
        $pdo,
        $serviceA,
        $userAId,
        $recipeIds,
        $recipeIds,
        'Three favourites'
    );

    verifySummary(
        $serviceA,
        3,
        'Three favourites'
    );

    /*
    |--------------------------------------------------------------------------
    | 9. Remove first favourite
    |--------------------------------------------------------------------------
    */

    $serviceA->removeFavourite([
        'recipe_id' => $firstRecipe
    ]);

    verifyState(
        $pdo,
        $serviceA,
        $userAId,
        $recipeIds,
        [$secondRecipe, $thirdRecipe],
        'After removal'
    );

    verifySummary(
        $serviceA,
        2,
        'After removal'
    );

    /*
    |--------------------------------------------------------------------------
    | 10. Invalid status requests
    |--------------------------------------------------------------------------
    */

    $invalidIds = [

        'Zero' => 0,

        'Negative' => -1,

        'Non-numeric' => 'abc',

        'Decimal' => 1.5,

        'Boolean true' => true,

        'Boolean false' => false,

        'Null' => null,

        'Empty string' => '',

        'Array' => [1],

        'Leading zero' => '01',

        'Excessive ID' => '2147483648'
    ];

    foreach ($invalidIds as $label => $value) {

        expectRejection(

            "Invalid status ID: {$label}",

            fn() => $serviceA->isFavourite([
                'recipe_id' => $value
            ]),

            InvalidArgumentException::class
        );
    }

    expectRejection(

        'Missing recipe ID rejected',

        fn() => $serviceA->isFavourite([]),

        InvalidArgumentException::class
    );

    expectRejection(

        'External user ID rejected',

        fn() => $serviceA->isFavourite([
            'recipe_id' => $firstRecipe,
            'user_id' => $userBId
        ]),

        InvalidArgumentException::class
    );

    expectRejection(

        'Unsupported field rejected',

        fn() => $serviceA->isFavourite([
            'recipe_id' => $firstRecipe,
            'unsupported' => 'value'
        ]),

        InvalidArgumentException::class
    );

    /*
    |--------------------------------------------------------------------------
    | 11. Verify user B empty collection
    |--------------------------------------------------------------------------
    */

    Session::login($userB);

    $serviceB = new FavouriteService();

    verifyState(
        $pdo,
        $serviceB,
        $userBId,
        $recipeIds,
        [],
        'User B empty collection'
    );

    verifySummary(
        $serviceB,
        0,
        'User B empty collection'
    );

    /*
    |--------------------------------------------------------------------------
    | 12. User B saves a shared recipe
    |--------------------------------------------------------------------------
    */

    $serviceB->addFavourite([
        'recipe_id' => $secondRecipe
    ]);

    verifyState(
        $pdo,
        $serviceB,
        $userBId,
        $recipeIds,
        [$secondRecipe],
        'User B independent collection'
    );

    verifySummary(
        $serviceB,
        1,
        'User B independent collection'
    );

    /*
    |--------------------------------------------------------------------------
    | 13. Switch back to user A
    |--------------------------------------------------------------------------
    */

    Session::login($userA);

    $serviceA = new FavouriteService();

    verifyState(
        $pdo,
        $serviceA,
        $userAId,
        $recipeIds,
        [$secondRecipe, $thirdRecipe],
        'User A collection preserved'
    );

    verifySummary(
        $serviceA,
        2,
        'User A collection preserved'
    );

    /*
    |--------------------------------------------------------------------------
    | 14. Remove all user A favourites
    |--------------------------------------------------------------------------
    */

    $serviceA->removeFavourite([
        'recipe_id' => $secondRecipe
    ]);

    $serviceA->toggleFavourite([
        'recipe_id' => $thirdRecipe
    ]);

    verifyState(
        $pdo,
        $serviceA,
        $userAId,
        $recipeIds,
        [],
        'Final empty collection'
    );

    verifySummary(
        $serviceA,
        0,
        'Final empty collection'
    );

    check(
        'User B favourite remains preserved',

        getDatabaseFavouriteIds(
            $pdo,
            $userBId
        ) === [$secondRecipe]
    );

    /*
    |--------------------------------------------------------------------------
    | 15. Verify read-only consistency
    |--------------------------------------------------------------------------
    */

    $before = databaseSnapshot($pdo);

    for ($attempt = 1; $attempt <= 10; $attempt++) {

        $serviceA->getFavouriteCount();

        $serviceA->getSummary();

        $serviceA->isFavourite([
            'recipe_id' => $firstRecipe
        ]);
    }

    $after = databaseSnapshot($pdo);

    check(
        'Repeated retrieval preserves database counts',
        $before === $after
    );
}

/*
|--------------------------------------------------------------------------
| Execute tests and clean up
|--------------------------------------------------------------------------
*/

$initialCounts = databaseSnapshot($pdo);

ob_start();

echo "\n========================================\n";
echo "TASTEORA AI - FAVOURITE SUMMARY TESTS\n";
echo "========================================\n";

try {

    runTests($pdo);

} catch (Throwable $exception) {

    check('Test execution completed', false);

    echo "Execution error: " .
        $exception->getMessage() .
        PHP_EOL;

} finally {

    echo "\nTEMPORARY DATA CLEANUP\n";

    try {

        Session::logout();

    } catch (Throwable $exception) {

        check('Session cleanup', false);

        echo $exception->getMessage() . PHP_EOL;
    }

    foreach ($temporaryUsers as $id => $email) {

        try {

            $statement = $pdo->prepare("
                DELETE FROM users
                WHERE id = :id
                  AND email = :email
            ");

            $statement->execute([
                'id' => $id,
                'email' => $email
            ]);

            check(
                "Temporary user {$id} removed",

                $statement->rowCount() === 1
            );

            check(
                "Temporary favourites for {$id} removed",

                getDatabaseFavouriteIds(
                    $pdo,
                    $id
                ) === []
            );

        } catch (Throwable $exception) {

            check(
                "Temporary user {$id} cleanup",
                false
            );

            echo $exception->getMessage() . PHP_EOL;
        }
    }

    $finalCounts = databaseSnapshot($pdo);

    foreach ($initialCounts as $table => $count) {

        check(
            "{$table}: original record count restored",

            $finalCounts[$table] === $count
        );
    }
}

echo "\n========================================\n";
echo "FAVOURITE SUMMARY TEST RESULTS\n";
echo "========================================\n";

echo "Total tests : " .
    ($passed + $failed) . PHP_EOL;

echo "Passed      : {$passed}\n";
echo "Failed      : {$failed}\n";

echo "Status      : " .
    ($failed === 0 ? 'PASSED' : 'FAILED') .
    PHP_EOL;

echo "========================================\n";

ob_end_flush();

exit($failed === 0 ? 0 : 1);
