<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../../backend/services/FavouriteService.php';

require_once __DIR__ .
    '/../../backend/models/Favourite.php';

require_once __DIR__ .
    '/../../backend/validators/FavouriteValidator.php';

require_once __DIR__ .
    '/../../backend/middleware/AuthMiddleware.php';

require_once __DIR__ .
    '/../../backend/config/database.php';

$passed = 0;
$failed = 0;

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

function verifyMethods(
    string $className,
    array $methods
): void {

    echo PHP_EOL;
    echo strtoupper($className) . PHP_EOL;
    echo str_repeat('-', 45) . PHP_EOL;

    $exists = class_exists($className);

    check(
        "{$className} class exists",
        $exists
    );

    if (!$exists) {
        return;
    }

    $reflection = new ReflectionClass($className);

    foreach ($methods as $methodName) {

        $exists = $reflection->hasMethod(
            $methodName
        );

        check(
            "{$className}::{$methodName} exists",
            $exists
        );

        if (!$exists) {
            continue;
        }

        $method = $reflection->getMethod(
            $methodName
        );

        check(
            "{$methodName} is public",
            $method->isPublic()
        );

        $parameters = [];

        foreach (
            $method->getParameters() as $parameter
        ) {

            $type = $parameter->hasType()
                ? (string) $parameter->getType()
                : 'mixed';

            $signature =
                $type . ' $' . $parameter->getName();

            if ($parameter->isOptional()) {

                $signature .= ' [optional]';
            }

            $parameters[] = $signature;
        }

        $returnType = $method->hasReturnType()
            ? (string) $method->getReturnType()
            : 'not declared';

        echo "       Signature: ";

        if ($method->isStatic()) {
            echo "static ";
        }

        echo $methodName .
            '(' .
            implode(', ', $parameters) .
            '): ' .
            $returnType .
            PHP_EOL;
    }
}

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "TASTEORA AI - FAVOURITE SERVICE CONTRACT" . PHP_EOL;
echo "========================================" . PHP_EOL;

/*
|--------------------------------------------------------------------------
| 1. Favourite service methods
|--------------------------------------------------------------------------
*/

verifyMethods(
    FavouriteService::class,
    [
        'addFavourite',
        'removeFavourite',
        'toggleFavourite',
        'getFavourites',
        'getFavouriteRecipeIds',
        'getFavouriteDetails',
        'isFavourite',
        'getFavouriteCount',
        'getSummary'
    ]
);

/*
|--------------------------------------------------------------------------
| 2. Favourite model methods
|--------------------------------------------------------------------------
*/

verifyMethods(
    Favourite::class,
    [
        'create',
        'getById',
        'getByUserAndRecipe',
        'getByUserId',
        'getFavouriteRecipeIds',
        'getDetailedFavourite',
        'exists',
        'countByUser',
        'delete',
        'deleteById',
        'toggle',
        'userExists',
        'recipeExists'
    ]
);

/*
|--------------------------------------------------------------------------
| 3. Favourite validator methods
|--------------------------------------------------------------------------
*/

verifyMethods(
    FavouriteValidator::class,
    [
        'validate',
        'validateUserId',
        'validateRecipeId',
        'validateFavouriteId'
    ]
);

/*
|--------------------------------------------------------------------------
| 4. Authentication middleware methods
|--------------------------------------------------------------------------
*/

verifyMethods(
    AuthMiddleware::class,
    [
        'getCurrentUser',
        'getCurrentUserId',
        'isAuthenticated',
        'requireLogin',
        'requirePermission',
        'hasPermission'
    ]
);

/*
|--------------------------------------------------------------------------
| 5. Database connection
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "DATABASE CONTRACT" . PHP_EOL;

$pdo = getDatabaseConnection();

check(
    'Database connection is available',
    $pdo instanceof PDO
);

/*
|--------------------------------------------------------------------------
| 6. Verify required columns
|--------------------------------------------------------------------------
*/

$statement = $pdo->query(
    "SHOW COLUMNS FROM favourites"
);

$columns = $statement->fetchAll(
    PDO::FETCH_ASSOC
);

$columnNames = array_column(
    $columns,
    'Field'
);

foreach (
    [
        'id',
        'user_id',
        'recipe_id',
        'created_at'
    ] as $column
) {

    check(
        "Required column exists: {$column}",
        in_array(
            $column,
            $columnNames,
            true
        )
    );
}

/*
|--------------------------------------------------------------------------
| 7. Verify unique user-recipe relationship
|--------------------------------------------------------------------------
*/

$statement = $pdo->query(
    "SHOW INDEX FROM favourites"
);

$indexes = $statement->fetchAll(
    PDO::FETCH_ASSOC
);

$uniqueIndexes = [];

foreach ($indexes as $index) {

    if ((int) $index['Non_unique'] !== 0) {
        continue;
    }

    $uniqueIndexes[$index['Key_name']]
        [(int) $index['Seq_in_index']] =
            $index['Column_name'];
}

$hasUniqueRelationship = false;

foreach ($uniqueIndexes as $indexColumns) {

    ksort($indexColumns);

    $names = array_values($indexColumns);

    sort($names);

    if ($names === ['recipe_id', 'user_id']) {

        $hasUniqueRelationship = true;
        break;
    }
}

check(
    'Unique user-recipe constraint exists',
    $hasUniqueRelationship
);

/*
|--------------------------------------------------------------------------
| 8. Verify foreign keys
|--------------------------------------------------------------------------
*/

$statement = $pdo->query("
    SELECT
        COLUMN_NAME,
        REFERENCED_TABLE_NAME,
        REFERENCED_COLUMN_NAME
    FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'favourites'
      AND REFERENCED_TABLE_NAME IS NOT NULL
");

$foreignKeys = $statement->fetchAll(
    PDO::FETCH_ASSOC
);

$relationships = [];

foreach ($foreignKeys as $foreignKey) {

    $relationships[
        $foreignKey['COLUMN_NAME']
    ] =
        $foreignKey['REFERENCED_TABLE_NAME'] .
        '.' .
        $foreignKey['REFERENCED_COLUMN_NAME'];
}

check(
    'User foreign key references users.id',
    ($relationships['user_id'] ?? null)
        === 'users.id'
);

check(
    'Recipe foreign key references recipes.id',
    ($relationships['recipe_id'] ?? null)
        === 'recipes.id'
);

/*
|--------------------------------------------------------------------------
| 9. Check duplicate records
|--------------------------------------------------------------------------
*/

$duplicateCount = (int) $pdo->query("
    SELECT COUNT(*)
    FROM (
        SELECT user_id, recipe_id
        FROM favourites
        GROUP BY user_id, recipe_id
        HAVING COUNT(*) > 1
    ) AS duplicate_records
")->fetchColumn();

check(
    'No duplicate favourites',
    $duplicateCount === 0
);

/*
|--------------------------------------------------------------------------
| 10. Check orphaned records
|--------------------------------------------------------------------------
*/

$orphanCount = (int) $pdo->query("
    SELECT COUNT(*)
    FROM favourites f
    LEFT JOIN users u
        ON u.id = f.user_id
    LEFT JOIN recipes r
        ON r.id = f.recipe_id
    WHERE u.id IS NULL
       OR r.id IS NULL
")->fetchColumn();

check(
    'No orphaned favourites',
    $orphanCount === 0
);

/*
|--------------------------------------------------------------------------
| 11. Current database summary
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "DATABASE SUMMARY" . PHP_EOL;

foreach (
    ['users', 'recipes', 'favourites'] as $table
) {

    $count = (int) $pdo->query(
        "SELECT COUNT(*) FROM {$table}"
    )->fetchColumn();

    printf(
        "%-15s : %d\n",
        $table,
        $count
    );
}

/*
|--------------------------------------------------------------------------
| Final report
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "FAVOURITE SERVICE CONTRACT RESULTS" . PHP_EOL;
echo "========================================" . PHP_EOL;

echo "Total tests : " .
    ($passed + $failed) . PHP_EOL;

echo "Passed      : {$passed}" . PHP_EOL;
echo "Failed      : {$failed}" . PHP_EOL;

echo "Status      : " .
    ($failed === 0 ? 'PASSED' : 'FAILED') .
    PHP_EOL;

echo "========================================" . PHP_EOL;

exit($failed === 0 ? 0 : 1);
