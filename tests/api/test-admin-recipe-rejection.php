<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__, 2);

require_once $root . '/backend/config/database.php';
require_once $root . '/backend/config/session.php';
require_once $root . '/backend/middleware/AuthMiddleware.php';
require_once $root . '/backend/models/User.php';
require_once $root . '/backend/models/RecipeSubmission.php';
require_once $root . '/backend/services/RecipeRejectionService.php';
require_once $root . '/backend/services/RecipePublishingService.php';
require_once $root . '/backend/services/RecipeSubmissionService.php';

$passed = 0;
$failed = 0;

$temporaryUsers = [];
$temporarySubmissions = [];

$pdo = null;
$baseline = null;
$contributorId = null;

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

function expectException(
    string $label,
    callable $callback,
    string $expectedClass
): void {

    try {

        $callback();

        check($label, false);

    } catch (Throwable $exception) {

        check(
            $label,
            $exception instanceof $expectedClass
        );

        echo '  Exception: '
            . get_class($exception)
            . PHP_EOL;
    }
}

function getTableCounts(PDO $pdo): array
{
    $tables = [
        'users',
        'recipes',
        'ingredients',
        'recipe_ingredients',
        'favourites',
        'ratings_reviews',
        'recipe_submissions'
    ];

    $counts = [];

    foreach ($tables as $table) {

        $counts[$table] = (int) $pdo
            ->query("SELECT COUNT(*) FROM `{$table}`")
            ->fetchColumn();
    }

    return $counts;
}

function verifyCounts(
    string $label,
    array $before,
    array $after
): void {

    foreach ($before as $table => $count) {

        check(
            "{$label}: {$table} unchanged",
            $after[$table] === $count
        );
    }
}

function createTemporaryUser(
    PDO $pdo,
    string $role
): int {

    global $temporaryUsers;

    $statement = $pdo->prepare(
        'INSERT INTO users
            (name, email, password, role)
         VALUES
            (:name, :email, :password, :role)'
    );

    $statement->execute([

        'name' => 'Rejection Test ' . $role,

        'email' => 'admin.rejection.'
            . bin2hex(random_bytes(10))
            . '@example.com',

        'password' => password_hash(
            bin2hex(random_bytes(24)),
            PASSWORD_BCRYPT
        ),

        'role' => $role
    ]);

    $id = (int) $pdo->lastInsertId();

    $temporaryUsers[] = $id;

    return $id;
}

function loginAs(int $userId): void
{
    $user = (new User())->getById($userId);

    if ($user === null) {

        throw new RuntimeException(
            'Temporary user not found.'
        );
    }

    Session::login($user);
}

function createSubmission(
    int $userId,
    string $title,
    array $ingredients
): int {

    global $temporarySubmissions;

    $model = new RecipeSubmission();

    $id = $model->create([

        'user_id' => $userId,

        'title' => $title,

        'description' =>
            'Temporary recipe rejection test.',

        'ingredients' => $ingredients,

        'instructions' =>
            'Combine ingredients and cook until ready.',

        'prep_time' => 10,

        'cooking_time' => 20,

        'servings' => 4,

        'difficulty' => 'Easy',

        'region' => 'Kerala',

        'category' => 'Main Course',

        'dietary_type' => 'Vegan',

        'image' => null
    ]);

    $temporarySubmissions[] = $id;

    return $id;
}

function verifyNoSensitiveFields(
    string $label,
    array $data
): void {

    $protected = [
        'password',
        'password_hash',
        'session_id',
        'csrf_token',
        'stack_trace'
    ];

    $found = [];

    $iterator = new RecursiveIteratorIterator(
        new RecursiveArrayIterator($data),
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($iterator as $key => $value) {

        if (in_array($key, $protected, true)) {

            $found[] = $key;
        }
    }

    foreach ($protected as $field) {

        check(
            "{$label}: excludes {$field}",
            !in_array($field, $found, true)
        );
    }
}

ob_start();

try {

    Session::start();

    echo str_repeat('=', 65) . PHP_EOL;

    echo "TASTEORA AI\n";

    echo "ADMINISTRATOR RECIPE REJECTION TESTS\n";

    echo str_repeat('=', 65) . PHP_EOL;

    $pdo = getDatabaseConnection();

    $baseline = getTableCounts($pdo);

    /*
    |--------------------------------------------------------------------------
    | Existing ingredient fixtures
    |--------------------------------------------------------------------------
    */

    $existingIngredients = $pdo->query(
        'SELECT id, name
         FROM ingredients
         ORDER BY id ASC
         LIMIT 2'
    )->fetchAll(PDO::FETCH_ASSOC);

    if (count($existingIngredients) !== 2) {

        throw new RuntimeException(
            'At least two existing ingredients are required.'
        );
    }

    $ingredients = [

        [
            'name' => $existingIngredients[0]['name'],
            'quantity' => '2',
            'unit' => 'cups'
        ],

        [
            'name' => $existingIngredients[1]['name'],
            'quantity' => '1',
            'unit' => 'cup'
        ]
    ];

    /*
    |--------------------------------------------------------------------------
    | Temporary user accounts
    |--------------------------------------------------------------------------
    */

    echo "\nTEMPORARY USER CREATION\n";

    $adminId = createTemporaryUser(
        $pdo,
        'admin'
    );

    $contributorId = createTemporaryUser(
        $pdo,
        'user'
    );

    $otherUserId = createTemporaryUser(
        $pdo,
        'user'
    );

    check(
        'Temporary administrator created',
        $adminId > 0
    );

    check(
        'Temporary contributor created',
        $contributorId > 0
    );

    check(
        'Second contributor created',
        $otherUserId > 0
    );

    /*
    |--------------------------------------------------------------------------
    | Create test submissions
    |--------------------------------------------------------------------------
    */

    loginAs($contributorId);

    $suffix = bin2hex(random_bytes(8));

    $rejectionTitle =
        'Rejection Test Recipe ' . $suffix;

    $approvalTitle =
        'Rejection Approved Test ' . $suffix;

    $rejectionId = createSubmission(
        $contributorId,
        $rejectionTitle,
        $ingredients
    );

    $approvalId = createSubmission(
        $contributorId,
        $approvalTitle,
        $ingredients
    );

    $model = new RecipeSubmission();

    $original = $model->getById($rejectionId);

    check(
        'Rejection test submission created',
        $original !== null
    );

    check(
        'Rejection submission initially Pending',
        ($original['status'] ?? null) === 'Pending'
    );

    check(
        'Approval test submission initially Pending',
        ($model->getById($approvalId)['status'] ?? null)
            === 'Pending'
    );

    $reason =
        'Please provide clearer cooking instructions '
        . 'and accurate ingredient measurements.';

    /*
    |--------------------------------------------------------------------------
    | Guest access protection
    |--------------------------------------------------------------------------
    */

    echo "\nGUEST SECURITY TESTS\n";

    Session::logout();

    expectException(
        'Guest cannot reject submissions',
        static function () use (
            $rejectionId,
            $reason
        ): void {

            (new RecipeRejectionService())
                ->rejectSubmission(
                    $rejectionId,
                    $reason
                );
        },
        AuthenticationException::class
    );

    check(
        'Guest attempt leaves submission unchanged',
        $model->getById($rejectionId) === $original
    );

    /*
    |--------------------------------------------------------------------------
    | Regular user access protection
    |--------------------------------------------------------------------------
    */

    echo "\nCONTRIBUTOR SECURITY TESTS\n";

    loginAs($contributorId);

    expectException(
        'Contributor cannot reject own submission',
        static function () use (
            $rejectionId,
            $reason
        ): void {

            (new RecipeRejectionService())
                ->rejectSubmission(
                    $rejectionId,
                    $reason
                );
        },
        AuthorizationException::class
    );

    check(
        'Contributor attempt leaves submission unchanged',
        $model->getById($rejectionId) === $original
    );

    /*
    |--------------------------------------------------------------------------
    | Administrator authentication
    |--------------------------------------------------------------------------
    */

    echo "\nADMINISTRATOR AUTHENTICATION\n";

    loginAs($adminId);

    check(
        'Administrator role verified',
        AuthMiddleware::isAdmin()
    );

    check(
        'Rejection permission granted',
        AuthMiddleware::hasPermission(
            'submission.reject'
        )
    );

    $service = new RecipeRejectionService();

    /*
    |--------------------------------------------------------------------------
    | Rejection reason validation
    |--------------------------------------------------------------------------
    */

    echo "\nREJECTION REASON VALIDATION\n";

    $invalidReasons = [

        'Empty reason' => '',

        'Whitespace-only reason' => '     ',

        'Reason too short' => 'Bad',

        'Reason too long' => str_repeat('A', 2001),

        'Null reason' => null,

        'Numeric reason' => 12345,

        'Array reason' => ['Invalid reason']
    ];

    $before = getTableCounts($pdo);

    foreach ($invalidReasons as $label => $value) {

        expectException(
            $label . ' rejected',
            static function () use (
                $service,
                $rejectionId,
                $value
            ): void {

                $service->rejectSubmission(
                    $rejectionId,
                    $value
                );
            },
            InvalidArgumentException::class
        );

        check(
            "{$label}: submission unchanged",
            $model->getById($rejectionId)
                === $original
        );
    }

    verifyCounts(
        'Invalid rejection reasons',
        $before,
        getTableCounts($pdo)
    );

    /*
    |--------------------------------------------------------------------------
    | Successful rejection
    |--------------------------------------------------------------------------
    */

    echo "\nSUCCESSFUL REJECTION TESTS\n";

    $before = getTableCounts($pdo);

    $result = $service->rejectSubmission(
        $rejectionId,
        $reason
    );

    check(
        'Rejection response returned',
        is_array($result)
    );

    check(
        'Action is rejected',
        ($result['action'] ?? null) === 'rejected'
    );

    check(
        'Correct submission ID returned',
        (int) ($result['submission_id'] ?? 0)
            === $rejectionId
    );

    check(
        'Correct contributor ID returned',
        (int) ($result['contributor_id'] ?? 0)
            === $contributorId
    );

    check(
        'Correct recipe title returned',
        ($result['title'] ?? null)
            === $rejectionTitle
    );

    check(
        'Response status is Rejected',
        ($result['status'] ?? null) === 'Rejected'
    );

    check(
        'Correct reviewer ID returned',
        (int) ($result['reviewer_id'] ?? 0)
            === $adminId
    );

    check(
        'Reviewer name returned',
        !empty($result['reviewer_name'])
    );

    check(
        'Review timestamp returned',
        !empty($result['reviewed_at'])
    );

    check(
        'Rejection reason returned correctly',
        ($result['rejection_reason'] ?? null)
            === $reason
    );

    check(
        'Rejected recipe not published',
        array_key_exists('published', $result)
        && $result['published'] === false
    );

    /*
    |--------------------------------------------------------------------------
    | Database record verification
    |--------------------------------------------------------------------------
    */

    echo "\nDATABASE REJECTION VERIFICATION\n";

    $rejected = $model->getById($rejectionId);

    check(
        'Rejected submission remains in database',
        $rejected !== null
    );

    check(
        'Database status is Rejected',
        ($rejected['status'] ?? null) === 'Rejected'
    );

    check(
        'Database reviewer is correct',
        (int) ($rejected['reviewed_by'] ?? 0)
            === $adminId
    );

    check(
        'Database review timestamp recorded',
        !empty($rejected['reviewed_at'])
    );

    check(
        'Database rejection reason correct',
        ($rejected['rejection_reason'] ?? null)
            === $reason
    );

    check(
        'Published recipe ID remains null',
        array_key_exists(
            'published_recipe_id',
            $rejected ?? []
        )
        && $rejected['published_recipe_id'] === null
    );

    foreach ([
        'user_id',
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
    ] as $field) {

        check(
            "Original {$field} preserved",
            array_key_exists($field, $rejected ?? [])
            && $rejected[$field] === $original[$field]
        );
    }

    verifyCounts(
        'Successful rejection',
        $before,
        getTableCounts($pdo)
    );

    /*
    |--------------------------------------------------------------------------
    | Repeated rejection protection
    |--------------------------------------------------------------------------
    */

    echo "\nREPEATED REJECTION PROTECTION\n";

    $before = getTableCounts($pdo);

    expectException(
        'Repeated rejection blocked',
        static function () use (
            $service,
            $rejectionId
        ): void {

            $service->rejectSubmission(
                $rejectionId,
                'A different rejection reason.'
            );
        },
        RuntimeException::class
    );

    check(
        'Original rejection reason preserved',
        $model->getById($rejectionId) === $rejected
    );

    verifyCounts(
        'Repeated rejection',
        $before,
        getTableCounts($pdo)
    );

    /*
    |--------------------------------------------------------------------------
    | Rejected recipe publishing protection
    |--------------------------------------------------------------------------
    */

    echo "\nREJECTED RECIPE PUBLISHING PROTECTION\n";

    $before = getTableCounts($pdo);

    expectException(
        'Rejected submission cannot be published',
        static function () use (
            $rejectionId
        ): void {

            (new RecipePublishingService())
                ->publishSubmission(
                    $rejectionId,
                    false,
                    false
                );
        },
        RuntimeException::class
    );

    check(
        'Rejected submission remains unchanged',
        $model->getById($rejectionId) === $rejected
    );

    verifyCounts(
        'Blocked rejected recipe publishing',
        $before,
        getTableCounts($pdo)
    );

    /*
    |--------------------------------------------------------------------------
    | Approved recipe rejection protection
    |--------------------------------------------------------------------------
    */

    echo "\nAPPROVED RECIPE REJECTION PROTECTION\n";

    $published = (new RecipePublishingService())
        ->publishSubmission(
            $approvalId,
            false,
            false
        );

    check(
        'Second test submission published',
        ($published['published'] ?? null) === true
    );

    $approved = $model->getById($approvalId);

    check(
        'Second submission is Approved',
        ($approved['status'] ?? null) === 'Approved'
    );

    $before = getTableCounts($pdo);

    expectException(
        'Approved submission cannot be rejected',
        static function () use (
            $service,
            $approvalId,
            $reason
        ): void {

            $service->rejectSubmission(
                $approvalId,
                $reason
            );
        },
        RuntimeException::class
    );

    check(
        'Approved submission remains unchanged',
        $model->getById($approvalId) === $approved
    );

    verifyCounts(
        'Blocked approved recipe rejection',
        $before,
        getTableCounts($pdo)
    );

    /*
    |--------------------------------------------------------------------------
    | Contributor feedback
    |--------------------------------------------------------------------------
    */

    echo "\nCONTRIBUTOR FEEDBACK TESTS\n";

    loginAs($contributorId);

    $contributorService =
        new RecipeSubmissionService();

    $feedback = $contributorService
        ->getMySubmissionFeedback(
            $rejectionId
        );

    check(
        'Contributor feedback returned',
        is_array($feedback)
        && $feedback !== []
    );

    /*
     * Inspect the feedback response recursively
     * because the exact response nesting may vary.
     */

    $feedbackValues = [];

    $iterator = new RecursiveIteratorIterator(
        new RecursiveArrayIterator($feedback)
    );

    foreach ($iterator as $value) {

        $feedbackValues[] = $value;
    }

    check(
        'Contributor receives rejection reason',
        in_array(
            $reason,
            $feedbackValues,
            true
        )
    );

    check(
        'Contributor receives Rejected status',
        in_array(
            'Rejected',
            $feedbackValues,
            true
        )
    );

    $rejectedList = $contributorService
        ->getMyRejectedSubmissions(1, 100);

    $rejectedIds = array_map(
        'intval',
        array_column(
            $rejectedList['records'] ?? [],
            'id'
        )
    );

    check(
        'Rejected recipe appears in contributor history',
        in_array(
            $rejectionId,
            $rejectedIds,
            true
        )
    );

    check(
        'Approved recipe excluded from rejected list',
        !in_array(
            $approvalId,
            $rejectedIds,
            true
        )
    );

    /*
    |--------------------------------------------------------------------------
    | Feedback privacy
    |--------------------------------------------------------------------------
    */

    echo "\nFEEDBACK PRIVACY TESTS\n";

    verifyNoSensitiveFields(
        'Rejection response',
        $result
    );

    verifyNoSensitiveFields(
        'Contributor feedback',
        $feedback
    );

    loginAs($otherUserId);

    expectException(
        'Other contributor cannot access rejection feedback',
        static function () use (
            $rejectionId
        ): void {

            (new RecipeSubmissionService())
                ->getMySubmissionFeedback(
                    $rejectionId
                );
        },
        RuntimeException::class
    );

    /*
    |--------------------------------------------------------------------------
    | Display actual responses
    |--------------------------------------------------------------------------
    */

    echo "\nACTUAL REJECTION RESPONSE\n";

    echo json_encode(
        $result,
        JSON_PRETTY_PRINT
        | JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_THROW_ON_ERROR
    ) . PHP_EOL;

    echo "\nACTUAL CONTRIBUTOR FEEDBACK\n";

    echo json_encode(
        $feedback,
        JSON_PRETTY_PRINT
        | JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_THROW_ON_ERROR
    ) . PHP_EOL;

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

} finally {

    echo "\nTEMPORARY DATA CLEANUP\n";

    try {

        Session::logout();

    } catch (Throwable $exception) {

        check('Session cleanup', false);
    }

    if ($pdo instanceof PDO) {

        /*
        |--------------------------------------------------------------------------
        | Remove temporary submissions
        |--------------------------------------------------------------------------
        */

        foreach ($temporarySubmissions as $id) {

            try {

                $statement = $pdo->prepare(
                    'DELETE FROM recipe_submissions
                     WHERE id = :id'
                );

                $statement->execute([
                    'id' => $id
                ]);

                check(
                    "Temporary submission {$id} removed",
                    $statement->rowCount() === 1
                );

            } catch (Throwable $exception) {

                check(
                    "Temporary submission {$id} removed",
                    false
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Remove recipes belonging to the test contributor
        |--------------------------------------------------------------------------
        */

        if ($contributorId !== null) {

            try {

                $statement = $pdo->prepare(
                    'SELECT id
                     FROM recipes
                     WHERE created_by = :user_id'
                );

                $statement->execute([
                    'user_id' => $contributorId
                ]);

                $recipeIds = $statement->fetchAll(
                    PDO::FETCH_COLUMN
                );

                foreach ($recipeIds as $recipeId) {

                    $delete = $pdo->prepare(
                        'DELETE FROM recipes
                         WHERE id = :id
                         AND created_by = :user_id'
                    );

                    $delete->execute([
                        'id' => $recipeId,
                        'user_id' => $contributorId
                    ]);

                    check(
                        "Temporary recipe {$recipeId} removed",
                        $delete->rowCount() === 1
                    );
                }

            } catch (Throwable $exception) {

                check(
                    'Temporary published recipe cleanup',
                    false
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Remove temporary users
        |--------------------------------------------------------------------------
        */

        foreach ($temporaryUsers as $id) {

            try {

                $statement = $pdo->prepare(
                    'DELETE FROM users
                     WHERE id = :id'
                );

                $statement->execute([
                    'id' => $id
                ]);

                check(
                    "Temporary user {$id} removed",
                    $statement->rowCount() === 1
                );

            } catch (Throwable $exception) {

                check(
                    "Temporary user {$id} removed",
                    false
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Verify database baseline restored
        |--------------------------------------------------------------------------
        */

        if ($baseline !== null) {

            try {

                $finalCounts = getTableCounts($pdo);

                foreach ($baseline as $table => $count) {

                    check(
                        "{$table} restored to baseline",
                        $finalCounts[$table] === $count
                    );

                    echo "  Before: {$count}";

                    echo " | After: {$finalCounts[$table]}\n";
                }

            } catch (Throwable $exception) {

                check(
                    'Final database verification',
                    false
                );
            }
        }
    }
}

echo PHP_EOL;

echo str_repeat('=', 65) . PHP_EOL;

echo "ADMINISTRATOR RECIPE REJECTION RESULTS\n";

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

ob_end_flush();

exit(
    $failed === 0 && $passed > 0
        ? 0
        : 1
);
