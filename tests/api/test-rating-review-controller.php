<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../../backend/api/controllers/RatingReviewController.php';

$passed = 0;
$failed = 0;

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

echo "\n";
echo "========================================\n";
echo "RATING REVIEW CONTROLLER TEST\n";
echo "========================================\n";

$controller = new ReflectionClass(
    RatingReviewController::class
);

check(
    'Controller class exists',
    class_exists(RatingReviewController::class)
);

check(
    'Controller class is final',
    $controller->isFinal()
);

/*
|--------------------------------------------------------------------------
| Controller method verification
|--------------------------------------------------------------------------
*/

$methods = [
    'store',
    'update',
    'destroy',
    'myRating',
    'status',
    'myRatings',
    'myCount',
    'reviews',
    'recent',
    'statistics',
    'highestRated',
    'mostRated',
    'unrated',
    'globalStatistics'
];

foreach ($methods as $methodName) {

    echo "\nTesting {$methodName}\n";

    $exists = $controller->hasMethod($methodName);

    check("{$methodName} exists", $exists);

    if (!$exists) {
        continue;
    }

    $method = $controller->getMethod($methodName);

    $parameters = $method->getParameters();

    check(
        "{$methodName} is public",
        $method->isPublic()
    );

    check(
        "{$methodName} is static",
        $method->isStatic()
    );

    check(
        "{$methodName} accepts two parameters",
        count($parameters) === 2
    );

    check(
        "{$methodName} first parameter is Request",
        isset($parameters[0]) &&
        (string) $parameters[0]->getType()
            === Request::class
    );

    check(
        "{$methodName} second parameter is array",
        isset($parameters[1]) &&
        (string) $parameters[1]->getType()
            === 'array'
    );

    check(
        "{$methodName} route parameters optional",
        isset($parameters[1]) &&
        $parameters[1]->isOptional()
    );

    check(
        "{$methodName} returns void",
        (string) $method->getReturnType()
            === 'void'
    );

    check(
        "{$methodName} is callable",
        is_callable([
            RatingReviewController::class,
            $methodName
        ])
    );
}

/*
|--------------------------------------------------------------------------
| Verify actual service contracts
|--------------------------------------------------------------------------
*/

echo "\n";
echo "SERVICE CALL COMPATIBILITY\n";
echo "----------------------------------------\n";

$service = new ReflectionClass(
    RatingReviewService::class
);

/*
|--------------------------------------------------------------------------
| Mutation methods: array payload
|--------------------------------------------------------------------------
*/

foreach ([
    'createRating',
    'updateRating',
    'deleteRating'
] as $methodName) {

    if (!$service->hasMethod($methodName)) {

        check("{$methodName} exists", false);

        continue;
    }

    $method = $service->getMethod($methodName);

    $parameters = $method->getParameters();

    check(
        "{$methodName} accepts array payload",

        $method->isPublic() &&
        count($parameters) === 1 &&
        (string) $parameters[0]->getType()
            === 'array'
    );
}

/*
|--------------------------------------------------------------------------
| Retrieval methods: individual parameters
|--------------------------------------------------------------------------
*/

$contracts = [

    'getMyRating' => [
        'recipeId'
    ],

    'hasRated' => [
        'recipeId'
    ],

    'getMyRatings' => [
        'page',
        'limit',
        'sort'
    ],

    'getRecipeReviews' => [
        'recipeId',
        'page',
        'limit',
        'sort',
        'ratingFilter',
        'writtenOnly'
    ],

    'getRecentReviews' => [
        'limit'
    ],

    'getRecipeStatistics' => [
        'recipeId'
    ],

    'getHighestRatedRecipes' => [
        'limit',
        'minimumRatings'
    ],

    'getMostRatedRecipes' => [
        'limit',
        'minimumRatings'
    ],

    'getUnratedRecipes' => [
        'limit'
    ],

    'getMyRatingCount' => [],

    'getGlobalStatistics' => []
];

foreach ($contracts as $methodName => $expected) {

    if (!$service->hasMethod($methodName)) {

        check("{$methodName} exists", false);

        continue;
    }

    $method = $service->getMethod($methodName);

    $actual = [];

    foreach ($method->getParameters() as $parameter) {

        $actual[] = $parameter->getName();
    }

    check(
        "{$methodName} parameter contract matches",

        $method->isPublic() &&
        $actual === $expected
    );

    echo "       Parameters: " .
        implode(', ', $actual) .
        PHP_EOL;
}

/*
|--------------------------------------------------------------------------
| Verify corrected controller calls
|--------------------------------------------------------------------------
*/

echo "\n";
echo "CONTROLLER CALL VERIFICATION\n";
echo "----------------------------------------\n";

$source = file_get_contents(
    __DIR__ .
    '/../../backend/api/controllers/RatingReviewController.php'
);

$source = preg_replace('/\s+/', '', $source);

$expectedCalls = [

    'getMyRating' =>
        '->getMyRating($recipeId)',

    'hasRated' =>
        '->hasRated($recipeId)',

    'getMyRatings' =>
        '->getMyRatings($pagination[\'page\'],$pagination[\'limit\'],$sort)',

    'getRecipeReviews' =>
        '->getRecipeReviews($recipeId,$pagination[\'page\'],$pagination[\'limit\'],$sort,$ratingFilter,$writtenOnly)',

    'getRecentReviews' =>
        '->getRecentReviews($limit)',

    'getRecipeStatistics' =>
        '->getRecipeStatistics($recipeId)',

    'getHighestRatedRecipes' =>
        '->getHighestRatedRecipes($limit,$minimumRatings)',

    'getMostRatedRecipes' =>
        '->getMostRatedRecipes($limit,$minimumRatings)',

    'getUnratedRecipes' =>
        '->getUnratedRecipes($limit)'
];

foreach ($expectedCalls as $methodName => $call) {

    check(
        "{$methodName} controller call corrected",
        str_contains($source, $call)
    );

    check(
        "{$methodName} no incorrect array call",
        !str_contains(
            $source,
            '->' . $methodName . '(['
        )
    );
}

/*
|--------------------------------------------------------------------------
| Final report
|--------------------------------------------------------------------------
*/

echo "\n";
echo "========================================\n";
echo "RATING REVIEW CONTROLLER RESULTS\n";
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
