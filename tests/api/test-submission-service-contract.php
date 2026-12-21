<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

/*
|--------------------------------------------------------------------------
| Tasteora AI
| Recipe Submission Service Contract Tests
|--------------------------------------------------------------------------
*/

$root = dirname(__DIR__, 2);

$passed = 0;
$failed = 0;

/*
|--------------------------------------------------------------------------
| Assertion helper
|--------------------------------------------------------------------------
*/

function check(
    string $label,
    bool $condition
): void {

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
| Required backend dependencies
|--------------------------------------------------------------------------
*/

$dependencies = [

    'backend/config/database.php',

    'backend/config/session.php',

    'backend/config/permissions.php',

    'backend/middleware/AuthMiddleware.php',

    'backend/validators/RecipeSubmissionValidator.php',

    'backend/models/RecipeSubmission.php',

    'backend/models/SubmissionStatistics.php',

    'backend/services/RecipeSubmissionService.php'
];

/*
|--------------------------------------------------------------------------
| Display reflection method signature
|--------------------------------------------------------------------------
*/

function displaySignature(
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

            $signature .= ' = ' .
                var_export(
                    $parameter->getDefaultValue(),
                    true
                );
        }

        $parameters[] = $signature;
    }

    $returnType = $method->hasReturnType()

        ? ': ' . (string) $method->getReturnType()

        : '';

    echo "Actual signature: ";

    echo $method->getName();

    echo '(' . implode(', ', $parameters) . ')';

    echo $returnType . PHP_EOL;
}

/*
|--------------------------------------------------------------------------
| Verify method contract
|--------------------------------------------------------------------------
*/

function verifyMethod(
    ReflectionClass $class,
    string $methodName,
    array $expectedParameters,
    int $requiredParameters
): void {

    echo "\n----------------------------------------\n";

    echo "METHOD: {$methodName}\n";

    echo "----------------------------------------\n";

    $exists = $class->hasMethod($methodName);

    check(
        "{$methodName} exists",
        $exists
    );

    if (!$exists) {
        return;
    }

    $method = $class->getMethod($methodName);

    displaySignature($method);

    check(
        "{$methodName} is public",
        $method->isPublic()
    );

    check(
        "{$methodName} is an instance method",
        !$method->isStatic()
    );

    check(
        "{$methodName} parameter count",

        $method->getNumberOfParameters()
            === count($expectedParameters)
    );

    check(
        "{$methodName} required parameter count",

        $method->getNumberOfRequiredParameters()
            === $requiredParameters
    );

    $actualParameters = array_map(

        fn(ReflectionParameter $parameter): string =>
            $parameter->getName(),

        $method->getParameters()
    );

    check(
        "{$methodName} parameter names and order",

        $actualParameters === $expectedParameters
    );

    if ($actualParameters !== $expectedParameters) {

        echo "Expected parameters: " .
            json_encode($expectedParameters) .
            PHP_EOL;

        echo "Actual parameters: " .
            json_encode($actualParameters) .
            PHP_EOL;
    }

    echo "Return type: " .

        (
            $method->hasReturnType()

                ? (string) $method->getReturnType()

                : 'Not declared'
        ) .

        PHP_EOL;
}

/*
|--------------------------------------------------------------------------
| Verify validator method
|--------------------------------------------------------------------------
*/

function verifyValidatorMethod(
    ReflectionClass $class,
    string $methodName
): void {

    $exists = $class->hasMethod($methodName);

    check(
        "Validator {$methodName} exists",
        $exists
    );

    if (!$exists) {
        return;
    }

    $method = $class->getMethod($methodName);

    check(
        "Validator {$methodName} is public",
        $method->isPublic()
    );

    check(
        "Validator {$methodName} is static",
        $method->isStatic()
    );

    displaySignature($method);
}

/*
|--------------------------------------------------------------------------
| Start contract verification
|--------------------------------------------------------------------------
*/

echo "========================================\n";

echo "TASTEORA AI\n";

echo "SUBMISSION SERVICE CONTRACT TESTS\n";

echo "========================================\n";

try {

    /*
    |--------------------------------------------------------------------------
    | 1. Verify dependencies
    |--------------------------------------------------------------------------
    */

    echo "\nDEPENDENCY VERIFICATION\n";

    foreach ($dependencies as $relativePath) {

        $path = $root .
            DIRECTORY_SEPARATOR .
            $relativePath;

        $exists = is_file($path);

        check(
            "Dependency exists: {$relativePath}",
            $exists
        );

        if (!$exists) {

            throw new RuntimeException(
                "Missing dependency: {$relativePath}"
            );
        }

        require_once $path;
    }

    /*
    |--------------------------------------------------------------------------
    | 2. Verify classes
    |--------------------------------------------------------------------------
    */

    echo "\nCLASS VERIFICATION\n";

    $classes = [

        'RecipeSubmissionService',

        'RecipeSubmission',

        'RecipeSubmissionValidator',

        'SubmissionStatistics',

        'AuthMiddleware',

        'Permission',

        'Session'
    ];

    foreach ($classes as $className) {

        check(
            "Class {$className} exists",
            class_exists($className)
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 3. Inspect service class
    |--------------------------------------------------------------------------
    */

    $service = new ReflectionClass(
        RecipeSubmissionService::class
    );

    check(
        'Submission service is instantiable',
        $service->isInstantiable()
    );

    echo "\nSERVICE CONSTRUCTOR\n";

    $constructor = $service->getConstructor();

    if ($constructor !== null) {

        displaySignature($constructor);

        check(
            'Service requires no constructor arguments',

            $constructor
                ->getNumberOfRequiredParameters() === 0
        );

    } else {

        check(
            'Service has an implicit constructor',
            true
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 4. Contributor service contracts
    |--------------------------------------------------------------------------
    */

    $contracts = [

        'submitRecipe' => [
            ['data'],
            1
        ],

        'getMySubmissions' => [
            ['page', 'limit', 'status', 'sort'],
            0
        ],

        'getMySubmission' => [
            ['submissionId'],
            1
        ],

        'getMyPendingSubmissions' => [
            ['page', 'limit'],
            0
        ],

        'getMyApprovedSubmissions' => [
            ['page', 'limit'],
            0
        ],

        'getMyRejectedSubmissions' => [
            ['page', 'limit'],
            0
        ],

        'updateSubmission' => [
            ['submissionId', 'changes'],
            2
        ],

        'withdrawSubmission' => [
            ['submissionId'],
            1
        ],

        'getMySubmissionFeedback' => [
            ['submissionId'],
            1
        ],

        'getMySubmissionActions' => [
            ['submissionId'],
            1
        ],

        'getMyStatistics' => [
            [],
            0
        ],

        'getMyDashboard' => [
            ['recentLimit'],
            0
        ],

        'getAdminAnalytics' => [
            ['months'],
            0
        ]
    ];

    foreach ($contracts as $method => $contract) {

        verifyMethod(

            $service,

            $method,

            $contract[0],

            $contract[1]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 5. Verify validator methods
    |--------------------------------------------------------------------------
    */

    echo "\nVALIDATOR CONTRACTS\n";

    $validator = new ReflectionClass(
        RecipeSubmissionValidator::class
    );

    $validatorMethods = [

        'validate',

        'validateUserId',

        'validateSubmissionId',

        'validateIngredients',

        'validateUpdate',

        'validateRejectionReason',

        'validateStatus',

        'normalise',

        'getLimits'
    ];

    foreach ($validatorMethods as $method) {

        verifyValidatorMethod(
            $validator,
            $method
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 6. Verify model methods
    |--------------------------------------------------------------------------
    */

    echo "\nMODEL CONTRACTS\n";

    $model = new ReflectionClass(
        RecipeSubmission::class
    );

    $modelMethods = [

        'create',

        'getById',

        'getByIdAndUser',

        'getByUserId',

        'getDetailedSubmission',

        'getSubmissionHistory',

        'getUserSummary',

        'getPendingSubmissions',

        'getByStatus',

        'countByUser',

        'countByStatus',

        'isPending',

        'update',

        'withdraw'
    ];

    foreach ($modelMethods as $methodName) {

        $exists = $model->hasMethod($methodName);

        check(
            "Model {$methodName} exists",
            $exists
        );

        if ($exists) {

            $method = $model->getMethod(
                $methodName
            );

            check(
                "Model {$methodName} is public",
                $method->isPublic()
            );

            displaySignature($method);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 7. Verify statistics model
    |--------------------------------------------------------------------------
    */

    echo "\nSTATISTICS CONTRACTS\n";

    $statistics = new ReflectionClass(
        SubmissionStatistics::class
    );

    $statisticsMethods = [

        'getGlobalStatistics',

        'getContributorStatistics',

        'getPendingQueueStatistics',

        'getDashboardAnalytics'
    ];

    foreach ($statisticsMethods as $methodName) {

        $exists = $statistics->hasMethod(
            $methodName
        );

        check(
            "Statistics {$methodName} exists",
            $exists
        );

        if ($exists) {

            $method = $statistics->getMethod(
                $methodName
            );

            check(
                "Statistics {$methodName} is public",
                $method->isPublic()
            );

            displaySignature($method);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 8. Verify permission configuration
    |--------------------------------------------------------------------------
    */

    echo "\nPERMISSION CONTRACTS\n";

    check(
        'Guest cannot submit recipes',

        !Permission::hasPermission(
            'guest',
            'submission.create'
        )
    );

    check(
        'Registered user can submit recipes',

        Permission::hasPermission(
            'user',
            'submission.create'
        )
    );

    check(
        'Administrator can submit recipes',

        Permission::hasPermission(
            'admin',
            'submission.create'
        )
    );

    check(
        'Regular user cannot approve submissions',

        !Permission::hasPermission(
            'user',
            'submission.approve'
        )
    );

    check(
        'Administrator can approve submissions',

        Permission::hasPermission(
            'admin',
            'submission.approve'
        )
    );

    check(
        'Regular user cannot reject submissions',

        !Permission::hasPermission(
            'user',
            'submission.reject'
        )
    );

    check(
        'Administrator can reject submissions',

        Permission::hasPermission(
            'admin',
            'submission.reject'
        )
    );

    check(
        'Regular user cannot access admin dashboard',

        !Permission::hasPermission(
            'user',
            'admin.dashboard'
        )
    );

    check(
        'Administrator can access admin dashboard',

        Permission::hasPermission(
            'admin',
            'admin.dashboard'
        )
    );

    /*
    |--------------------------------------------------------------------------
    | 9. Display validation limits
    |--------------------------------------------------------------------------
    */

    echo "\nVALIDATION LIMITS\n";

    $limits = RecipeSubmissionValidator::getLimits();

    check(
        'Validation limits returned as array',
        is_array($limits)
    );

    echo json_encode(

        $limits,

        JSON_PRETTY_PRINT |
        JSON_UNESCAPED_UNICODE |
        JSON_THROW_ON_ERROR

    ) . PHP_EOL;

} catch (Throwable $exception) {

    check(
        'Contract verification completed',
        false
    );

    echo get_class($exception) . PHP_EOL;

    echo $exception->getMessage() . PHP_EOL;
}

/*
|--------------------------------------------------------------------------
| Final test report
|--------------------------------------------------------------------------
*/

echo "\n========================================\n";

echo "SUBMISSION SERVICE CONTRACT RESULTS\n";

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
