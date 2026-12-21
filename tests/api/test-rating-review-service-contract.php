<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../../backend/config/database.php';

require_once __DIR__ .
    '/../../backend/validators/RatingReviewValidator.php';

require_once __DIR__ .
    '/../../backend/models/RatingReview.php';

require_once __DIR__ .
    '/../../backend/models/RatingStatistics.php';

require_once __DIR__ .
    '/../../backend/services/RatingReviewService.php';

$passed = 0;
$failed = 0;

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
| Format method signature
|--------------------------------------------------------------------------
*/

function formatMethod(
    ReflectionMethod $method
): string {

    $parameters = [];

    foreach ($method->getParameters() as $parameter) {

        $type = $parameter->hasType()

            ? (string) $parameter->getType() . ' '

            : '';

        $name = '$' . $parameter->getName();

        if ($parameter->isPassedByReference()) {

            $name = '&' . $name;
        }

        if ($parameter->isVariadic()) {

            $name = '...' . $name;
        }

        $default = '';

        if ($parameter->isDefaultValueAvailable()) {

            $default = ' = ' . var_export(

                $parameter->getDefaultValue(),

                true
            );
        }

        $parameters[] =

            $type . $name . $default;
    }

    $returnType = $method->hasReturnType()

        ? ': ' . (string) $method->getReturnType()

        : '';

    $static = $method->isStatic()

        ? 'static '

        : '';

    return

        'public ' .

        $static .

        'function ' .

        $method->getName() .

        '(' .

        implode(', ', $parameters) .

        ')' .

        $returnType;
}

/*
|--------------------------------------------------------------------------
| Verify class and required methods
|--------------------------------------------------------------------------
*/

function verifyClass(
    string $className,
    array $requiredMethods
): void {

    echo "\n";
    echo "========================================\n";
    echo "CLASS: {$className}\n";
    echo "========================================\n";

    $exists = class_exists($className);

    check(

        "{$className} exists",

        $exists
    );

    if (!$exists) {

        return;
    }

    $reflection = new ReflectionClass($className);

    foreach ($requiredMethods as $methodName) {

        $exists = $reflection->hasMethod($methodName);

        check(

            "{$className}::{$methodName} exists",

            $exists
        );

        if (!$exists) {

            continue;
        }

        $method = $reflection->getMethod($methodName);

        check(

            "{$methodName} is public",

            $method->isPublic()
        );

        echo "       Signature: " .

            formatMethod($method) .

            PHP_EOL;
    }
}

/*
|--------------------------------------------------------------------------
| 1. Rating and review validator
|--------------------------------------------------------------------------
*/

verifyClass(

    RatingReviewValidator::class,

    [

        'validate',

        'validateUserId',

        'validateRecipeId',

        'validateRatingReviewId',

        'validateRating',

        'validateReview',

        'normaliseRating',

        'normaliseReview',

        'validateUpdate',

        'getLimits'
    ]
);

/*
|--------------------------------------------------------------------------
| 2. Rating and review model
|--------------------------------------------------------------------------
*/

verifyClass(

    RatingReview::class,

    [

        'create',

        'getById',

        'getByUserAndRecipe',

        'getByRecipeId',

        'getByUserId',

        'getRecentReviews',

        'getWrittenReviewCount',

        'exists',

        'countByUser',

        'countByRecipe',

        'countAll',

        'update',

        'delete',

        'userExists',

        'recipeExists'
    ]
);

/*
|--------------------------------------------------------------------------
| 3. Rating statistics model
|--------------------------------------------------------------------------
*/

verifyClass(

    RatingStatistics::class,

    [

        'getRecipeStatistics',

        'getAverageRating',

        'getRatingDistribution',

        'getGlobalStatistics',

        'getHighestRatedRecipes',

        'getMostRatedRecipes',

        'getUnratedRecipes'
    ]
);

/*
|--------------------------------------------------------------------------
| 4. Rating and review service
|--------------------------------------------------------------------------
*/

verifyClass(

    RatingReviewService::class,

    [

        'createRating',

        'updateRating',

        'deleteRating',

        'getMyRating',

        'hasRated',

        'getMyRatings',

        'getMyRatingCount',

        'getRecipeReviews',

        'getRecentReviews',

        'getRecipeStatistics',

        'getHighestRatedRecipes',

        'getMostRatedRecipes',

        'getUnratedRecipes',

        'getGlobalStatistics'
    ]
);

/*
|--------------------------------------------------------------------------
| 5. Verify mutation method parameter types
|--------------------------------------------------------------------------
*/

echo "\n";
echo "MUTATION METHOD CONTRACTS\n";
echo "----------------------------------------\n";

$serviceReflection = new ReflectionClass(
    RatingReviewService::class
);

foreach ([

    'createRating',

    'updateRating',

    'deleteRating'

] as $methodName) {

    if (!$serviceReflection->hasMethod($methodName)) {

        check(
            "{$methodName} available",
            false
        );

        continue;
    }

    $method = $serviceReflection->getMethod(
        $methodName
    );

    $parameters = $method->getParameters();

    check(

        "{$methodName} accepts one parameter",

        count($parameters) === 1
    );

    if (count($parameters) === 1) {

        check(

            "{$methodName} accepts array payload",

            (string) $parameters[0]->getType()
                === 'array'
        );
    }
}

/*
|--------------------------------------------------------------------------
| 6. Inspect all public service signatures
|--------------------------------------------------------------------------
*/

echo "\n";
echo "COMPLETE SERVICE CONTRACT\n";
echo "----------------------------------------\n";

foreach (

    $serviceReflection->getMethods(
        ReflectionMethod::IS_PUBLIC
    )

    as $method

) {

    if ($method->isConstructor()) {

        continue;
    }

    echo formatMethod($method) . PHP_EOL;
}

/*
|--------------------------------------------------------------------------
| 7. Database integrity verification
|--------------------------------------------------------------------------
*/

echo "\n";
echo "DATABASE INTEGRITY\n";
echo "----------------------------------------\n";

try {

    $pdo = getDatabaseConnection();

    check(

        'Database connection available',

        $pdo instanceof PDO
    );

    $columns = $pdo->query(

        'SHOW COLUMNS FROM ratings_reviews'

    )->fetchAll(PDO::FETCH_ASSOC);

    $columnNames = array_column(
        $columns,
        'Field'
    );

    $requiredColumns = [

        'id',

        'user_id',

        'recipe_id',

        'rating',

        'review',

        'created_at',

        'updated_at'
    ];

    foreach ($requiredColumns as $column) {

        check(

            "Database column {$column} exists",

            in_array(

                $column,

                $columnNames,

                true
            )
        );
    }

    $duplicates = (int) $pdo->query("
        SELECT COUNT(*)
        FROM (
            SELECT user_id, recipe_id
            FROM ratings_reviews
            GROUP BY user_id, recipe_id
            HAVING COUNT(*) > 1
        ) AS duplicate_ratings
    ")->fetchColumn();

    check(

        'No duplicate user-recipe ratings',

        $duplicates === 0
    );

    $invalidRatings = (int) $pdo->query("
        SELECT COUNT(*)
        FROM ratings_reviews
        WHERE rating NOT BETWEEN 1 AND 5
           OR rating IS NULL
    ")->fetchColumn();

    check(

        'All ratings within valid range',

        $invalidRatings === 0
    );

    $orphans = (int) $pdo->query("
        SELECT COUNT(*)
        FROM ratings_reviews AS rr

        LEFT JOIN users AS u
            ON u.id = rr.user_id

        LEFT JOIN recipes AS r
            ON r.id = rr.recipe_id

        WHERE u.id IS NULL
           OR r.id IS NULL
    ")->fetchColumn();

    check(

        'No orphan rating records',

        $orphans === 0
    );

    $totalRatings = (int) $pdo->query("
        SELECT COUNT(*)
        FROM ratings_reviews
    ")->fetchColumn();

    $totalRecipes = (int) $pdo->query("
        SELECT COUNT(*)
        FROM recipes
    ")->fetchColumn();

    echo "\nCurrent database records:\n";

    echo "Recipes : {$totalRecipes}\n";

    echo "Ratings : {$totalRatings}\n";

} catch (Throwable $exception) {

    check(

        'Database integrity verification completed',

        false
    );

    echo "Database inspection failed.\n";
}

/*
|--------------------------------------------------------------------------
| Final report
|--------------------------------------------------------------------------
*/

echo "\n";
echo "========================================\n";
echo "RATING REVIEW SERVICE CONTRACT RESULTS\n";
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

exit($failed === 0 ? 0 : 1);
