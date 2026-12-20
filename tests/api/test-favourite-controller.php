<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../../backend/api/controllers/FavouriteController.php';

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

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "FAVOURITE CONTROLLER VERIFICATION" . PHP_EOL;
echo "========================================" . PHP_EOL;

$reflection = new ReflectionClass(
    FavouriteController::class
);

check(
    'FavouriteController exists',
    class_exists(FavouriteController::class)
);

check(
    'Controller is final',
    $reflection->isFinal()
);

/*
|--------------------------------------------------------------------------
| Verify public endpoint methods
|--------------------------------------------------------------------------
*/

$methods = [

    'index',

    'ids',

    'count',

    'summary',

    'show',

    'status',

    'store',

    'toggle',

    'destroy'
];

foreach ($methods as $name) {

    $exists = $reflection->hasMethod($name);

    check(
        "{$name}: method exists",
        $exists
    );

    if (!$exists) {
        continue;
    }

    $method = $reflection->getMethod($name);

    check(
        "{$name}: public method",
        $method->isPublic()
    );

    check(
        "{$name}: static method",
        $method->isStatic()
    );

    check(
        "{$name}: two parameters",
        $method->getNumberOfParameters() === 2
    );

    check(
        "{$name}: one required parameter",
        $method->getNumberOfRequiredParameters() === 1
    );

    $parameters = $method->getParameters();

    check(
        "{$name}: Request parameter",
        isset($parameters[0]) &&
        (string) $parameters[0]->getType()
            === Request::class
    );

    check(
        "{$name}: route parameters array",
        isset($parameters[1]) &&
        (string) $parameters[1]->getType()
            === 'array'
    );

    check(
        "{$name}: void return type",
        (string) $method->getReturnType()
            === 'void'
    );
}

/*
|--------------------------------------------------------------------------
| Verify private helper methods
|--------------------------------------------------------------------------
*/

$helpers = [

    'requireAccess',

    'validateQuery',

    'validateRecipeId',

    'getRouteRecipeId',

    'getRecipePayload',

    'requireEmptyBody',

    'requireRecipe'
];

foreach ($helpers as $name) {

    $exists = $reflection->hasMethod($name);

    check(
        "{$name}: helper exists",
        $exists
    );

    if (!$exists) {
        continue;
    }

    $method = $reflection->getMethod($name);

    check(
        "{$name}: private helper",
        $method->isPrivate()
    );

    check(
        "{$name}: static helper",
        $method->isStatic()
    );
}

/*
|--------------------------------------------------------------------------
| Verify dependencies
|--------------------------------------------------------------------------
*/

$dependencies = [

    Request::class,

    Response::class,

    FavouriteService::class,

    FavouriteValidator::class,

    AuthMiddleware::class,

    Recipe::class
];

foreach ($dependencies as $dependency) {

    check(
        "Dependency available: {$dependency}",
        class_exists($dependency)
    );
}

/*
|--------------------------------------------------------------------------
| Verify service call compatibility
|--------------------------------------------------------------------------
*/

$service = new ReflectionClass(
    FavouriteService::class
);

$expectedCalls = [

    'getFavourites' => 0,

    'getFavouriteRecipeIds' => 0,

    'getFavouriteCount' => 0,

    'getSummary' => 0,

    'getFavouriteDetails' => 1,

    'isFavourite' => 1,

    'addFavourite' => 1,

    'toggleFavourite' => 1,

    'removeFavourite' => 1
];

$constructor = $service->getConstructor();

check(
    'Service can be constructed without arguments',
    $constructor === null ||
    (
        $constructor->isPublic() &&
        $constructor->getNumberOfRequiredParameters() === 0
    )
);

foreach ($expectedCalls as $name => $arguments) {

    $exists = $service->hasMethod($name);

    check(
        "Service method available: {$name}",
        $exists
    );

    if (!$exists) {
        continue;
    }

    $method = $service->getMethod($name);

    check(
        "{$name}: accepts expected argument count",

        $method->isPublic() &&

        $method->getNumberOfRequiredParameters()
            <= $arguments &&

        (
            $method->isVariadic() ||

            $method->getNumberOfParameters()
                >= $arguments
        )
    );

    $parameters = $method->getParameters();

    if ($arguments === 1 && isset($parameters[0])) {

        echo "       Parameter type: " .
            (
                $parameters[0]->hasType()

                ? (string) $parameters[0]->getType()

                : 'not declared'
            ) .
            PHP_EOL;
    }
}

/*
|--------------------------------------------------------------------------
| Final report
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "FAVOURITE CONTROLLER RESULTS" . PHP_EOL;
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
