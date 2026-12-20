<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../../backend/api/core/Request.php';

require_once __DIR__ .
    '/../../backend/api/core/Response.php';

require_once __DIR__ .
    '/../../backend/api/core/Router.php';

require_once __DIR__ .
    '/../../backend/api/routes/api.php';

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

function makeRequest(
    string $method,
    string $path
): Request {

    return new Request(
        [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => '/api/v1' . $path,
            'REMOTE_ADDR' => '127.0.0.1'
        ],
        [],
        ''
    );
}

echo "\n========================================\n";
echo "TASTEORA AI - API ROUTE REGRESSION\n";
echo "========================================\n";

try {

    $router = new Router('/api/v1');

    registerApiRoutes($router);

    check(
        'Exactly 42 API routes registered',
        $router->countRoutes() === 42
    );

    echo "Actual registered routes: " .
        $router->countRoutes() . PHP_EOL;

    /*
    |--------------------------------------------------------------------------
    | All registered API routes
    |--------------------------------------------------------------------------
    */

    $routes = [

        // Application and security

        ['GET', '/', []],

        ['GET', '/health', []],

        ['GET', '/csrf-token', []],

        // Authentication

        ['POST', '/auth/register', []],

        ['POST', '/auth/login', []],

        ['POST', '/auth/logout', []],

        ['GET', '/auth/me', []],

        ['GET', '/auth/status', []],

        ['POST', '/auth/change-password', []],

        // Profile

        ['GET', '/profile', []],

        ['PATCH', '/profile', []],

        // Recipe search

        ['GET', '/recipes/search', []],

        ['GET', '/recipes/filters', []],

        ['GET', '/recipes/categories', []],

        ['GET', '/recipes/regions', []],

        ['GET', '/recipes/suggestions', []],

        // Recipe management

        ['GET', '/recipes', []],

        ['GET', '/recipes/123',
            ['id' => '123']],

        ['GET', '/recipes/123/ingredients',
            ['id' => '123']],

        ['POST', '/recipes', []],

        ['PATCH', '/recipes/123',
            ['id' => '123']],

        ['DELETE', '/recipes/123',
            ['id' => '123']],

        // Ingredient management

        ['GET', '/ingredients', []],

        ['GET', '/ingredients/search', []],

        ['GET', '/ingredients/categories', []],

        ['GET', '/ingredients/123',
            ['id' => '123']],

        ['GET', '/ingredients/123/recipes',
            ['id' => '123']],

        ['POST', '/ingredients', []],

        ['PATCH', '/ingredients/123',
            ['id' => '123']],

        ['DELETE', '/ingredients/123',
            ['id' => '123']],

        // Recipe ingredient relationships

        ['POST', '/recipes/123/ingredients',
            ['id' => '123']],

        ['PATCH', '/recipes/123/ingredients/456',
            [
                'id' => '123',
                'ingredientId' => '456'
            ]],

        ['DELETE', '/recipes/123/ingredients/456',
            [
                'id' => '123',
                'ingredientId' => '456'
            ]],

        // Favourite management

        ['GET', '/favourites', []],

        ['GET', '/favourites/ids', []],

        ['GET', '/favourites/count', []],

        ['GET', '/favourites/summary', []],

        ['GET', '/favourites/123',
            ['recipeId' => '123']],

        ['GET', '/favourites/123/status',
            ['recipeId' => '123']],

        ['POST', '/favourites', []],

        ['POST', '/favourites/toggle', []],

        ['DELETE', '/favourites/123',
            ['recipeId' => '123']]
    ];

    check(
        'Test inventory contains 42 routes',
        count($routes) === 42
    );

    foreach ($routes as $route) {

        [$method, $path, $parameters] = $route;

        $result = $router->match(
            makeRequest($method, $path)
        );

        check(
            "{$method} {$path}: route matched",

            ($result['status'] ?? null) === 200
        );

        check(
            "{$method} {$path}: parameters correct",

            ($result['parameters'] ?? null)
                === $parameters
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Static route priority
    |--------------------------------------------------------------------------
    */

    $staticPaths = [

        '/recipes/search',

        '/recipes/filters',

        '/recipes/categories',

        '/recipes/regions',

        '/recipes/suggestions',

        '/ingredients/search',

        '/ingredients/categories',

        '/favourites/ids',

        '/favourites/count',

        '/favourites/summary'
    ];

    foreach ($staticPaths as $path) {

        $result = $router->match(
            makeRequest('GET', $path)
        );

        check(
            "{$path}: static route priority",

            ($result['status'] ?? null) === 200 &&

            ($result['parameters'] ?? null) === []
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Unsupported HTTP methods
    |--------------------------------------------------------------------------
    */

    $invalidMethods = [

        ['PUT', '/health'],

        ['PUT', '/recipes'],

        ['PUT', '/ingredients'],

        ['PUT', '/favourites'],

        ['PATCH', '/favourites/123'],

        ['POST', '/favourites/123/status']
    ];

    foreach ($invalidMethods as $case) {

        [$method, $path] = $case;

        $result = $router->match(
            makeRequest($method, $path)
        );

        check(
            "{$method} {$path}: returns 405",

            ($result['status'] ?? null) === 405
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Unknown routes
    |--------------------------------------------------------------------------
    */

    $unknownPaths = [

        '/unknown-endpoint',

        '/recipes/123/unknown',

        '/ingredients/123/unknown',

        '/favourites/123/unknown'
    ];

    foreach ($unknownPaths as $path) {

        $result = $router->match(
            makeRequest('GET', $path)
        );

        check(
            "{$path}: returns 404",

            ($result['status'] ?? null) === 404
        );
    }

} catch (Throwable $exception) {

    check('Test execution completed', false);

    echo "Execution error: " .
        $exception->getMessage() .
        PHP_EOL;
}

echo "\n========================================\n";
echo "API ROUTE REGRESSION RESULTS\n";
echo "========================================\n";

echo "Total tests : " .
    ($passed + $failed) . PHP_EOL;

echo "Passed      : {$passed}\n";

echo "Failed      : {$failed}\n";

echo "Status      : " .
    ($failed === 0 ? 'PASSED' : 'FAILED') .
    PHP_EOL;

echo "========================================\n";

exit($failed === 0 ? 0 : 1);
