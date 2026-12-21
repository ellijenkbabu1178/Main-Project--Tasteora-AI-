<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../../backend/api/routes/api.php';

require_once __DIR__ .
    '/../../backend/api/core/Request.php';

require_once __DIR__ .
    '/../../backend/api/core/Router.php';

require_once __DIR__ .
    '/../../backend/api/controllers/RecipeSubmissionController.php';

$passed = 0;
$failed = 0;

function check(
    string $label,
    bool $condition
): void {

    global $passed, $failed;

    if ($condition) {

        $passed++;

        echo "[PASS] {$label}\n";

    } else {

        $failed++;

        echo "[FAIL] {$label}\n";
    }
}

function matchRoute(
    Router $router,
    string $method,
    string $path
): array {

    $request = new Request(
        [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => '/api/v1' . $path,
            'REMOTE_ADDR' => '127.0.0.1'
        ],
        [],
        ''
    );

    return $router->match($request);
}

echo str_repeat('=', 60) . PHP_EOL;
echo "TASTEORA AI - SUBMISSION ROUTE TESTS\n";
echo str_repeat('=', 60) . PHP_EOL;

try {

    $router = new Router('/api/v1');

    registerApiRoutes($router);

    /*
    |--------------------------------------------------------------------------
    | Total route count
    |--------------------------------------------------------------------------
    */

    echo "\nROUTE REGISTRATION\n";

    check(
        'Exactly 68 API routes registered',
        $router->countRoutes() === 68
    );

    echo 'Actual route count: '
        . $router->countRoutes()
        . PHP_EOL;

    /*
    |--------------------------------------------------------------------------
    | Submission endpoint definitions
    |--------------------------------------------------------------------------
    */

    $endpoints = [

        ['POST', '/submissions', 'store'],

        ['GET', '/submissions', 'index'],

        ['GET', '/submissions/pending', 'pending'],

        ['GET', '/submissions/approved', 'approved'],

        ['GET', '/submissions/rejected', 'rejected'],

        ['GET', '/submissions/statistics', 'statistics'],

        ['GET', '/submissions/dashboard', 'dashboard'],

        ['GET', '/submissions/123', 'show'],

        ['PATCH', '/submissions/123', 'update'],

        ['DELETE', '/submissions/123', 'destroy'],

        ['GET', '/submissions/123/feedback', 'feedback'],

        ['GET', '/submissions/123/actions', 'actions']
    ];

    echo "\nSUBMISSION ENDPOINT TESTS\n";

    foreach ($endpoints as $endpoint) {

        [$method, $path, $action] = $endpoint;

        $label = "{$method} {$path}";

        $result = matchRoute(
            $router,
            $method,
            $path
        );

        check(
            "{$label} matches successfully",
            ($result['status'] ?? null) === 200
        );

        check(
            "{$label} contains a registered route",
            isset($result['route'])
        );

        $handler = $result['route']['handler'] ?? null;

        check(
            "{$label} has a callable handler",
            is_callable($handler)
        );

        check(
            "{$label} maps to correct controller action",
            is_array($handler)
            && ($handler[0] ?? null)
                === RecipeSubmissionController::class
            && ($handler[1] ?? null) === $action
        );

        check(
            "Controller method {$action} exists",
            method_exists(
                RecipeSubmissionController::class,
                $action
            )
        );

        if (
            preg_match(
                '#/submissions/123(?:/|$)#',
                $path
            )
        ) {

            check(
                "{$label} extracts submission ID",
                (string) (
                    $result['parameters']['id'] ?? ''
                ) === '123'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Static route priority
    |--------------------------------------------------------------------------
    */

    echo "\nSTATIC ROUTE PRIORITY\n";

    $staticRoutes = [

        'pending' => 'pending',

        'approved' => 'approved',

        'rejected' => 'rejected',

        'statistics' => 'statistics',

        'dashboard' => 'dashboard'
    ];

    foreach ($staticRoutes as $path => $action) {

        $result = matchRoute(
            $router,
            'GET',
            '/submissions/' . $path
        );

        $handler = $result['route']['handler'] ?? null;

        check(
            "Static route {$path} matches",
            ($result['status'] ?? null) === 200
        );

        check(
            "Static route {$path} uses correct action",
            is_array($handler)
            && ($handler[1] ?? null) === $action
        );

        check(
            "Static route {$path} is not treated as an ID",
            empty($result['parameters'])
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Dynamic submission identifiers
    |--------------------------------------------------------------------------
    */

    echo "\nDYNAMIC IDENTIFIER TESTS\n";

    foreach ([1, 25, 100, 9999, 2147483647] as $id) {

        $result = matchRoute(
            $router,
            'GET',
            '/submissions/' . $id
        );

        check(
            "Submission ID {$id} matches",
            ($result['status'] ?? null) === 200
        );

        check(
            "Submission ID {$id} extracted correctly",
            (string) (
                $result['parameters']['id'] ?? ''
            ) === (string) $id
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Unsupported HTTP methods
    |--------------------------------------------------------------------------
    */

    echo "\nHTTP METHOD PROTECTION\n";

    $unsupportedMethods = [

        ['PUT', '/submissions'],

        ['DELETE', '/submissions'],

        ['PATCH', '/submissions'],

        ['POST', '/submissions/123'],

        ['PUT', '/submissions/123'],

        ['POST', '/submissions/123/feedback'],

        ['DELETE', '/submissions/123/feedback'],

        ['PATCH', '/submissions/123/actions']
    ];

    foreach ($unsupportedMethods as $endpoint) {

        [$method, $path] = $endpoint;

        $result = matchRoute(
            $router,
            $method,
            $path
        );

        check(
            "{$method} {$path} returns 405",
            ($result['status'] ?? null) === 405
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Unknown routes
    |--------------------------------------------------------------------------
    */

    echo "\nUNKNOWN ROUTE TESTS\n";

    $unknownRoutes = [

        '/submission',

        '/submissions/123/unknown',

        '/submissions/123/feedback/extra',

        '/submissions/123/actions/extra',

        '/unknown-submission-route'
    ];

    foreach ($unknownRoutes as $path) {

        $result = matchRoute(
            $router,
            'GET',
            $path
        );

        check(
            "{$path} returns 404",
            ($result['status'] ?? null) === 404
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Previous API regression protection
    |--------------------------------------------------------------------------
    */

    echo "\nEXISTING API ROUTES\n";

    $existingRoutes = [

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

        ['GET', '/recipes'],

        ['GET', '/recipes/1'],

        ['GET', '/recipes/1/ingredients'],

        ['GET', '/recipes/search'],

        ['GET', '/recipes/filters'],

        ['GET', '/recipes/categories'],

        ['GET', '/recipes/regions'],

        ['GET', '/recipes/suggestions'],

        ['GET', '/ingredients'],

        ['GET', '/ingredients/search'],

        ['GET', '/favourites'],

        ['POST', '/favourites/toggle'],

        ['GET', '/ratings/me'],

        ['GET', '/recipes/1/reviews'],

        ['GET', '/recipes/1/ratings/statistics'],

        ['GET', '/admin/ratings/statistics']
    ];

    foreach ($existingRoutes as $endpoint) {

        [$method, $path] = $endpoint;

        $result = matchRoute(
            $router,
            $method,
            $path
        );

        check(
            "Existing route {$method} {$path} preserved",
            ($result['status'] ?? null) === 200
        );

        check(
            "Existing route {$method} {$path} callable",
            is_callable(
                $result['route']['handler'] ?? null
            )
        );
    }

} catch (Throwable $exception) {

    $failed++;

    echo "\n[FAIL] Unexpected test exception\n";

    echo 'Exception: '
        . get_class($exception)
        . PHP_EOL;

    echo 'Message: '
        . $exception->getMessage()
        . PHP_EOL;

    echo 'Line: '
        . $exception->getLine()
        . PHP_EOL;
}

/*
|--------------------------------------------------------------------------
| Final assertion report
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo str_repeat('=', 60) . PHP_EOL;
echo "SUBMISSION ROUTE TEST REPORT\n";
echo str_repeat('=', 60) . PHP_EOL;

echo 'Total tests : '
    . ($passed + $failed)
    . PHP_EOL;

echo "Passed      : {$passed}\n";

echo "Failed      : {$failed}\n";

echo 'Status      : '
    . ($failed === 0 && $passed > 0
        ? 'PASSED'
        : 'FAILED')
    . PHP_EOL;

echo str_repeat('=', 60) . PHP_EOL;

exit(
    $failed === 0 && $passed > 0
        ? 0
        : 1
);
