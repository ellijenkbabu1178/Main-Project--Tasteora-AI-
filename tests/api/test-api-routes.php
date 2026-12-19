<?php

declare(strict_types=1);

require_once __DIR__ . '/../../backend/api/routes/api.php';

$router = new Router('/api/v1');

registerApiRoutes($router);

$totalRoutes = $router->countRoutes();
$expectedRoutes = 28;

echo "================================" . PHP_EOL;
echo "TASTEORA AI - API ROUTE TEST" . PHP_EOL;
echo "================================" . PHP_EOL;

echo "Expected routes   : " . $expectedRoutes . PHP_EOL;
echo "Registered routes : " . $totalRoutes . PHP_EOL;

if ($totalRoutes === $expectedRoutes) {
    echo "Status            : PASSED" . PHP_EOL;
    exit(0);
}

echo "Status            : FAILED" . PHP_EOL;

exit(1);