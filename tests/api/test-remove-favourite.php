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
            get_class($exception) . PHP_EOL;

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

    $email = 'favourite.remove.' .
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

function countFavourites(
    PDO $pdo,
    int $userId,
    ?int $recipeId = null
): int {

    $sql = "
        SELECT COUNT(*)
        FROM favourites
        WHERE user_id = :user_id
    ";

    $parameters = [
        'user_id' => $userId
    ];

    if ($recipeId !== null) {

        $sql .= " AND recipe_id = :recipe_id";

        $parameters['recipe_id'] = $recipeId;
    }

    $statement = $pdo->prepare($sql);

    $statement->execute($parameters);

    return (int) $statement->fetchColumn();
}

function getRecipe(
    PDO $pdo,
    int $recipeId
): ?array {

    $statement = $pdo->prepare("
        SELECT *
        FROM recipes
        WHERE id = :id
    ");

    $statement->execute([
        'id' => $recipeId
    ]);

    $recipe = $statement->fetch(PDO::FETCH_ASSOC);

    return $recipe === false ? null : $recipe;
}

function runTests(PDO $pdo): void
{
    /*
    |--------------------------------------------------------------------------
    | 1. Prepare recipes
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

    $firstRecipe = $recipeIds[0];
    $secondRecipe = $recipeIds[1];
    $thirdRecipe = $recipeIds[2];

    $originalRecipe = getRecipe(
        $pdo,
        $firstRecipe
    );

    check(
        'Three existing recipes available',
        count($recipeIds) === 3
    );

    check(
        'Original recipe snapshot available',
        $originalRecipe !== null
    );

    /*
    |--------------------------------------------------------------------------
    | 2. Create temporary accounts
    |--------------------------------------------------------------------------
    */

    $userA = createTestUser(
        $pdo,
        'Temporary Removal Test A'
    );

    $userB = createTestUser(
        $pdo,
        'Temporary Removal Test B'
    );

    $userAId = (int) $userA['id'];
    $userBId = (int) $userB['id'];

    check(
        'Temporary users are independent',
        $userAId !== $userBId
    );

    /*
    |--------------------------------------------------------------------------
    | 3. Guest protection
    |--------------------------------------------------------------------------
    */

    Session::start();

    $service = new FavouriteService();

    check(
        'Initial session is unauthenticated',
        !AuthMiddleware::isAuthenticated()
    );

    expectRejection(
        'Guest cannot remove favourite',

        fn() => $service->removeFavourite([
            'recipe_id' => $firstRecipe
        ]),

        AuthenticationException::class
    );

    /*
    |--------------------------------------------------------------------------
    | 4. Prepare favourites for user A
    |--------------------------------------------------------------------------
    */

    Session::login($userA);

    $serviceA = new FavouriteService();

    $serviceA->addFavourite([
        'recipe_id' => $firstRecipe
    ]);

    $serviceA->addFavourite([
        'recipe_id' => $secondRecipe
    ]);

    check(
        'User A has two favourites',
        countFavourites($pdo, $userAId) === 2
    );

    /*
    |--------------------------------------------------------------------------
    | 5. Prepare favourites for user B
    |--------------------------------------------------------------------------
    */

    Session::login($userB);

    $serviceB = new FavouriteService();

    $serviceB->addFavourite([
        'recipe_id' => $firstRecipe
    ]);

    check(
        'User B has one favourite',
        countFavourites($pdo, $userBId) === 1
    );

    check(
        'Both users saved the same recipe',

        countFavourites(
            $pdo,
            $userAId,
            $firstRecipe
        ) === 1 &&

        countFavourites(
            $pdo,
            $userBId,
            $firstRecipe
        ) === 1
    );

    /*
    |--------------------------------------------------------------------------
    | 6. Remove favourite as user A
    |--------------------------------------------------------------------------
    */

    Session::login($userA);

    $serviceA = new FavouriteService();

    check(
        'User A authenticated',
        AuthMiddleware::getCurrentUserId()
            === $userAId
    );

    $result = $serviceA->removeFavourite([
        'recipe_id' => $firstRecipe
    ]);

    echo "Removal response: " .
        json_encode(
            $result,
            JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES
        ) .
        PHP_EOL;

    check(
        'Removal returns an array',
        is_array($result)
    );

    check(
        'Selected favourite removed',

        countFavourites(
            $pdo,
            $userAId,
            $firstRecipe
        ) === 0
    );

    check(
        'Service confirms unsaved status',

        $serviceA->isFavourite([
            'recipe_id' => $firstRecipe
        ]) === false
    );

    check(
        'User A has one remaining favourite',
        countFavourites($pdo, $userAId) === 1
    );

    check(
        'Second favourite preserved',

        countFavourites(
            $pdo,
            $userAId,
            $secondRecipe
        ) === 1
    );

    check(
        'User B favourite preserved',

        countFavourites(
            $pdo,
            $userBId,
            $firstRecipe
        ) === 1
    );

    check(
        'Original recipe remains unchanged',

        getRecipe($pdo, $firstRecipe)
            === $originalRecipe
    );

    /*
    |--------------------------------------------------------------------------
    | 7. Repeated removal
    |--------------------------------------------------------------------------
    */

    for ($attempt = 1; $attempt <= 3; $attempt++) {

        $serviceA->removeFavourite([
            'recipe_id' => $firstRecipe
        ]);

        check(
            "Repeated removal {$attempt}: no change",

            countFavourites(
                $pdo,
                $userAId
            ) === 1 &&

            countFavourites(
                $pdo,
                $userBId
            ) === 1
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 8. Remove an unsaved recipe
    |--------------------------------------------------------------------------
    */

    $serviceA->removeFavourite([
        'recipe_id' => $thirdRecipe
    ]);

    check(
        'Removing unsaved recipe is harmless',
        countFavourites($pdo, $userAId) === 1
    );

    /*
    |--------------------------------------------------------------------------
    | 9. Invalid recipe IDs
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

            "Invalid recipe ID: {$label}",

            fn() => $serviceA->removeFavourite([
                'recipe_id' => $value
            ]),

            InvalidArgumentException::class
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 10. Ownership and request protection
    |--------------------------------------------------------------------------
    */

    expectRejection(

        'Missing recipe ID rejected',

        fn() => $serviceA->removeFavourite([]),

        InvalidArgumentException::class
    );

    expectRejection(

        'External user ID rejected',

        fn() => $serviceA->removeFavourite([
            'recipe_id' => $firstRecipe,
            'user_id' => $userBId
        ]),

        InvalidArgumentException::class
    );

    expectRejection(

        'Unsupported field rejected',

        fn() => $serviceA->removeFavourite([
            'recipe_id' => $firstRecipe,
            'unsupported' => 'value'
        ]),

        InvalidArgumentException::class
    );

    check(
        'Invalid requests preserve user A favourites',
        countFavourites($pdo, $userAId) === 1
    );

    check(
        'Invalid requests preserve user B favourites',
        countFavourites($pdo, $userBId) === 1
    );

    /*
    |--------------------------------------------------------------------------
    | 11. Remove final favourite
    |--------------------------------------------------------------------------
    */

    $serviceA->removeFavourite([
        'recipe_id' => $secondRecipe
    ]);

    check(
        'User A favourites are now empty',
        countFavourites($pdo, $userAId) === 0
    );

    check(
        'Service count is zero',
        $serviceA->getFavouriteCount() === 0
    );

    check(
        'Saved recipe ID list is empty',
        $serviceA->getFavouriteRecipeIds() === []
    );

    check(
        'User B still has one favourite',
        countFavourites($pdo, $userBId) === 1
    );

    /*
    |--------------------------------------------------------------------------
    | 12. Verify independent removal by user B
    |--------------------------------------------------------------------------
    */

    Session::login($userB);

    $serviceB = new FavouriteService();

    $serviceB->removeFavourite([
        'recipe_id' => $firstRecipe
    ]);

    check(
        'User B can remove own favourite',
        countFavourites($pdo, $userBId) === 0
    );

    check(
        'User A remains unaffected',
        countFavourites($pdo, $userAId) === 0
    );

    check(
        'Original recipe still unchanged',

        getRecipe($pdo, $firstRecipe)
            === $originalRecipe
    );
}

/*
|--------------------------------------------------------------------------
| Execute and clean up
|--------------------------------------------------------------------------
*/

$initialCounts = databaseSnapshot($pdo);

ob_start();

echo "\n========================================\n";
echo "TASTEORA AI - REMOVE FAVOURITE TESTS\n";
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
                countFavourites($pdo, $id) === 0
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
echo "REMOVE FAVOURITE TEST RESULTS\n";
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
