<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../../backend/api/core/Request.php';

require_once __DIR__ .
    '/../../backend/api/core/Router.php';

require_once __DIR__ .
    '/../../backend/api/routes/api.php';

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
| Create simulated HTTP request
|--------------------------------------------------------------------------
*/

function createRequest(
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

/*
|--------------------------------------------------------------------------
| Start route tests
|--------------------------------------------------------------------------
*/

echo "========================================\n";
echo "RATING AND REVIEW ROUTE TESTS\n";
echo "========================================\n";

try {

    $router = new Router('/api/v1');

    registerApiRoutes($router);

    /*
    |--------------------------------------------------------------------------
    | 1. Verify route count
    |--------------------------------------------------------------------------
    */

    check(
        'Router created successfully',
        $router instanceof Router
    );

    check(
        'Exactly 56 API routes registered',
        $router->countRoutes() === 56
    );

    echo "Registered routes: " .
        $router->countRoutes() .
        PHP_EOL;

    /*
    |--------------------------------------------------------------------------
    | 2. Verify all fourteen rating endpoints
    |--------------------------------------------------------------------------
    */

    $routes = [

        [
            'GET',
            '/recipes/1/reviews',
            'reviews',
            ['id' => '1']
        ],

        [
            'GET',
            '/recipes/1/ratings/statistics',
            'statistics',
            ['id' => '1']
        ],

        [
            'GET',
            '/reviews/recent',
            'recent',
            []
        ],

        [
            'GET',
            '/recipes/highest-rated',
            'highestRated',
            []
        ],

        [
            'GET',
            '/recipes/most-rated',
            'mostRated',
            []
        ],

        [
            'GET',
            '/recipes/unrated',
            'unrated',
            []
        ],

        [
            'POST',
            '/ratings',
            'store',
            []
        ],

        [
            'PATCH',
            '/ratings/25',
            'update',
            ['id' => '25']
        ],

        [
            'DELETE',
            '/ratings/25',
            'destroy',
            ['id' => '25']
        ],

        [
            'GET',
            '/ratings/me',
            'myRatings',
            []
        ],

        [
            'GET',
            '/ratings/me/count',
            'myCount',
            []
        ],

        [
            'GET',
            '/recipes/1/ratings/me',
            'myRating',
            ['id' => '1']
        ],

        [
            'GET',
            '/recipes/1/ratings/status',
            'status',
            ['id' => '1']
        ],

        [
            'GET',
            '/admin/ratings/statistics',
            'globalStatistics',
            []
        ]
    ];

    echo "\nRATING ENDPOINT REGISTRATION\n";
    echo "----------------------------------------\n";

    foreach ($routes as $definition) {

        [
            $method,
            $path,
            $handler,
            $expectedParameters
        ] = $definition;

        $request = createRequest(
            $method,
            '/api/v1' . $path
        );

        $match = $router->match($request);

        $label = "{$method} {$path}";

        check(
            "{$label} matches successfully",

            ($match['status'] ?? null) === 200
        );

        $actualHandler =
            $match['route']['handler'] ?? null;

        check(
            "{$label} uses correct controller",

            is_array($actualHandler) &&

            ($actualHandler[0] ?? null)
                === RatingReviewController::class
        );

        check(
            "{$label} uses correct method",

            is_array($actualHandler) &&

            ($actualHandler[1] ?? null)
                === $handler
        );

        check(
            "{$label} handler is callable",

            is_callable($actualHandler)
        );

        check(
            "{$label} route parameters correct",

            ($match['parameters'] ?? null)
                === $expectedParameters
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 3. Verify static route priority
    |--------------------------------------------------------------------------
    */

    echo "\nSTATIC ROUTE PRIORITY\n";
    echo "----------------------------------------\n";

    $staticRoutes = [

        '/recipes/highest-rated' =>
            'highestRated',

        '/recipes/most-rated' =>
            'mostRated',

        '/recipes/unrated' =>
            'unrated',

        '/ratings/me' =>
            'myRatings',

        '/ratings/me/count' =>
            'myCount'
    ];

    foreach ($staticRoutes as $path => $handler) {

        $match = $router->match(
            createRequest(
                'GET',
                '/api/v1' . $path
            )
        );

        check(
            "Static route {$path} resolves correctly",

            ($match['status'] ?? null) === 200 &&

            ($match['route']['handler'][1] ?? null)
                === $handler
        );

        check(
            "Static route {$path} has no dynamic parameters",

            ($match['parameters'] ?? null) === []
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 4. Verify unsupported HTTP methods
    |--------------------------------------------------------------------------
    */

    echo "\nHTTP METHOD VALIDATION\n";
    echo "----------------------------------------\n";

    $unsupportedMethods = [

        ['POST', '/recipes/1/reviews', 'GET'],

        ['DELETE', '/reviews/recent', 'GET'],

        ['POST', '/recipes/highest-rated', 'GET'],

        ['GET', '/ratings', 'POST'],

        ['PUT', '/ratings/25', 'PATCH'],

        ['POST', '/admin/ratings/statistics', 'GET']
    ];

    foreach ($unsupportedMethods as $definition) {

        [$method, $path, $allowed] = $definition;

        $match = $router->match(
            createRequest(
                $method,
                '/api/v1' . $path
            )
        );

        check(
            "{$method} {$path} returns 405",

            ($match['status'] ?? null) === 405
        );

        check(
            "{$path} reports allowed method {$allowed}",

            in_array(
                $allowed,
                $match['allowed_methods'] ?? [],
                true
            )
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 5. Verify nonexistent routes
    |--------------------------------------------------------------------------
    */

    echo "\nUNKNOWN ROUTES\n";
    echo "----------------------------------------\n";

    $unknownRoutes = [

        '/ratings/25/unknown',

        '/recipes/1/ratings/unknown',

        '/reviews/unknown',

        '/admin/ratings/unknown'
    ];

    foreach ($unknownRoutes as $path) {

        $match = $router->match(
            createRequest(
                'GET',
                '/api/v1' . $path
            )
        );

        check(
            "{$path} returns 404",

            ($match['status'] ?? null) === 404
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 6. Verify all previous 42 routes
    |--------------------------------------------------------------------------
    */

    echo "\nEXISTING API REGRESSION\n";
    echo "----------------------------------------\n";

    $existingRoutes = [

        ['GET', '/'],

        ['GET', '/health'],

        ['GET', '/csrf-token'],

        ['POST', '/auth/register'],

        ['POST', '/auth/login'],

        ['POST', '/auth/logout'],

        ['GET', '/auth/me'],

        ['GET', '/auth/status'],

        ['GET', '/profile'],

        ['PATCH', '/profile'],

        ['POST', '/auth/change-password'],

        ['GET', '/recipes/search'],

        ['GET', '/recipes/filters'],

        ['GET', '/recipes/categories'],

        ['GET', '/recipes/regions'],

        ['GET', '/recipes/suggestions'],

        ['GET', '/recipes'],

        ['GET', '/recipes/1'],

        ['GET', '/recipes/1/ingredients'],

        ['POST', '/recipes'],

        ['PATCH', '/recipes/1'],

        ['DELETE', '/recipes/1'],

        ['GET', '/ingredients'],

        ['GET', '/ingredients/search'],

        ['GET', '/ingredients/categories'],

        ['GET', '/ingredients/1'],

        ['GET', '/ingredients/1/recipes'],

        ['POST', '/ingredients'],

        ['PATCH', '/ingredients/1'],

        ['DELETE', '/ingredients/1'],

        ['POST', '/recipes/1/ingredients'],

        ['PATCH', '/recipes/1/ingredients/2'],

        ['DELETE', '/recipes/1/ingredients/2'],

        ['GET', '/favourites'],

        ['GET', '/favourites/ids'],

        ['GET', '/favourites/count'],

        ['GET', '/favourites/summary'],

        ['GET', '/favourites/1'],

        ['GET', '/favourites/1/status'],

        ['POST', '/favourites'],

        ['POST', '/favourites/toggle'],

        ['DELETE', '/favourites/1']
    ];

    check(
        'All 42 previous endpoints included',

        count($existingRoutes) === 42
    );

    foreach ($existingRoutes as $definition) {

        [$method, $path] = $definition;

        $match = $router->match(
            createRequest(
                $method,
                '/api/v1' . $path
            )
        );

        check(
            "Existing {$method} {$path} preserved",

            ($match['status'] ?? null) === 200
        );

        check(
            "Existing {$method} {$path} callable",

            is_callable(
                $match['route']['handler'] ?? null
            )
        );
    }

} catch (Throwable $exception) {

    check(
        'Route testing completed without errors',
        false
    );

    echo get_class($exception) . PHP_EOL;

    echo $exception->getMessage() . PHP_EOL;
}

/*
|--------------------------------------------------------------------------
| Final report
|--------------------------------------------------------------------------
*/

echo "\n";
echo "========================================\n";
echo "RATING ROUTE TEST RESULTS\n";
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
