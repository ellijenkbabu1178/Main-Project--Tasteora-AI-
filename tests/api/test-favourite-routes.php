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

            'REQUEST_URI' => $path,

            'REMOTE_ADDR' => '127.0.0.1'
        ],

        [],

        ''
    );
}

function verifyRoute(
    Router $router,
    string $method,
    string $path,
    array $expectedParameters = []
): void {

    $request = makeRequest(
        $method,
        '/api/v1' . $path
    );

    $result = $router->match($request);

    check(
        "{$method} {$path}: route matched",

        ($result['status'] ?? null) === 200
    );

    check(
        "{$method} {$path}: parameters correct",

        ($result['parameters'] ?? null)
            === $expectedParameters
    );
}

echo "\n========================================\n";
echo "TASTEORA AI - FAVOURITE ROUTE TESTS\n";
echo "========================================\n";

try {

    /*
    |--------------------------------------------------------------------------
    | 1. Initialize API router
    |--------------------------------------------------------------------------
    */

    $router = new Router('/api/v1');

    registerApiRoutes($router);

    check(
        'API contains exactly 42 routes',
        $router->countRoutes() === 42
    );

    echo "Registered routes: " .
        $router->countRoutes() .
        PHP_EOL;

    /*
    |--------------------------------------------------------------------------
    | 2. Verify all nine favourite routes
    |--------------------------------------------------------------------------
    */

    $favouriteRoutes = [

        [
            'GET',
            '/favourites',
            []
        ],

        [
            'GET',
            '/favourites/ids',
            []
        ],

        [
            'GET',
            '/favourites/count',
            []
        ],

        [
            'GET',
            '/favourites/summary',
            []
        ],

        [
            'GET',
            '/favourites/123',
            ['recipeId' => '123']
        ],

        [
            'GET',
            '/favourites/123/status',
            ['recipeId' => '123']
        ],

        [
            'POST',
            '/favourites',
            []
        ],

        [
            'POST',
            '/favourites/toggle',
            []
        ],

        [
            'DELETE',
            '/favourites/123',
            ['recipeId' => '123']
        ]
    ];

    foreach ($favouriteRoutes as $route) {

        verifyRoute(

            $router,

            $route[0],

            $route[1],

            $route[2]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 3. Verify static route priority
    |--------------------------------------------------------------------------
    */

    $staticPaths = [

        '/favourites/ids',

        '/favourites/count',

        '/favourites/summary'
    ];

    foreach ($staticPaths as $path) {

        $result = $router->match(

            makeRequest(
                'GET',
                '/api/v1' . $path
            )
        );

        check(
            "{$path}: static route priority",

            ($result['status'] ?? null) === 200 &&

            ($result['parameters'] ?? null) === []
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 4. Verify dynamic recipe IDs
    |--------------------------------------------------------------------------
    */

    foreach ([1, 25, 999, 2147483647] as $id) {

        verifyRoute(

            $router,

            'GET',

            "/favourites/{$id}",

            ['recipeId' => (string) $id]
        );

        verifyRoute(

            $router,

            'GET',

            "/favourites/{$id}/status",

            ['recipeId' => (string) $id]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 5. Unsupported HTTP methods
    |--------------------------------------------------------------------------
    */

    $unsupportedMethods = [

        ['PUT', '/favourites'],

        ['PATCH', '/favourites'],

        ['DELETE', '/favourites'],

        ['POST', '/favourites/123/status'],

        ['PUT', '/favourites/123'],

        ['PATCH', '/favourites/123']
    ];

    foreach ($unsupportedMethods as $case) {

        [$method, $path] = $case;

        $result = $router->match(

            makeRequest(
                $method,
                '/api/v1' . $path
            )
        );

        check(
            "{$method} {$path}: returns 405",

            ($result['status'] ?? null) === 405
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 6. Verify allowed HTTP methods
    |--------------------------------------------------------------------------
    */

    $result = $router->match(

        makeRequest(
            'PUT',
            '/api/v1/favourites'
        )
    );

    $allowed = $result['allowed_methods'] ?? [];

    sort($allowed);

    check(
        'Collection allows GET and POST',

        $allowed === ['GET', 'POST']
    );

    $result = $router->match(

        makeRequest(
            'PUT',
            '/api/v1/favourites/123'
        )
    );

    $allowed = $result['allowed_methods'] ?? [];

    sort($allowed);

    check(
        'Individual favourite allows DELETE and GET',

        $allowed === ['DELETE', 'GET']
    );

    /*
    |--------------------------------------------------------------------------
    | 7. Unknown routes
    |--------------------------------------------------------------------------
    */

    $unknownPaths = [

        '/favourites/123/unknown',

        '/favourites/123/status/extra',

        '/favourites/123/456/789',

        '/unknown-favourite-endpoint'
    ];

    foreach ($unknownPaths as $path) {

        $result = $router->match(

            makeRequest(
                'GET',
                '/api/v1' . $path
            )
        );

        check(
            "{$path}: returns 404",

            ($result['status'] ?? null) === 404
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 8. Existing API regression verification
    |--------------------------------------------------------------------------
    */

    $existingRoutes = [

        ['GET', '/', []],

        ['GET', '/health', []],

        ['GET', '/csrf-token', []],

        ['POST', '/auth/register', []],

        ['POST', '/auth/login', []],

        ['POST', '/auth/logout', []],

        ['GET', '/auth/me', []],

        ['GET', '/auth/status', []],

        ['GET', '/profile', []],

        ['PATCH', '/profile', []],

        ['POST', '/auth/change-password', []],

        ['GET', '/recipes/search', []],

        ['GET', '/recipes/filters', []],

        ['GET', '/recipes/categories', []],

        ['GET', '/recipes/regions', []],

        ['GET', '/recipes/suggestions', []],

        ['GET', '/recipes', []],

        ['GET', '/recipes/123', ['id' => '123']],

        [
            'GET',
            '/recipes/123/ingredients',
            ['id' => '123']
        ],

        ['POST', '/recipes', []],

        ['PATCH', '/recipes/123', ['id' => '123']],

        ['DELETE', '/recipes/123', ['id' => '123']],

        ['GET', '/ingredients', []],

        ['GET', '/ingredients/search', []],

        ['GET', '/ingredients/categories', []],

        [
            'GET',
            '/ingredients/123',
            ['id' => '123']
        ],

        [
            'GET',
            '/ingredients/123/recipes',
            ['id' => '123']
        ],

        ['POST', '/ingredients', []],

        [
            'PATCH',
            '/ingredients/123',
            ['id' => '123']
        ],

        [
            'DELETE',
            '/ingredients/123',
            ['id' => '123']
        ],

        [
            'POST',
            '/recipes/123/ingredients',
            ['id' => '123']
        ],

        [
            'PATCH',
            '/recipes/123/ingredients/456',
            [
                'id' => '123',
                'ingredientId' => '456'
            ]
        ],

        [
            'DELETE',
            '/recipes/123/ingredients/456',
            [
                'id' => '123',
                'ingredientId' => '456'
            ]
        ]
    ];

    foreach ($existingRoutes as $route) {

        verifyRoute(

            $router,

            $route[0],

            $route[1],

            $route[2]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 9. Controller method availability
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

    foreach ($methods as $method) {

        check(
            "FavouriteController::{$method} callable",

            is_callable([
                FavouriteController::class,
                $method
            ])
        );
    }

} catch (Throwable $exception) {

    check('Route test execution completed', false);

    echo "Execution error: " .
        $exception->getMessage() .
        PHP_EOL;
}

echo "\n========================================\n";
echo "FAVOURITE ROUTE TEST RESULTS\n";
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
