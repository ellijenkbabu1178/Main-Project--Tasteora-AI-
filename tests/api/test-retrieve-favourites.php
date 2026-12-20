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

    $email = 'favourite.retrieve.' .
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
| Verify the actual detail method signature
|--------------------------------------------------------------------------
*/

function getFavouriteDetails(
    FavouriteService $service,
    int $recipeId
): mixed {

    $method = new ReflectionMethod(
        FavouriteService::class,
        'getFavouriteDetails'
    );

    $parameters = $method->getParameters();

    if (count($parameters) !== 1) {

        throw new RuntimeException(
            'Unexpected getFavouriteDetails signature.'
        );
    }

    $type = (string) $parameters[0]->getType();

    if ($type === 'array') {

        return $service->getFavouriteDetails([
            'recipe_id' => $recipeId
        ]);
    }

    if ($type === 'int') {

        return $service->getFavouriteDetails(
            $recipeId
        );
    }

    throw new RuntimeException(
        'Unsupported getFavouriteDetails parameter: ' .
        $type
    );
}

function verifyCollection(
    PDO $pdo,
    FavouriteService $service,
    int $userId,
    array $expectedIds,
    string $label
): void {

    $expectedIds = normaliseIds($expectedIds);

    $favourites = $service->getFavourites();

    $savedIds = $service->getFavouriteRecipeIds();

    $databaseIds = getDatabaseFavouriteIds(
        $pdo,
        $userId
    );

    check(
        "{$label}: favourites returns an array",
        is_array($favourites)
    );

    check(
        "{$label}: saved IDs returns an array",
        is_array($savedIds)
    );

    if (!is_array($favourites) ||
        !is_array($savedIds)) {

        throw new RuntimeException(
            'Unexpected collection response.'
        );
    }

    check(
        "{$label}: correct collection size",
        count($favourites) === count($expectedIds)
    );

    check(
        "{$label}: saved IDs are correct",
        normaliseIds($savedIds) === $expectedIds
    );

    check(
        "{$label}: database IDs are correct",
        $databaseIds === $expectedIds
    );

    check(
        "{$label}: service count is correct",
        $service->getFavouriteCount()
            === count($expectedIds)
    );

    $collectionIds = [];

    foreach ($favourites as $record) {

        if (!is_array($record) ||
            !isset($record['recipe_id'])) {

            throw new RuntimeException(
                'Unexpected favourite record structure.'
            );
        }

        $collectionIds[] =
            (int) $record['recipe_id'];
    }

    check(
        "{$label}: collection contains correct recipes",
        normaliseIds($collectionIds) === $expectedIds
    );

    check(
        "{$label}: no duplicate recipe IDs",
        count($savedIds) ===
            count(array_unique($savedIds))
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
        'Temporary Retrieval Test A'
    );

    $userB = createTestUser(
        $pdo,
        'Temporary Retrieval Test B'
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

        'Guest cannot retrieve favourites',

        fn() => $service->getFavourites(),

        AuthenticationException::class
    );

    expectRejection(

        'Guest cannot retrieve saved IDs',

        fn() => $service->getFavouriteRecipeIds(),

        AuthenticationException::class
    );

    expectRejection(

        'Guest cannot retrieve favourite details',

        fn() => getFavouriteDetails(
            $service,
            $firstRecipe
        ),

        AuthenticationException::class
    );

    /*
    |--------------------------------------------------------------------------
    | 4. Empty collection
    |--------------------------------------------------------------------------
    */

    Session::login($userA);

    $serviceA = new FavouriteService();

    verifyCollection(
        $pdo,
        $serviceA,
        $userAId,
        [],
        'User A empty collection'
    );

    /*
    |--------------------------------------------------------------------------
    | 5. Save two recipes
    |--------------------------------------------------------------------------
    */

    $serviceA->addFavourite([
        'recipe_id' => $firstRecipe
    ]);

    $serviceA->addFavourite([
        'recipe_id' => $secondRecipe
    ]);

    verifyCollection(
        $pdo,
        $serviceA,
        $userAId,
        [$firstRecipe, $secondRecipe],
        'User A saved collection'
    );

    /*
    |--------------------------------------------------------------------------
    | 6. Inspect collection response
    |--------------------------------------------------------------------------
    */

    $favourites = $serviceA->getFavourites();

    echo "\nFAVOURITE COLLECTION RESPONSE\n";

    echo json_encode(
        $favourites,
        JSON_PRETTY_PRINT |
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES |
        JSON_THROW_ON_ERROR
    ) . PHP_EOL;

    foreach ($favourites as $record) {

        $recipeId = (int) $record['recipe_id'];

        $statement = $pdo->prepare("
            SELECT *
            FROM recipes
            WHERE id = :id
        ");

        $statement->execute([
            'id' => $recipeId
        ]);

        $recipe = $statement->fetch(
            PDO::FETCH_ASSOC
        );

        check(
            "Recipe {$recipeId}: original exists",
            $recipe !== false
        );

        check(
            "Recipe {$recipeId}: belongs to collection",

            in_array(
                $recipeId,
                [$firstRecipe, $secondRecipe],
                true
            )
        );

        foreach (
            ['password', 'email', 'password_hash']
            as $field
        ) {

            check(
                "Recipe {$recipeId}: no {$field} exposure",

                !array_key_exists($field, $record)
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 7. Retrieve detailed favourite
    |--------------------------------------------------------------------------
    */

    $details = getFavouriteDetails(
        $serviceA,
        $firstRecipe
    );

    echo "\nFAVOURITE DETAILS RESPONSE\n";

    echo json_encode(
        $details,
        JSON_PRETTY_PRINT |
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES |
        JSON_THROW_ON_ERROR
    ) . PHP_EOL;

    check(
        'Saved recipe details returns an array',
        is_array($details)
    );

    if (is_array($details)) {

        check(
            'Detailed recipe ID is correct',

            (int) ($details['recipe_id'] ?? 0)
                === $firstRecipe
        );

        check(
            'Details do not expose password',

            !array_key_exists(
                'password',
                $details
            )
        );

        check(
            'Details do not expose email',

            !array_key_exists(
                'email',
                $details
            )
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 8. Verify saved and unsaved states
    |--------------------------------------------------------------------------
    */

    check(
        'First recipe is saved',

        $serviceA->isFavourite([
            'recipe_id' => $firstRecipe
        ]) === true
    );

    check(
        'Second recipe is saved',

        $serviceA->isFavourite([
            'recipe_id' => $secondRecipe
        ]) === true
    );

    check(
        'Third recipe is not saved',

        $serviceA->isFavourite([
            'recipe_id' => $thirdRecipe
        ]) === false
    );

    /*
    |--------------------------------------------------------------------------
    | 9. Verify user isolation
    |--------------------------------------------------------------------------
    */

    Session::login($userB);

    $serviceB = new FavouriteService();

    verifyCollection(
        $pdo,
        $serviceB,
        $userBId,
        [],
        'User B empty collection'
    );

    $serviceB->addFavourite([
        'recipe_id' => $thirdRecipe
    ]);

    verifyCollection(
        $pdo,
        $serviceB,
        $userBId,
        [$thirdRecipe],
        'User B independent collection'
    );

    check(
        'User B cannot see first recipe as saved',

        $serviceB->isFavourite([
            'recipe_id' => $firstRecipe
        ]) === false
    );

    check(
        'User B cannot see second recipe as saved',

        $serviceB->isFavourite([
            'recipe_id' => $secondRecipe
        ]) === false
    );

    /*
    |--------------------------------------------------------------------------
    | 10. Switch back to user A
    |--------------------------------------------------------------------------
    */

    Session::login($userA);

    $serviceA = new FavouriteService();

    verifyCollection(
        $pdo,
        $serviceA,
        $userAId,
        [$firstRecipe, $secondRecipe],
        'User A collection preserved'
    );

    /*
    |--------------------------------------------------------------------------
    | 11. Verify retrieval after removal
    |--------------------------------------------------------------------------
    */

    $serviceA->removeFavourite([
        'recipe_id' => $firstRecipe
    ]);

    verifyCollection(
        $pdo,
        $serviceA,
        $userAId,
        [$secondRecipe],
        'Collection after removal'
    );

    /*
    |--------------------------------------------------------------------------
    | 12. Verify retrieval after toggle
    |--------------------------------------------------------------------------
    */

    $serviceA->toggleFavourite([
        'recipe_id' => $secondRecipe
    ]);

    verifyCollection(
        $pdo,
        $serviceA,
        $userAId,
        [],
        'Collection after final toggle'
    );

    check(
        'User B favourite remains preserved',

        getDatabaseFavouriteIds(
            $pdo,
            $userBId
        ) === [$thirdRecipe]
    );

    /*
    |--------------------------------------------------------------------------
    | 13. Verify retrieval does not modify data
    |--------------------------------------------------------------------------
    */

    $before = databaseSnapshot($pdo);

    for ($attempt = 1; $attempt <= 5; $attempt++) {

        $serviceA->getFavourites();

        $serviceA->getFavouriteRecipeIds();

        $serviceA->getFavouriteCount();
    }

    $after = databaseSnapshot($pdo);

    check(
        'Repeated retrieval preserves table counts',
        $before === $after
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
echo "TASTEORA AI - RETRIEVE FAVOURITES TESTS\n";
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
echo "RETRIEVE FAVOURITES TEST RESULTS\n";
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
