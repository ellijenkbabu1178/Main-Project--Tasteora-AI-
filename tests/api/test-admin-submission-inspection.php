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
require_once $root . '/backend/services/RecipeModerationService.php';

$passed = 0;
$failed = 0;

$temporaryUsers = [];
$temporarySubmissions = [];

$pdo = null;
$baseline = null;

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

function createTemporaryUser(
    PDO $pdo,
    string $role,
    string $name
): int {

    global $temporaryUsers;

    $email = 'admin.inspection.'
        . bin2hex(random_bytes(10))
        . '@example.com';

    $password = password_hash(
        bin2hex(random_bytes(24)),
        PASSWORD_BCRYPT
    );

    $statement = $pdo->prepare(
        'INSERT INTO users
            (name, email, password, role)
         VALUES
            (:name, :email, :password, :role)'
    );

    $statement->execute([
        'name' => $name,
        'email' => $email,
        'password' => $password,
        'role' => $role
    ]);

    $id = (int) $pdo->lastInsertId();

    $temporaryUsers[] = $id;

    return $id;
}

function loginAs(int $userId): void
{
    $model = new User();

    $user = $model->getById($userId);

    if ($user === null) {

        throw new RuntimeException(
            'Temporary user not found.'
        );
    }

    Session::login($user);
}

function createSubmission(
    int $userId,
    string $title
): int {

    global $temporarySubmissions;

    $model = new RecipeSubmission();

    $id = $model->create([

        'user_id' => $userId,

        'title' => $title,

        'description' =>
            'Temporary administrator inspection recipe.',

        'ingredients' => [

            [
                'name' => 'Rice',
                'quantity' => '2',
                'unit' => 'cups'
            ],

            [
                'name' => 'Coconut',
                'quantity' => '1',
                'unit' => 'cup'
            ],

            [
                'name' => 'Salt',
                'quantity' => '1',
                'unit' => 'tsp'
            ]
        ],

        'instructions' =>
            'Cook rice and mix with coconut and salt.',

        'prep_time' => 15,

        'cooking_time' => 25,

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
    array $data,
    string $label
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
            "{$label} excludes {$field}",
            !in_array($field, $found, true)
        );
    }
}

/*
|--------------------------------------------------------------------------
| Initialise test session
|--------------------------------------------------------------------------
*/

ob_start();

try {

    Session::start();

    echo str_repeat('=', 65) . PHP_EOL;

    echo "TASTEORA AI\n";

    echo "ADMINISTRATOR SUBMISSION INSPECTION TESTS\n";

    echo str_repeat('=', 65) . PHP_EOL;

    $pdo = getDatabaseConnection();

    $baseline = getTableCounts($pdo);

    /*
    |--------------------------------------------------------------------------
    | Create temporary users
    |--------------------------------------------------------------------------
    */

    echo "\nTEMPORARY USER CREATION\n";

    $adminId = createTemporaryUser(
        $pdo,
        'admin',
        'Inspection Test Administrator'
    );

    $userId = createTemporaryUser(
        $pdo,
        'user',
        'Inspection Test Contributor'
    );

    check(
        'Administrator created',
        $adminId > 0
    );

    check(
        'Contributor created',
        $userId > 0
    );

    /*
    |--------------------------------------------------------------------------
    | Create temporary submission
    |--------------------------------------------------------------------------
    */

    loginAs($userId);

    $title = 'Inspection Test Rice '
        . bin2hex(random_bytes(6));

    $submissionId = createSubmission(
        $userId,
        $title
    );

    $model = new RecipeSubmission();

    $original = $model->getById($submissionId);

    check(
        'Temporary submission created',
        $original !== null
    );

    check(
        'Submission is Pending',
        ($original['status'] ?? null) === 'Pending'
    );

    /*
    |--------------------------------------------------------------------------
    | Guest security
    |--------------------------------------------------------------------------
    */

    echo "\nGUEST SECURITY TESTS\n";

    Session::logout();

    expectException(
        'Guest cannot inspect submission',
        static function () use ($submissionId): void {

            $service = new RecipeModerationService();

            $service->getSubmissionDetails(
                $submissionId
            );
        },
        AuthenticationException::class
    );

    expectException(
        'Guest cannot retrieve moderation options',
        static function () use ($submissionId): void {

            $service = new RecipeModerationService();

            $service->getModerationOptions(
                $submissionId
            );
        },
        AuthenticationException::class
    );

    /*
    |--------------------------------------------------------------------------
    | Regular user security
    |--------------------------------------------------------------------------
    */

    echo "\nREGULAR USER SECURITY TESTS\n";

    loginAs($userId);

    expectException(
        'Contributor cannot access administrator inspection',
        static function () use ($submissionId): void {

            $service = new RecipeModerationService();

            $service->getSubmissionDetails(
                $submissionId
            );
        },
        AuthorizationException::class
    );

    expectException(
        'Contributor cannot access moderation options',
        static function () use ($submissionId): void {

            $service = new RecipeModerationService();

            $service->getModerationOptions(
                $submissionId
            );
        },
        AuthorizationException::class
    );

    /*
    |--------------------------------------------------------------------------
    | Administrator authentication
    |--------------------------------------------------------------------------
    */

    echo "\nADMINISTRATOR AUTHENTICATION\n";

    loginAs($adminId);

    check(
        'Administrator authenticated',
        AuthMiddleware::isAuthenticated()
    );

    check(
        'Administrator role verified',
        AuthMiddleware::isAdmin()
    );

    check(
        'Dashboard permission granted',
        AuthMiddleware::hasPermission(
            'admin.dashboard'
        )
    );

    check(
        'Approval permission granted',
        AuthMiddleware::hasPermission(
            'submission.approve'
        )
    );

    check(
        'Rejection permission granted',
        AuthMiddleware::hasPermission(
            'submission.reject'
        )
    );

    $service = new RecipeModerationService();

    $beforeInspection = getTableCounts($pdo);

    /*
    |--------------------------------------------------------------------------
    | Submission details
    |--------------------------------------------------------------------------
    */

    echo "\nSUBMISSION DETAIL TESTS\n";

    $result = $service->getSubmissionDetails(
        $submissionId
    );

    check(
        'Submission details returned as array',
        is_array($result)
    );

    /*
     * Support a direct record or a submission wrapper.
     * Print the actual response for contract inspection.
     */

    $details = $result['submission'] ?? $result;

    check(
        'Submission ID is correct',
        (int) ($details['id'] ?? 0)
            === $submissionId
    );

    check(
        'Contributor ID is correct',
        (int) ($details['user_id'] ?? 0)
            === $userId
    );

    check(
        'Recipe title is correct',
        ($details['title'] ?? null) === $title
    );

    check(
        'Description preserved',
        ($details['description'] ?? null)
            === 'Temporary administrator inspection recipe.'
    );

    check(
        'Instructions preserved',
        ($details['instructions'] ?? null)
            === 'Cook rice and mix with coconut and salt.'
    );

    check(
        'Preparation time correct',
        (int) ($details['prep_time'] ?? -1) === 15
    );

    check(
        'Cooking time correct',
        (int) ($details['cooking_time'] ?? -1) === 25
    );

    check(
        'Servings correct',
        (int) ($details['servings'] ?? 0) === 4
    );

    check(
        'Difficulty correct',
        ($details['difficulty'] ?? null) === 'Easy'
    );

    check(
        'Region correct',
        ($details['region'] ?? null) === 'Kerala'
    );

    check(
        'Category correct',
        ($details['category'] ?? null) === 'Main Course'
    );

    check(
        'Dietary type correct',
        ($details['dietary_type'] ?? null) === 'Vegan'
    );

    check(
        'Submission status is Pending',
        ($details['status'] ?? null) === 'Pending'
    );

    check(
        'Reviewer not yet assigned',
        array_key_exists('reviewed_by', $details)
        && $details['reviewed_by'] === null
    );

    check(
        'Recipe not yet published',
        array_key_exists('published_recipe_id', $details)
        && $details['published_recipe_id'] === null
    );

    /*
    |--------------------------------------------------------------------------
    | Ingredient inspection
    |--------------------------------------------------------------------------
    */

    echo "\nINGREDIENT INSPECTION TESTS\n";

    $ingredients = $details['ingredients'] ?? [];

    check(
        'Ingredients returned as array',
        is_array($ingredients)
    );

    check(
        'Three ingredients returned',
        is_array($ingredients)
        && count($ingredients) === 3
    );

    $ingredientNames = array_column(
        $ingredients,
        'name'
    );

    foreach (['Rice', 'Coconut', 'Salt'] as $name) {

        check(
            "Ingredient {$name} present",
            in_array($name, $ingredientNames, true)
        );
    }

    $expectedIngredients = [
        'Rice' => ['2', 'cups'],
        'Coconut' => ['1', 'cup'],
        'Salt' => ['1', 'tsp']
    ];

    foreach ($ingredients as $ingredient) {

        $name = $ingredient['name'] ?? '';

        if (!isset($expectedIngredients[$name])) {

            check('Unexpected ingredient returned', false);

            continue;
        }

        check(
            "{$name} quantity preserved",
            ($ingredient['quantity'] ?? null)
                === $expectedIngredients[$name][0]
        );

        check(
            "{$name} unit preserved",
            ($ingredient['unit'] ?? null)
                === $expectedIngredients[$name][1]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Moderation options
    |--------------------------------------------------------------------------
    */

    echo "\nMODERATION OPTIONS TESTS\n";

    $options = $service->getModerationOptions(
        $submissionId
    );

    check(
        'Moderation options returned as array',
        is_array($options)
    );

    check(
        'Moderation options are not empty',
        $options !== []
    );

    echo "\nACTUAL MODERATION OPTIONS RESPONSE\n";

    echo json_encode(
        $options,
        JSON_PRETTY_PRINT
        | JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_THROW_ON_ERROR
    ) . PHP_EOL;

    /*
    |--------------------------------------------------------------------------
    | Response privacy
    |--------------------------------------------------------------------------
    */

    echo "\nRESPONSE PRIVACY TESTS\n";

    verifyNoSensitiveFields(
        $result,
        'Submission details'
    );

    verifyNoSensitiveFields(
        $options,
        'Moderation options'
    );

    /*
    |--------------------------------------------------------------------------
    | Read-only verification
    |--------------------------------------------------------------------------
    */

    echo "\nREAD-ONLY VERIFICATION\n";

    $afterInspection = getTableCounts($pdo);

    foreach ($beforeInspection as $table => $count) {

        check(
            "{$table} unchanged during inspection",
            $afterInspection[$table] === $count
        );
    }

    $after = $model->getById($submissionId);

    check(
        'Submission record remains unchanged',
        $after === $original
    );

    check(
        'Inspection does not approve submission',
        ($after['status'] ?? null) === 'Pending'
    );

    check(
        'Inspection does not publish recipe',
        array_key_exists('published_recipe_id', $after ?? [])
        && $after['published_recipe_id'] === null
    );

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

                check('Final database verification', false);
            }
        }
    }
}

echo PHP_EOL;

echo str_repeat('=', 65) . PHP_EOL;

echo "ADMINISTRATOR SUBMISSION INSPECTION RESULTS\n";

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
