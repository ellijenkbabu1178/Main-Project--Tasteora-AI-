<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__, 2);

require_once $root . '/backend/api/core/Request.php';
require_once $root . '/backend/api/core/Router.php';
require_once $root . '/backend/api/routes/api.php';

$passed = 0;
$failed = 0;

function check(string $label, bool $condition): void
{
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

echo str_repeat('=', 65) . PHP_EOL;
echo "TASTEORA AI\n";
echo "ADMINISTRATOR REST API ROUTE TESTS\n";
echo str_repeat('=', 65) . PHP_EOL;

try {

    $router = new Router('/api/v1');

    registerApiRoutes($router);

    check(
        'Complete API contains 90 routes',
        $router->countRoutes() === 90
    );

    echo 'Actual route count: '
        . $router->countRoutes()
        . PHP_EOL;

    $routes = [

        [
            'GET',
            '/admin/submissions',
            AdminModerationController::class,
            'index'
        ],

        [
            'GET',
            '/admin/submissions/pending',
            AdminModerationController::class,
            'pending'
        ],

        [
            'GET',
            '/admin/submissions/approved',
            AdminModerationController::class,
            'approved'
        ],

        [
            'GET',
            '/admin/submissions/rejected',
            AdminModerationController::class,
            'rejected'
        ],

        [
            'GET',
            '/admin/submissions/123',
            AdminModerationController::class,
            'show'
        ],

        [
            'GET',
            '/admin/submissions/123/options',
            AdminModerationController::class,
            'options'
        ],

        [
            'GET',
            '/admin/submissions/123/approval-preview',
            AdminModerationController::class,
            'approvalPreview'
        ],

        [
            'POST',
            '/admin/submissions/123/approve',
            AdminModerationController::class,
            'approve'
        ],

        [
            'POST',
            '/admin/submissions/123/reject',
            AdminModerationController::class,
            'reject'
        ],

        [
            'GET',
            '/admin/contributors/123/submissions',
            AdminModerationController::class,
            'contributorSubmissions'
        ],

        [
            'GET',
            '/admin/contributors/123/summary',
            AdminModerationController::class,
            'contributorSummary'
        ],

        [
            'GET',
            '/admin/contributors/123/statistics',
            AdminAnalyticsController::class,
            'contributorStatistics'
        ],

        [
            'GET',
            '/admin/dashboard',
            AdminAnalyticsController::class,
            'dashboard'
        ],

        [
            'GET',
            '/admin/analytics',
            AdminAnalyticsController::class,
            'analytics'
        ],

        [
            'GET',
            '/admin/analytics/moderation-time',
            AdminAnalyticsController::class,
            'moderationTime'
        ],

        [
            'GET',
            '/admin/analytics/top-contributors',
            AdminAnalyticsController::class,
            'topContributors'
        ],

        [
            'GET',
            '/admin/analytics/regions',
            AdminAnalyticsController::class,
            'regions'
        ],

        [
            'GET',
            '/admin/analytics/categories',
            AdminAnalyticsController::class,
            'categories'
        ],

        [
            'GET',
            '/admin/analytics/dietary-types',
            AdminAnalyticsController::class,
            'dietaryTypes'
        ],

        [
            'GET',
            '/admin/analytics/difficulties',
            AdminAnalyticsController::class,
            'difficulties'
        ],

        [
            'GET',
            '/admin/analytics/monthly-trends',
            AdminAnalyticsController::class,
            'monthlyTrends'
        ],

        [
            'GET',
            '/admin/analytics/reviewers',
            AdminAnalyticsController::class,
            'reviewers'
        ]
    ];

    echo "\nADMINISTRATOR ROUTE VERIFICATION\n";

    check(
        '22 administrator endpoints defined',
        count($routes) === 22
    );

    foreach ($routes as $route) {

        [$method, $path, $class, $handler] = $route;

        $label = "{$method} {$path}";

        $match = matchRoute(
            $router,
            $method,
            $path
        );

        check(
            "{$label}: route found",
            ($match['status'] ?? null) === 200
        );

        check(
            "{$label}: controller exists",
            class_exists($class)
        );

        check(
            "{$label}: handler callable",
            is_callable([$class, $handler])
        );

        check(
            "{$label}: correct handler registered",
            ($match['route']['handler'] ?? null)
                === [$class, $handler]
        );

        if (str_contains($path, '/123')) {

            check(
                "{$label}: ID extracted correctly",
                (string) ($match['parameters']['id'] ?? '')
                    === '123'
            );

        } else {

            check(
                "{$label}: no unexpected parameters",
                ($match['parameters'] ?? null) === []
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Unsupported HTTP methods
    |--------------------------------------------------------------------------
    */

    echo "\nHTTP METHOD PROTECTION\n";

    $invalidMethods = [

        ['POST', '/admin/dashboard'],

        ['DELETE', '/admin/submissions/123'],

        ['PATCH', '/admin/submissions/123'],

        ['GET', '/admin/submissions/123/approve'],

        ['GET', '/admin/submissions/123/reject'],

        ['POST', '/admin/analytics'],

        ['DELETE', '/admin/contributors/123/summary']
    ];

    foreach ($invalidMethods as $route) {

        [$method, $path] = $route;

        $match = matchRoute(
            $router,
            $method,
            $path
        );

        check(
            "{$method} {$path}: method rejected",
            ($match['status'] ?? null) === 405
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Unknown routes
    |--------------------------------------------------------------------------
    */

    echo "\nUNKNOWN ROUTE TESTS\n";

    foreach ([

        '/admin/unknown-endpoint',

        '/admin/analytics/unknown-report',

        '/admin/submissions/123/unknown-action',

        '/admin/contributors/123/delete'

    ] as $path) {

        $match = matchRoute(
            $router,
            'GET',
            $path
        );

        check(
            "GET {$path}: not found",
            ($match['status'] ?? null) === 404
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Existing route regression checks
    |--------------------------------------------------------------------------
    */

    echo "\nEXISTING API ROUTE REGRESSION\n";

    $existingRoutes = [

        ['GET', '/health'],

        ['GET', '/csrf-token'],

        ['POST', '/auth/register'],

        ['POST', '/auth/login'],

        ['POST', '/auth/logout'],

        ['GET', '/auth/me'],

        ['GET', '/profile'],

        ['PATCH', '/profile'],

        ['GET', '/recipes'],

        ['GET', '/recipes/1'],

        ['GET', '/recipes/search'],

        ['GET', '/recipes/filters'],

        ['GET', '/ingredients'],

        ['GET', '/ingredients/search'],

        ['GET', '/favourites'],

        ['POST', '/favourites/toggle'],

        ['GET', '/recipes/1/reviews'],

        ['POST', '/ratings'],

        ['GET', '/submissions'],

        ['POST', '/submissions'],

        ['GET', '/submissions/pending'],

        ['GET', '/submissions/1'],

        ['PATCH', '/submissions/1'],

        ['DELETE', '/submissions/1'],

        ['GET', '/admin/ratings/statistics']
    ];

    foreach ($existingRoutes as $route) {

        [$method, $path] = $route;

        $match = matchRoute(
            $router,
            $method,
            $path
        );

        check(
            "{$method} {$path}: existing route preserved",
            ($match['status'] ?? null) === 200
        );
    }

} catch (Throwable $exception) {

    $failed++;

    echo "\n[FAIL] Unexpected test exception\n";

    echo 'Type: '
        . get_class($exception)
        . PHP_EOL;

    echo 'Message: '
        . $exception->getMessage()
        . PHP_EOL;

    echo 'Line: '
        . $exception->getLine()
        . PHP_EOL;
}

echo PHP_EOL;

echo str_repeat('=', 65) . PHP_EOL;

echo "ADMINISTRATOR ROUTE TEST RESULTS\n";

echo str_repeat('=', 65) . PHP_EOL;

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

echo str_repeat('=', 65) . PHP_EOL;

exit(
    $failed === 0 && $passed > 0
        ? 0
        : 1
);
