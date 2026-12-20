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
    array $exceptionTypes
): void {

    try {

        $operation();

        check($label, false);

    } catch (Throwable $exception) {

        $expected = false;

        foreach ($exceptionTypes as $type) {

            if ($exception instanceof $type) {
                $expected = true;
                break;
            }
        }

        check($label, $expected);

        echo "       Exception: " .
            get_class($exception) . PHP_EOL;

        if (!$expected) {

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

    $email = 'favourite.toggle.' .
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

    $userModel = new User();

    $user = $userModel->getById($id);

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

function findMissingRecipeId(PDO $pdo): int
{
    $statement = $pdo->prepare("
        SELECT COUNT(*)
        FROM recipes
        WHERE id = :id
    ");

    for (
        $id = 2147483647;
        $id > 2147483547;
        $id--
    ) {

        $statement->execute([
            'id' => $id
        ]);

        if ((int) $statement->fetchColumn() === 0) {
            return $id;
        }
    }

    throw new RuntimeException(
        'No unused recipe ID found.'
    );
}

function verifyToggle(
    PDO $pdo,
    FavouriteService $service,
    int $userId,
    int $recipeId,
    bool $expectedState,
    int $expectedTotal,
    string $label
): void {

    $result = $service->toggleFavourite([
        'recipe_id' => $recipeId
    ]);

    echo PHP_EOL;
    echo "{$label} response: " .
        json_encode(
            $result,
            JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES
        ) .
        PHP_EOL;

    $expectedAction = $expectedState
        ? 'added'
        : 'removed';

    check(
        "{$label}: action is correct",
        ($result['action'] ?? null)
            === $expectedAction
    );

    check(
        "{$label}: saved state is correct",
        ($result['is_favourite'] ?? null)
            === $expectedState
    );

    check(
        "{$label}: recipe ID is correct",
        (int) ($result['recipe_id'] ?? 0)
            === $recipeId
    );

    check(
        "{$label}: total favourites is correct",
        ($result['total_favourites'] ?? null)
            === $expectedTotal
    );

    check(
        "{$label}: database relationship is correct",

        countFavourites(
            $pdo,
            $userId,
            $recipeId
        ) === ($expectedState ? 1 : 0)
    );

    check(
        "{$label}: database total is correct",

        countFavourites($pdo, $userId)
            === $expectedTotal
    );

    check(
        "{$label}: service status matches",

        $service->isFavourite([
            'recipe_id' => $recipeId
        ]) === $expectedState
    );

    check(
        "{$label}: service count matches",

        $service->getFavouriteCount()
            === $expectedTotal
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
            LIMIT 2
        ")->fetchAll(PDO::FETCH_COLUMN)
    );

    if (count($recipeIds) < 2) {

        throw new RuntimeException(
            'At least two recipes are required.'
        );
    }

    $firstRecipe = $recipeIds[0];

    $secondRecipe = $recipeIds[1];

    $missingRecipe = findMissingRecipeId($pdo);

    check(
        'Two existing recipes available',
        count($recipeIds) === 2
    );

    /*
    |--------------------------------------------------------------------------
    | 2. Create temporary users
    |--------------------------------------------------------------------------
    */

    $userA = createTestUser(
        $pdo,
        'Temporary Toggle Test A'
    );

    $userB = createTestUser(
        $pdo,
        'Temporary Toggle Test B'
    );

    $userAId = (int) $userA['id'];

    $userBId = (int) $userB['id'];

    check(
        'Temporary users are independent',
        $userAId !== $userBId
    );

    check(
        'User A starts with no favourites',
        countFavourites($pdo, $userAId) === 0
    );

    check(
        'User B starts with no favourites',
        countFavourites($pdo, $userBId) === 0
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

        'Guest cannot toggle favourite',

        fn() => $service->toggleFavourite([
            'recipe_id' => $firstRecipe
        ]),

        [AuthenticationException::class]
    );

    /*
    |--------------------------------------------------------------------------
    | 4. Authenticate user A
    |--------------------------------------------------------------------------
    */

    Session::login($userA);

    $serviceA = new FavouriteService();

    check(
        'User A authenticated successfully',

        AuthMiddleware::getCurrentUserId()
            === $userAId
    );

    /*
    |--------------------------------------------------------------------------
    | 5. First toggle: add
    |--------------------------------------------------------------------------
    */

    verifyToggle(
        $pdo,
        $serviceA,
        $userAId,
        $firstRecipe,
        true,
        1,
        'First toggle'
    );

    /*
    |--------------------------------------------------------------------------
    | 6. Second toggle: remove
    |--------------------------------------------------------------------------
    */

    verifyToggle(
        $pdo,
        $serviceA,
        $userAId,
        $firstRecipe,
        false,
        0,
        'Second toggle'
    );

    /*
    |--------------------------------------------------------------------------
    | 7. Repeated state changes
    |--------------------------------------------------------------------------
    */

    for ($attempt = 1; $attempt <= 10; $attempt++) {

        $expectedState = $attempt % 2 !== 0;

        verifyToggle(
            $pdo,
            $serviceA,
            $userAId,
            $firstRecipe,
            $expectedState,
            $expectedState ? 1 : 0,
            "Repeated toggle {$attempt}"
        );
    }

    check(
        'Ten repeated toggles restore initial state',
        countFavourites($pdo, $userAId) === 0
    );

    /*
    |--------------------------------------------------------------------------
    | 8. Multiple recipes
    |--------------------------------------------------------------------------
    */

    verifyToggle(
        $pdo,
        $serviceA,
        $userAId,
        $firstRecipe,
        true,
        1,
        'Save first recipe'
    );

    verifyToggle(
        $pdo,
        $serviceA,
        $userAId,
        $secondRecipe,
        true,
        2,
        'Save second recipe'
    );

    verifyToggle(
        $pdo,
        $serviceA,
        $userAId,
        $firstRecipe,
        false,
        1,
        'Remove first recipe'
    );

    check(
        'Second recipe remains saved',

        countFavourites(
            $pdo,
            $userAId,
            $secondRecipe
        ) === 1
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

            fn() => $serviceA->toggleFavourite([
                'recipe_id' => $value
            ]),

            [InvalidArgumentException::class]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 10. Request validation
    |--------------------------------------------------------------------------
    */

    expectRejection(

        'Missing recipe ID rejected',

        fn() => $serviceA->toggleFavourite([]),

        [InvalidArgumentException::class]
    );

    expectRejection(

        'External user ID rejected',

        fn() => $serviceA->toggleFavourite([
            'recipe_id' => $firstRecipe,
            'user_id' => $userBId
        ]),

        [InvalidArgumentException::class]
    );

    expectRejection(

        'Unsupported field rejected',

        fn() => $serviceA->toggleFavourite([
            'recipe_id' => $firstRecipe,
            'unsupported' => 'value'
        ]),

        [InvalidArgumentException::class]
    );

    expectRejection(

        'Nonexistent recipe rejected',

        fn() => $serviceA->toggleFavourite([
            'recipe_id' => $missingRecipe
        ]),

        [
            InvalidArgumentException::class,
            RuntimeException::class
        ]
    );

    check(
        'Invalid requests preserve user A favourites',
        countFavourites($pdo, $userAId) === 1
    );

    check(
        'Invalid requests preserve user B favourites',
        countFavourites($pdo, $userBId) === 0
    );

    /*
    |--------------------------------------------------------------------------
    | 11. User isolation
    |--------------------------------------------------------------------------
    */

    Session::login($userB);

    $serviceB = new FavouriteService();

    check(
        'User B authenticated successfully',

        AuthMiddleware::getCurrentUserId()
            === $userBId
    );

    verifyToggle(
        $pdo,
        $serviceB,
        $userBId,
        $secondRecipe,
        true,
        1,
        'User B saves shared recipe'
    );

    check(
        'User A favourite remains unchanged',

        countFavourites(
            $pdo,
            $userAId,
            $secondRecipe
        ) === 1
    );

    verifyToggle(
        $pdo,
        $serviceB,
        $userBId,
        $secondRecipe,
        false,
        0,
        'User B removes shared recipe'
    );

    check(
        'User B removal does not affect user A',

        countFavourites(
            $pdo,
            $userAId,
            $secondRecipe
        ) === 1
    );

    /*
    |--------------------------------------------------------------------------
    | 12. Final toggle
    |--------------------------------------------------------------------------
    */

    Session::login($userA);

    $serviceA = new FavouriteService();

    verifyToggle(
        $pdo,
        $serviceA,
        $userAId,
        $secondRecipe,
        false,
        0,
        'User A final toggle'
    );

    check(
        'User A saved recipe IDs are empty',

        $serviceA->getFavouriteRecipeIds() === []
    );

    check(
        'Both temporary users have no favourites',

        countFavourites($pdo, $userAId) === 0 &&

        countFavourites($pdo, $userBId) === 0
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
echo "TASTEORA AI - TOGGLE FAVOURITE TESTS\n";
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
echo "TOGGLE FAVOURITE TEST RESULTS\n";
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
