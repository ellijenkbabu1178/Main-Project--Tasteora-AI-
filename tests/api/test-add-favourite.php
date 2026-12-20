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
    '/../../backend/models/Favourite.php';

require_once __DIR__ .
    '/../../backend/services/FavouriteService.php';

require_once __DIR__ .
    '/../../backend/middleware/AuthMiddleware.php';

$pdo = getDatabaseConnection();

$passed = 0;
$failed = 0;

$temporaryUsers = [];

function check(
    string $label,
    bool $condition
): void {

    global $passed, $failed;

    if ($condition) {

        echo "[PASS] {$label}" . PHP_EOL;
        $passed++;

    } else {

        echo "[FAIL] {$label}" . PHP_EOL;
        $failed++;
    }
}

function expectRejection(
    string $label,
    callable $operation,
    array $allowedExceptions
): void {

    try {

        $operation();

        check($label, false);

    } catch (Throwable $exception) {

        $expected = false;

        foreach ($allowedExceptions as $type) {

            if ($exception instanceof $type) {

                $expected = true;
                break;
            }
        }

        check($label, $expected);

        echo "       Exception: " .
            get_class($exception) .
            PHP_EOL;

        if (!$expected) {

            echo "       Unexpected error: " .
                $exception->getMessage() .
                PHP_EOL;
        }
    }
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

        $sql .= "
            AND recipe_id = :recipe_id
        ";

        $parameters['recipe_id'] = $recipeId;
    }

    $statement = $pdo->prepare($sql);

    $statement->execute($parameters);

    return (int) $statement->fetchColumn();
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
            ->query(
                "SELECT COUNT(*) FROM {$table}"
            )
            ->fetchColumn();
    }

    return $counts;
}

function createTestUser(
    PDO $pdo,
    string $name
): array {

    global $temporaryUsers;

    $email = 'favourite.test.' .
        bin2hex(random_bytes(12)) .
        '@example.com';

    $password = bin2hex(random_bytes(24));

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
            $password,
            PASSWORD_BCRYPT
        )
    ]);

    $id = (int) $pdo->lastInsertId();

    $temporaryUsers[$id] = $email;

    $model = new User();

    $user = $model->getById($id);

    if ($user === null) {

        throw new RuntimeException(
            'Temporary user could not be retrieved.'
        );
    }

    return $user;
}

function findMissingRecipeId(PDO $pdo): int
{
    $statement = $pdo->prepare("
        SELECT COUNT(*)
        FROM recipes
        WHERE id = :id
    ");

    for ($id = 2147483647; $id > 2147483547; $id--) {

        $statement->execute([
            'id' => $id
        ]);

        if ((int) $statement->fetchColumn() === 0) {

            return $id;
        }
    }

    throw new RuntimeException(
        'Unable to identify an unused recipe ID.'
    );
}

function runTests(
    PDO $pdo,
    array $initialCounts
): void {

    global $temporaryUsers;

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

    check(
        'Unused recipe ID identified',
        $missingRecipe > 0
    );

    /*
    |--------------------------------------------------------------------------
    | 2. Create temporary accounts
    |--------------------------------------------------------------------------
    */

    $userA = createTestUser(
        $pdo,
        'Temporary Favourite Test A'
    );

    $userB = createTestUser(
        $pdo,
        'Temporary Favourite Test B'
    );

    $userAId = (int) $userA['id'];

    $userBId = (int) $userB['id'];

    check(
        'Temporary users have different IDs',
        $userAId !== $userBId
    );

    check(
        'User A starts with zero favourites',
        countFavourites($pdo, $userAId) === 0
    );

    check(
        'User B starts with zero favourites',
        countFavourites($pdo, $userBId) === 0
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

        'Guest cannot add a favourite',

        fn() => $service->addFavourite([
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

    check(
        'User A authenticated successfully',
        AuthMiddleware::getCurrentUserId()
            === $userAId
    );

    check(
        'User A has favourite permission',
        AuthMiddleware::hasPermission(
            'favourite.manage'
        )
    );

    /*
    |--------------------------------------------------------------------------
    | 5. Add first favourite
    |--------------------------------------------------------------------------
    */

    $result = $service->addFavourite([

        'recipe_id' => $firstRecipe
    ]);

    echo "First add response: " .
        json_encode(
            $result,
            JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES
        ) .
        PHP_EOL;

    check(
        'Add operation returns an array',
        is_array($result)
    );

    check(
        'First favourite saved in database',
        countFavourites(
            $pdo,
            $userAId,
            $firstRecipe
        ) === 1
    );

    check(
        'User A has one favourite',
        countFavourites($pdo, $userAId) === 1
    );

    check(
        'Service confirms saved status',
        $service->isFavourite(['recipe_id' => $firstRecipe])
            === true
    );

    check(
        'User B remains unaffected',
        countFavourites($pdo, $userBId) === 0
    );

    /*
    |--------------------------------------------------------------------------
    | 6. Duplicate prevention
    |--------------------------------------------------------------------------
    */

    for ($attempt = 1; $attempt <= 3; $attempt++) {

        $service->addFavourite([

            'recipe_id' => $firstRecipe
        ]);

        check(
            "Duplicate attempt {$attempt}: one record only",

            countFavourites(
                $pdo,
                $userAId,
                $firstRecipe
            ) === 1
        );
    }

    check(
        'Duplicate requests preserve total count',
        countFavourites($pdo, $userAId) === 1
    );

    /*
    |--------------------------------------------------------------------------
    | 7. Add another recipe
    |--------------------------------------------------------------------------
    */

    $service->addFavourite([

        'recipe_id' => $secondRecipe
    ]);

    check(
        'Second favourite saved successfully',
        countFavourites(
            $pdo,
            $userAId,
            $secondRecipe
        ) === 1
    );

    check(
        'User A now has two favourites',
        countFavourites($pdo, $userAId) === 2
    );

    check(
        'Service count matches database',
        $service->getFavouriteCount() === 2
    );

    $savedIds = array_map(
        'intval',
        $service->getFavouriteRecipeIds()
    );

    sort($savedIds);

    $expectedIds = [
        $firstRecipe,
        $secondRecipe
    ];

    sort($expectedIds);

    check(
        'Saved recipe IDs are correct',
        $savedIds === $expectedIds
    );

    /*
    |--------------------------------------------------------------------------
    | 8. Invalid recipe IDs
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

            fn() => $service->addFavourite([
                'recipe_id' => $value
            ]),

            [InvalidArgumentException::class]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 9. Missing and unsupported fields
    |--------------------------------------------------------------------------
    */

    expectRejection(

        'Missing recipe ID rejected',

        fn() => $service->addFavourite([]),

        [InvalidArgumentException::class]
    );

    expectRejection(

        'External user ID rejected',

        fn() => $service->addFavourite([

            'recipe_id' => $firstRecipe,

            'user_id' => $userBId
        ]),

        [InvalidArgumentException::class]
    );

    expectRejection(

        'Unsupported field rejected',

        fn() => $service->addFavourite([

            'recipe_id' => $firstRecipe,

            'unsupported' => 'value'
        ]),

        [InvalidArgumentException::class]
    );

    expectRejection(

        'Nonexistent recipe rejected',

        fn() => $service->addFavourite([

            'recipe_id' => $missingRecipe
        ]),

        [
            InvalidArgumentException::class,
            RuntimeException::class
        ]
    );

    check(
        'Invalid requests preserve user A favourites',
        countFavourites($pdo, $userAId) === 2
    );

    check(
        'Invalid requests preserve user B favourites',
        countFavourites($pdo, $userBId) === 0
    );

    /*
    |--------------------------------------------------------------------------
    | 10. User isolation
    |--------------------------------------------------------------------------
    */

    Session::login($userB);

    $serviceB = new FavouriteService();

    check(
        'User B authenticated successfully',
        AuthMiddleware::getCurrentUserId()
            === $userBId
    );

    check(
        'User B cannot see user A favourites',
        $serviceB->getFavouriteCount() === 0
    );

    $serviceB->addFavourite([

        'recipe_id' => $firstRecipe
    ]);

    check(
        'User B can independently save same recipe',
        countFavourites(
            $pdo,
            $userBId,
            $firstRecipe
        ) === 1
    );

    check(
        'User B has exactly one favourite',
        countFavourites($pdo, $userBId) === 1
    );

    check(
        'User A still has two favourites',
        countFavourites($pdo, $userAId) === 2
    );

    check(
        'User B cannot see second recipe as saved',
        $serviceB->isFavourite(['recipe_id' => $secondRecipe])
            === false
    );

    check(
        'Exactly three temporary favourites created',

        (int) $pdo->query("
            SELECT COUNT(*)
            FROM favourites
        ")->fetchColumn()

        === $initialCounts['favourites'] + 3
    );
}

/*
|--------------------------------------------------------------------------
| Execute tests and guarantee cleanup on normal exceptions
|--------------------------------------------------------------------------
*/

$initialCounts = databaseSnapshot($pdo);

// Buffer output so CLI session operations do not encounter
// headers-already-sent errors.
ob_start();

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "TASTEORA AI - ADD FAVOURITE TESTS" . PHP_EOL;
echo "========================================" . PHP_EOL;

try {

    runTests($pdo, $initialCounts);

} catch (Throwable $exception) {

    check('Test execution completed', false);

    echo "Execution error: " .
        $exception->getMessage() .
        PHP_EOL;

} finally {

    echo PHP_EOL;
    echo "TEMPORARY DATA CLEANUP" . PHP_EOL;

    try {

        Session::logout();

    } catch (Throwable $exception) {

        check('Test session cleanup', false);

        echo $exception->getMessage() . PHP_EOL;
    }

    foreach ($temporaryUsers as $id => $email) {

        try {

            // Exact ID and generated email prevent
            // accidental deletion of existing users.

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
                "Temporary favourites for user {$id} removed",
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

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "ADD FAVOURITE TEST RESULTS" . PHP_EOL;
echo "========================================" . PHP_EOL;

echo "Total tests : " .
    ($passed + $failed) . PHP_EOL;

echo "Passed      : {$passed}" . PHP_EOL;

echo "Failed      : {$failed}" . PHP_EOL;

echo "Status      : " .
    ($failed === 0 ? 'PASSED' : 'FAILED') .
    PHP_EOL;

echo "========================================" . PHP_EOL;

ob_end_flush();

exit($failed === 0 ? 0 : 1);
