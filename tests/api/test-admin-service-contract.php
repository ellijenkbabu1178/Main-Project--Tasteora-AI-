<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__, 2);

$files = [
    'backend/services/RecipeModerationService.php',
    'backend/services/RecipeApprovalService.php',
    'backend/services/RecipePublishingService.php',
    'backend/services/RecipeRejectionService.php',
    'backend/services/RecipeSubmissionService.php',
    'backend/models/SubmissionStatistics.php',
    'backend/middleware/AuthMiddleware.php'
];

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

function printSignature(
    ReflectionMethod $method
): void {

    $parameters = [];

    foreach ($method->getParameters() as $parameter) {

        $signature = '';

        if ($parameter->hasType()) {

            $signature .=
                (string) $parameter->getType() . ' ';
        }

        if ($parameter->isPassedByReference()) {
            $signature .= '&';
        }

        if ($parameter->isVariadic()) {
            $signature .= '...';
        }

        $signature .= '$' . $parameter->getName();

        if ($parameter->isDefaultValueAvailable()) {

            $signature .= ' = ' . var_export(
                $parameter->getDefaultValue(),
                true
            );
        }

        $parameters[] = $signature;
    }

    $returnType = $method->hasReturnType()
        ? (string) $method->getReturnType()
        : 'not declared';

    echo '  Signature: ';

    if ($method->isStatic()) {
        echo 'static ';
    }

    echo $method->getName();

    echo '(' . implode(', ', $parameters) . ')';

    echo ': ' . $returnType . PHP_EOL;
}

function verifyMethod(
    ReflectionClass $class,
    string $methodName,
    int $requiredParameters,
    int $totalParameters,
    bool $expectedStatic = false
): void {

    $label = $class->getName()
        . '::'
        . $methodName;

    check(
        "{$label} exists",
        $class->hasMethod($methodName)
    );

    if (!$class->hasMethod($methodName)) {
        return;
    }

    $method = $class->getMethod($methodName);

    check(
        "{$label} is public",
        $method->isPublic()
    );

    check(
        "{$label} has correct static configuration",
        $method->isStatic() === $expectedStatic
    );

    check(
        "{$label} required parameter count",
        $method->getNumberOfRequiredParameters()
            === $requiredParameters
    );

    check(
        "{$label} total parameter count",
        $method->getNumberOfParameters()
            === $totalParameters
    );

    check(
        "{$label} declares a return type",
        $method->hasReturnType()
    );

    printSignature($method);

    echo PHP_EOL;
}

echo str_repeat('=', 65) . PHP_EOL;

echo "TASTEORA AI\n";

echo "ADMINISTRATOR SERVICE CONTRACT TESTS\n";

echo str_repeat('=', 65) . PHP_EOL;

try {

    /*
    |--------------------------------------------------------------------------
    | Verify required service files
    |--------------------------------------------------------------------------
    */

    echo "\nSERVICE FILE VERIFICATION\n";

    foreach ($files as $file) {

        $path = $root . '/' . $file;

        check(
            "{$file} exists",
            is_file($path)
        );

        if (!is_file($path)) {

            throw new RuntimeException(
                "Required file missing: {$file}"
            );
        }

        check(
            "{$file} is not empty",
            filesize($path) > 0
        );

        if (filesize($path) === 0) {

            throw new RuntimeException(
                "Required file is empty: {$file}"
            );
        }

        require_once $path;
    }

    /*
    |--------------------------------------------------------------------------
    | Expected service contracts
    |--------------------------------------------------------------------------
    |
    | Format:
    | method name => [
    |     required parameters,
    |     total parameters,
    |     static method
    | ]
    |
    */

    $contracts = [

        'RecipeModerationService' => [

            'getModerationQueue' => [0, 2, false],

            'getAllSubmissions' => [0, 4, false],

            'getSubmissionsByStatus' => [1, 4, false],

            'getSubmissionDetails' => [1, 1, false],

            'getContributorSubmissions' => [1, 5, false],

            'getContributorSummary' => [1, 1, false],

            'getDashboardSummary' => [0, 0, false],

            'getModerationOptions' => [1, 1, false]
        ],

        'RecipeApprovalService' => [

            'prepareApproval' => [1, 1, false]
        ],

        'RecipePublishingService' => [

            'publishSubmission' => [1, 3, false]
        ],

        'RecipeRejectionService' => [

            'rejectSubmission' => [2, 2, false]
        ],

        'RecipeSubmissionService' => [

            'getAdminAnalytics' => [0, 1, false]
        ],

        'SubmissionStatistics' => [

            'getGlobalStatistics' => [0, 0, false],

            'getContributorStatistics' => [1, 1, false],

            'getModerationTime' => [0, 0, false],

            'getTopContributors' => [0, 2, false],

            'getRegionalStatistics' => [0, 1, false],

            'getCategoryStatistics' => [0, 1, false],

            'getDietaryStatistics' => [0, 1, false],

            'getDifficultyStatistics' => [0, 1, false],

            'getMonthlyTrends' => [0, 1, false],

            'getReviewerStatistics' => [0, 1, false],

            'getPendingQueueStatistics' => [0, 0, false],

            'getDashboardAnalytics' => [0, 1, false]
        ],

        'AuthMiddleware' => [

            'requireLogin' => [0, 0, true],

            'requireAdmin' => [0, 0, true],

            'requirePermission' => [1, 1, true],

            'getCurrentUser' => [0, 0, true],

            'getCurrentUserId' => [0, 0, true],

            'getCurrentRole' => [0, 0, true],

            'isAdmin' => [0, 0, true]
        ]
    ];

    /*
    |--------------------------------------------------------------------------
    | Verify classes and methods
    |--------------------------------------------------------------------------
    */

    foreach ($contracts as $className => $methods) {

        echo PHP_EOL;

        echo str_repeat('-', 65) . PHP_EOL;

        echo $className . PHP_EOL;

        echo str_repeat('-', 65) . PHP_EOL;

        check(
            "{$className} exists",
            class_exists($className)
        );

        if (!class_exists($className)) {
            continue;
        }

        $class = new ReflectionClass($className);

        foreach ($methods as $methodName => $expected) {

            [
                $requiredParameters,
                $totalParameters,
                $expectedStatic
            ] = $expected;

            verifyMethod(
                $class,
                $methodName,
                $requiredParameters,
                $totalParameters,
                $expectedStatic
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Publishing parameter verification
    |--------------------------------------------------------------------------
    */

    echo "\nPUBLISHING PARAMETER VERIFICATION\n";

    $publishingClass = new ReflectionClass(
        RecipePublishingService::class
    );

    if ($publishingClass->hasMethod('publishSubmission')) {

        $method = $publishingClass->getMethod(
            'publishSubmission'
        );

        $parameters = $method->getParameters();

        check(
            'Publishing accepts submission ID',
            isset($parameters[0])
            && $parameters[0]->getName() === 'submissionId'
        );

        check(
            'Publishing accepts new ingredient flag',
            isset($parameters[1])
            && $parameters[1]->getName()
                === 'allowNewIngredients'
        );

        check(
            'Publishing accepts duplicate title flag',
            isset($parameters[2])
            && $parameters[2]->getName()
                === 'allowDuplicateTitle'
        );

        check(
            'New ingredient creation disabled by default',
            isset($parameters[1])
            && $parameters[1]->isDefaultValueAvailable()
            && $parameters[1]->getDefaultValue() === false
        );

        check(
            'Duplicate title publishing disabled by default',
            isset($parameters[2])
            && $parameters[2]->isDefaultValueAvailable()
            && $parameters[2]->getDefaultValue() === false
        );

        check(
            'New ingredient flag uses boolean type',
            isset($parameters[1])
            && (string) $parameters[1]->getType() === 'bool'
        );

        check(
            'Duplicate title flag uses boolean type',
            isset($parameters[2])
            && (string) $parameters[2]->getType() === 'bool'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Administrator permission verification
    |--------------------------------------------------------------------------
    */

    echo "\nADMINISTRATOR PERMISSION VERIFICATION\n";

    require_once $root
        . '/backend/config/permissions.php';

    $permissions = [

        'admin.dashboard',

        'submission.approve',

        'submission.reject'
    ];

    foreach ($permissions as $permission) {

        check(
            "Admin has {$permission}",
            Permission::hasPermission(
                'admin',
                $permission
            )
        );

        check(
            "Regular user does not have {$permission}",
            !Permission::hasPermission(
                'user',
                $permission
            )
        );

        check(
            "Guest does not have {$permission}",
            !Permission::hasPermission(
                'guest',
                $permission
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
| Final test report
|--------------------------------------------------------------------------
*/

echo PHP_EOL;

echo str_repeat('=', 65) . PHP_EOL;

echo "ADMINISTRATOR SERVICE CONTRACT RESULTS\n";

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
