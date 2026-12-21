<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__, 2);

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

echo str_repeat('=', 60) . PHP_EOL;

echo "TASTEORA AI - ADMINISTRATOR CONTROLLER TESTS\n";

echo str_repeat('=', 60) . PHP_EOL;

try {

    $files = [

        'backend/api/controllers/AdminModerationController.php',

        'backend/api/controllers/AdminAnalyticsController.php'
    ];

    foreach ($files as $file) {

        $path = $root . '/' . $file;

        check(
            "{$file} exists",
            is_file($path)
        );

        if (!is_file($path)) {

            throw new RuntimeException(
                "Missing file: {$file}"
            );
        }

        check(
            "{$file} is not empty",
            filesize($path) > 0
        );

        require_once $path;
    }

    $controllers = [

        'AdminModerationController' => [

            'index',
            'pending',
            'approved',
            'rejected',
            'show',
            'options',
            'approvalPreview',
            'approve',
            'reject',
            'contributorSubmissions',
            'contributorSummary'
        ],

        'AdminAnalyticsController' => [

            'dashboard',
            'analytics',
            'contributorStatistics',
            'moderationTime',
            'topContributors',
            'regions',
            'categories',
            'dietaryTypes',
            'difficulties',
            'monthlyTrends',
            'reviewers'
        ]
    ];

    foreach ($controllers as $className => $methods) {

        echo "\n{$className}\n";

        check(
            "{$className} exists",
            class_exists($className)
        );

        if (!class_exists($className)) {
            continue;
        }

        $class = new ReflectionClass($className);

        check(
            "{$className} is final",
            $class->isFinal()
        );

        $publicMethods = $class->getMethods(
            ReflectionMethod::IS_PUBLIC
        );

        check(
            "{$className} exposes exactly 11 public methods",
            count($publicMethods) === 11
        );

        foreach ($methods as $methodName) {

            $label = "{$className}::{$methodName}";

            check(
                "{$label} exists",
                $class->hasMethod($methodName)
            );

            if (!$class->hasMethod($methodName)) {
                continue;
            }

            $method = $class->getMethod($methodName);

            check(
                "{$label} is public",
                $method->isPublic()
            );

            check(
                "{$label} is static",
                $method->isStatic()
            );

            check(
                "{$label} is callable",
                is_callable([$className, $methodName])
            );

            check(
                "{$label} accepts two parameters",
                $method->getNumberOfParameters() === 2
            );

            check(
                "{$label} requires one parameter",
                $method->getNumberOfRequiredParameters() === 1
            );

            check(
                "{$label} returns void",
                (string) $method->getReturnType() === 'void'
            );

            $parameters = $method->getParameters();

            check(
                "{$label} first parameter is Request",
                isset($parameters[0])
                && (string) $parameters[0]->getType()
                    === 'Request'
            );

            check(
                "{$label} second parameter is array",
                isset($parameters[1])
                && (string) $parameters[1]->getType()
                    === 'array'
            );

            check(
                "{$label} route parameters default to empty array",
                isset($parameters[1])
                && $parameters[1]->isDefaultValueAvailable()
                && $parameters[1]->getDefaultValue() === []
            );
        }

        check(
            "{$className} has administrator security helper",
            $class->hasMethod('requireAdmin')
        );

        if ($class->hasMethod('requireAdmin')) {

            $helper = $class->getMethod('requireAdmin');

            check(
                "{$className} security helper is private",
                $helper->isPrivate()
            );

            check(
                "{$className} security helper is static",
                $helper->isStatic()
            );
        }
    }

} catch (Throwable $exception) {

    $failed++;

    echo "\n[FAIL] Unexpected exception\n";

    echo 'Type: ' . get_class($exception) . PHP_EOL;

    echo 'Message: '
        . $exception->getMessage()
        . PHP_EOL;
}

echo PHP_EOL;

echo str_repeat('=', 60) . PHP_EOL;

echo "ADMINISTRATOR CONTROLLER TEST RESULTS\n";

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
