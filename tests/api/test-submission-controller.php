<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../../backend/api/controllers/RecipeSubmissionController.php';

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
| Verify method parameter names
|--------------------------------------------------------------------------
*/

function verifyParameters(
    ReflectionMethod $method,
    array $expected
): void {

    $actual = array_map(

        fn(ReflectionParameter $parameter): string =>
            $parameter->getName(),

        $method->getParameters()
    );

    check(
        "{$method->getName()} parameter contract",
        $actual === $expected
    );

    if ($actual !== $expected) {

        echo "Expected: " .
            json_encode($expected) .
            PHP_EOL;

        echo "Actual: " .
            json_encode($actual) .
            PHP_EOL;
    }
}

/*
|--------------------------------------------------------------------------
| Start tests
|--------------------------------------------------------------------------
*/

echo "========================================\n";
echo "TASTEORA AI\n";
echo "SUBMISSION CONTROLLER TESTS\n";
echo "========================================\n";

try {

    /*
    |--------------------------------------------------------------------------
    | 1. Controller class
    |--------------------------------------------------------------------------
    */

    $controller = new ReflectionClass(
        RecipeSubmissionController::class
    );

    check(
        'Controller class exists',
        class_exists(
            RecipeSubmissionController::class
        )
    );

    check(
        'Controller is final',
        $controller->isFinal()
    );

    /*
    |--------------------------------------------------------------------------
    | 2. Public controller methods
    |--------------------------------------------------------------------------
    */

    $methods = [

        'store',
        'index',
        'show',
        'pending',
        'approved',
        'rejected',
        'update',
        'destroy',
        'feedback',
        'actions',
        'statistics',
        'dashboard'
    ];

    foreach ($methods as $methodName) {

        echo "\nMETHOD: {$methodName}\n";

        $exists = $controller->hasMethod(
            $methodName
        );

        check(
            "{$methodName} exists",
            $exists
        );

        if (!$exists) {
            continue;
        }

        $method = $controller->getMethod(
            $methodName
        );

        check(
            "{$methodName} is public",
            $method->isPublic()
        );

        check(
            "{$methodName} is static",
            $method->isStatic()
        );

        check(
            "{$methodName} has two parameters",

            $method->getNumberOfParameters() === 2
        );

        check(
            "{$methodName} has one required parameter",

            $method
                ->getNumberOfRequiredParameters() === 1
        );

        verifyParameters(
            $method,
            ['request', 'parameters']
        );

        $parameters = $method->getParameters();

        check(
            "{$methodName} accepts Request",

            isset($parameters[0]) &&

            (string) $parameters[0]->getType()
                === 'Request'
        );

        check(
            "{$methodName} accepts route parameters",

            isset($parameters[1]) &&

            (string) $parameters[1]->getType()
                === 'array'
        );

        check(
            "{$methodName} returns void",

            (string) $method->getReturnType()
                === 'void'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 3. Private security helpers
    |--------------------------------------------------------------------------
    */

    echo "\nSECURITY HELPERS\n";

    $helpers = [

        'requireUser',
        'validateQuery',
        'validateBody',
        'getSubmissionId',
        'requireOwnedSubmission',
        'requirePending',
        'getStatus',
        'getSort',
        'validateSubmission',
        'validateChanges'
    ];

    foreach ($helpers as $helper) {

        $exists = $controller->hasMethod(
            $helper
        );

        check(
            "{$helper} exists",
            $exists
        );

        if (!$exists) {
            continue;
        }

        $method = $controller->getMethod(
            $helper
        );

        check(
            "{$helper} is private",
            $method->isPrivate()
        );

        check(
            "{$helper} is static",
            $method->isStatic()
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 4. Allowed submission fields
    |--------------------------------------------------------------------------
    */

    echo "\nFIELD PROTECTION\n";

    $allowedFields = $controller->getConstant(
        'ALLOWED_FIELDS'
    );

    check(
        'Allowed fields are defined',
        is_array($allowedFields)
    );

    $expectedFields = [

        'title',
        'description',
        'ingredients',
        'instructions',
        'prep_time',
        'cooking_time',
        'servings',
        'difficulty',
        'region',
        'category',
        'dietary_type',
        'image'
    ];

    check(
        'Exactly twelve permitted submission fields',

        $allowedFields === $expectedFields
    );

    $protectedFields = [

        'id',
        'user_id',
        'role',
        'status',
        'reviewed_by',
        'reviewed_at',
        'rejection_reason',
        'published_recipe_id',
        'submitted_at'
    ];

    foreach ($protectedFields as $field) {

        check(
            "Protected field {$field} excluded",

            is_array($allowedFields) &&

            !in_array(
                $field,
                $allowedFields,
                true
            )
        );
    }

    check(
        'Required submission fields configured',

        $controller->getConstant(
            'REQUIRED_FIELDS'
        ) === [
            'title',
            'ingredients',
            'instructions'
        ]
    );

    check(
        'Valid submission statuses configured',

        $controller->getConstant(
            'STATUSES'
        ) === [
            'Pending',
            'Approved',
            'Rejected'
        ]
    );

    check(
        'Sorting options configured',

        $controller->getConstant(
            'SORT_OPTIONS'
        ) === [
            'newest',
            'oldest'
        ]
    );

    /*
    |--------------------------------------------------------------------------
    | 5. Verify service compatibility
    |--------------------------------------------------------------------------
    */

    echo "\nSERVICE COMPATIBILITY\n";

    $service = new ReflectionClass(
        RecipeSubmissionService::class
    );

    $contracts = [

        'submitRecipe' => [
            'data'
        ],

        'getMySubmissions' => [
            'page',
            'limit',
            'status',
            'sort'
        ],

        'getMySubmission' => [
            'submissionId'
        ],

        'getMyPendingSubmissions' => [
            'page',
            'limit'
        ],

        'getMyApprovedSubmissions' => [
            'page',
            'limit'
        ],

        'getMyRejectedSubmissions' => [
            'page',
            'limit'
        ],

        'updateSubmission' => [
            'submissionId',
            'changes'
        ],

        'withdrawSubmission' => [
            'submissionId'
        ],

        'getMySubmissionFeedback' => [
            'submissionId'
        ],

        'getMySubmissionActions' => [
            'submissionId'
        ],

        'getMyStatistics' => [],

        'getMyDashboard' => [
            'recentLimit'
        ]
    ];

    foreach ($contracts as $name => $parameters) {

        $exists = $service->hasMethod($name);

        check(
            "Service method {$name} exists",
            $exists
        );

        if (!$exists) {
            continue;
        }

        $method = $service->getMethod($name);

        check(
            "Service method {$name} is public",
            $method->isPublic()
        );

        verifyParameters(
            $method,
            $parameters
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 6. Verify model compatibility
    |--------------------------------------------------------------------------
    */

    echo "\nMODEL COMPATIBILITY\n";

    $model = new ReflectionClass(
        RecipeSubmission::class
    );

    check(
        'Ownership lookup method exists',

        $model->hasMethod('getByIdAndUser')
    );

    if ($model->hasMethod('getByIdAndUser')) {

        $method = $model->getMethod(
            'getByIdAndUser'
        );

        verifyParameters(
            $method,
            ['submissionId', 'userId']
        );

        check(
            'Ownership lookup is public',
            $method->isPublic()
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 7. Verify controller source references
    |--------------------------------------------------------------------------
    */

    echo "\nCONTROLLER SOURCE CHECKS\n";

    $source = file_get_contents(
        $controller->getFileName()
    );

    if ($source === false) {

        throw new RuntimeException(
            'Unable to read controller source.'
        );
    }

    $requiredReferences = [

        'AuthMiddleware::requireLogin(',

        'AuthMiddleware::requirePermission(',

        "'submission.create'",

        'RecipeSubmissionValidator::validate(',

        'RecipeSubmissionValidator::validateUpdate(',

        'RecipeSubmissionValidator::validateSubmissionId(',

        '->getByIdAndUser(',

        'self::requireOwnedSubmission(',

        'self::requirePending(',

        'Response::created(',

        'Response::success(',

        '->getPagination(',

        '->getQueryInteger(',

        '->submitRecipe(',

        '->updateSubmission(',

        '->withdrawSubmission('
    ];

    foreach ($requiredReferences as $reference) {

        check(
            "Controller references {$reference}",

            str_contains(
                $source,
                $reference
            )
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 8. Test validation helpers without database
    |--------------------------------------------------------------------------
    */

    echo "\nVALIDATION BEHAVIOUR\n";

    $bodyValidator = $controller->getMethod(
        'validateBody'
    );

    $bodyValidator->invoke(
        null,
        ['title' => 'Test recipe'],
        ['title'],
        ['title']
    );

    check(
        'Valid request body accepted',
        true
    );

    try {

        $bodyValidator->invoke(
            null,
            ['status' => 'Approved'],
            $expectedFields
        );

        check(
            'Status injection rejected',
            false
        );

    } catch (ApiException $exception) {

        check(
            'Status injection rejected with 422',

            $exception->getCode() === 422
        );
    }

    try {

        $bodyValidator->invoke(
            null,
            ['user_id' => 1],
            $expectedFields
        );

        check(
            'User ID injection rejected',
            false
        );

    } catch (ApiException $exception) {

        check(
            'User ID injection rejected with 422',

            $exception->getCode() === 422
        );
    }

    try {

        $bodyValidator->invoke(
            null,
            [],
            $expectedFields,
            ['title']
        );

        check(
            'Missing required field rejected',
            false
        );

    } catch (ApiException $exception) {

        check(
            'Missing required field rejected with 422',

            $exception->getCode() === 422
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 9. Verify submission status restrictions
    |--------------------------------------------------------------------------
    */

    echo "\nSTATUS PROTECTION\n";

    $pendingValidator = $controller->getMethod(
        'requirePending'
    );

    $pendingValidator->invoke(
        null,
        ['status' => 'Pending']
    );

    check(
        'Pending submission accepted',
        true
    );

    foreach (['Approved', 'Rejected'] as $status) {

        try {

            $pendingValidator->invoke(
                null,
                ['status' => $status]
            );

            check(
                "{$status} submission modification blocked",
                false
            );

        } catch (ApiException $exception) {

            check(
                "{$status} submission rejected with 409",

                $exception->getCode() === 409
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 10. Verify submission ID validation
    |--------------------------------------------------------------------------
    */

    echo "\nIDENTIFIER VALIDATION\n";

    $idValidator = $controller->getMethod(
        'getSubmissionId'
    );

    check(
        'Valid numeric route ID accepted',

        $idValidator->invoke(
            null,
            ['id' => '1']
        ) === 1
    );

    foreach (
        [
            '0',
            '-1',
            'abc',
            '1.5',
            '2147483648',
            null
        ] as $invalidId
    ) {

        try {

            $idValidator->invoke(
                null,
                ['id' => $invalidId]
            );

            check(
                'Invalid identifier rejected: ' .
                    json_encode($invalidId),

                false
            );

        } catch (ApiException $exception) {

            check(
                'Invalid identifier returns 422: ' .
                    json_encode($invalidId),

                $exception->getCode() === 422
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 11. Verify empty update rejection
    |--------------------------------------------------------------------------
    */

    $changesValidator = $controller->getMethod(
        'validateChanges'
    );

    try {

        $changesValidator->invoke(
            null,
            []
        );

        check(
            'Empty update rejected',
            false
        );

    } catch (ApiException $exception) {

        check(
            'Empty update rejected with 422',

            $exception->getCode() === 422
        );
    }

} catch (Throwable $exception) {

    check(
        'Controller test execution completed',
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

echo "\n========================================\n";

echo "SUBMISSION CONTROLLER TEST RESULTS\n";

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
