<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit('CLI execution only.');
}

require_once __DIR__ .
    '/../../backend/api/controllers/RecipeSearchController.php';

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
echo "RECIPE SEARCH CONTROLLER TESTS" . PHP_EOL;
echo "========================================" . PHP_EOL;

/*
|--------------------------------------------------------------------------
| 1. Controller availability
|--------------------------------------------------------------------------
*/

check(
    'RecipeSearchController exists',
    class_exists(
        RecipeSearchController::class
    )
);

$reflection = new ReflectionClass(
    RecipeSearchController::class
);

check(
    'Controller is final',
    $reflection->isFinal()
);

/*
|--------------------------------------------------------------------------
| 2. Controller method contracts
|--------------------------------------------------------------------------
*/

$methods = [

    'search',

    'filters',

    'categories',

    'regions',

    'suggestions'
];

foreach ($methods as $method) {

    $exists = method_exists(
        RecipeSearchController::class,
        $method
    );

    check(
        "{$method}: method exists",
        $exists
    );

    if (!$exists) {
        continue;
    }

    $reflectionMethod =
        new ReflectionMethod(
            RecipeSearchController::class,
            $method
        );

    check(
        "{$method}: method is public",
        $reflectionMethod->isPublic()
    );

    check(
        "{$method}: method is static",
        $reflectionMethod->isStatic()
    );

    $parameters =
        $reflectionMethod->getParameters();

    check(
        "{$method}: accepts two parameters",
        count($parameters) === 2
    );

    check(
        "{$method}: accepts Request object",
        isset($parameters[0]) &&
        (string) $parameters[0]->getType()
            === Request::class
    );

    check(
        "{$method}: accepts route parameter array",
        isset($parameters[1]) &&
        (string) $parameters[1]->getType()
            === 'array'
    );

    check(
        "{$method}: route parameters optional",
        isset($parameters[1]) &&
        $parameters[1]->isOptional()
    );

    check(
        "{$method}: return type is void",
        (string)
            $reflectionMethod->getReturnType()
            === 'void'
    );

    check(
        "{$method}: callable controller handler",
        is_callable([
            RecipeSearchController::class,
            $method
        ])
    );
}

/*
|--------------------------------------------------------------------------
| 3. Dependency availability
|--------------------------------------------------------------------------
*/

$dependencies = [

    Request::class,

    Response::class,

    AuthMiddleware::class,

    RecipeSearchValidator::class,

    RecipeSearch::class,

    RecipeSearchMetadata::class,

    RecipeSearchSuggestion::class
];

foreach ($dependencies as $dependency) {

    check(
        "Dependency available: {$dependency}",
        class_exists($dependency)
    );
}

/*
|--------------------------------------------------------------------------
| 4. Internal helper methods
|--------------------------------------------------------------------------
*/

$helpers = [

    'requireSearchPermission',

    'validateAllowedParameters'
];

foreach ($helpers as $helper) {

    $exists = method_exists(
        RecipeSearchController::class,
        $helper
    );

    check(
        "{$helper}: helper exists",
        $exists
    );

    if (!$exists) {
        continue;
    }

    $method = new ReflectionMethod(
        RecipeSearchController::class,
        $helper
    );

    check(
        "{$helper}: helper is private",
        $method->isPrivate()
    );

    check(
        "{$helper}: helper is static",
        $method->isStatic()
    );
}

/*
|--------------------------------------------------------------------------
| 5. Model availability
|--------------------------------------------------------------------------
*/

$search = new RecipeSearch();

$metadata = new RecipeSearchMetadata();

$suggestions = new RecipeSearchSuggestion();

check(
    'Search model can be instantiated',
    $search instanceof RecipeSearch
);

check(
    'Metadata model can be instantiated',
    $metadata instanceof RecipeSearchMetadata
);

check(
    'Suggestion model can be instantiated',
    $suggestions instanceof RecipeSearchSuggestion
);

/*
|--------------------------------------------------------------------------
| 6. Model data contracts
|--------------------------------------------------------------------------
*/

$searchResult = $search->search([
    'limit' => 1
]);

check(
    'Search records available',
    isset($searchResult['records']) &&
    is_array($searchResult['records'])
);

check(
    'Search pagination available',
    isset($searchResult['pagination']) &&
    is_array($searchResult['pagination'])
);

check(
    'Normalized search filters available',
    isset($searchResult['filters']) &&
    is_array($searchResult['filters'])
);

$metadataResult = $metadata->getMetadata();

check(
    'Metadata categories available',
    isset($metadataResult['categories'])
);

check(
    'Metadata regions available',
    isset($metadataResult['regions'])
);

$suggestionResult = $suggestions->suggest(
    'Coconut'
);

check(
    'Suggestion records available',
    isset($suggestionResult['suggestions']) &&
    is_array($suggestionResult['suggestions'])
);

check(
    'Suggestion result count available',
    isset($suggestionResult['returned']) &&
    is_int($suggestionResult['returned'])
);

/*
|--------------------------------------------------------------------------
| Final report
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "CONTROLLER VERIFICATION RESULTS" . PHP_EOL;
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