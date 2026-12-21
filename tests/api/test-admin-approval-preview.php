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
require_once $root . '/backend/services/RecipeApprovalService.php';

$passed = 0;
$failed = 0;

$temporaryUsers = [];
$temporarySubmissions = [];

$pdo = null;
$baseline = null;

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
    string $role
): int {

    global $temporaryUsers;

    $email = 'admin.preview.'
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
        'name' => 'Approval Preview Test ' . $role,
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
    string $title,
    array $ingredients
): int {

    global $temporarySubmissions;

    $model = new RecipeSubmission();

    $id = $model->create([

        'user_id' => $userId,

        'title' => $title,

        'description' =>
            'Temporary approval preview test recipe.',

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

function verifyPreview(
    string $label,
    array $preview,
    int $submissionId,
    int $contributorId,
    int $reviewerId
): void {

    check(
        "{$label}: submission ID correct",
        (int) ($preview['submission_id'] ?? 0)
            === $submissionId
    );

    check(
        "{$label}: contributor ID correct",
        (int) ($preview['contributor_id'] ?? 0)
            === $contributorId
    );

    check(
        "{$label}: reviewer ID correct",
        (int) ($preview['reviewer_id'] ?? 0)
            === $reviewerId
    );

    check(
        "{$label}: status remains Pending",
        ($preview['status'] ?? null) === 'Pending'
    );

    check(
        "{$label}: recipe information available",
        isset($preview['recipe'])
        && is_array($preview['recipe'])
    );

    check(
        "{$label}: ingredient analysis available",
        isset($preview['ingredients'])
        && is_array($preview['ingredients'])
    );

    check(
        "{$label}: matching recipes available",
        isset($preview['matching_recipes'])
        && is_array($preview['matching_recipes'])
    );

    check(
        "{$label}: warnings available",
        isset($preview['warnings'])
        && is_array($preview['warnings'])
    );

    check(
        "{$label}: manual review flag available",
        isset($preview['requires_manual_review'])
        && is_bool($preview['requires_manual_review'])
    );

    check(
        "{$label}: validation passed",
        ($preview['validation_passed'] ?? null)
            === true
    );

    check(
        "{$label}: recipe not published",
        array_key_exists('published', $preview)
        && $preview['published'] === false
    );
}

function verifyIngredientCounts(
    string $label,
    array $preview,
    int $existing,
    int $new
): void {

    $analysis = $preview['ingredients'] ?? [];

    check(
        "{$label}: existing ingredient count",
        (int) ($analysis['existing_count'] ?? -1)
            === $existing
    );

    check(
        "{$label}: new ingredient count",
        (int) ($analysis['new_count'] ?? -1)
            === $new
    );

    check(
        "{$label}: total ingredient count",
        (int) ($analysis['total_count'] ?? -1)
            === ($existing + $new)
    );

    check(
        "{$label}: existing ingredient list",
        isset($analysis['existing_ingredients'])
        && is_array($analysis['existing_ingredients'])
        && count($analysis['existing_ingredients'])
            === $existing
    );

    check(
        "{$label}: new ingredient list",
        isset($analysis['new_ingredients'])
        && is_array($analysis['new_ingredients'])
        && count($analysis['new_ingredients'])
            === $new
    );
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

    echo "ADMINISTRATOR APPROVAL PREVIEW TESTS\n";

    echo str_repeat('=', 65) . PHP_EOL;

    $pdo = getDatabaseConnection();

    $baseline = getTableCounts($pdo);

    /*
    |--------------------------------------------------------------------------
    | Verify existing database records
    |--------------------------------------------------------------------------
    */

    echo "\nDATABASE FIXTURE VERIFICATION\n";

    $existingIngredients = $pdo->query(
        'SELECT id, name
         FROM ingredients
         ORDER BY id ASC
         LIMIT 2'
    )->fetchAll(PDO::FETCH_ASSOC);

    check(
        'At least two existing ingredients available',
        count($existingIngredients) === 2
    );

    if (count($existingIngredients) !== 2) {

        throw new RuntimeException(
            'Seed the ingredient dataset before testing.'
        );
    }

    $existingRecipe = $pdo->query(
        'SELECT id, title
         FROM recipes
         ORDER BY id ASC
         LIMIT 1'
    )->fetch(PDO::FETCH_ASSOC);

    check(
        'Existing recipe available',
        is_array($existingRecipe)
    );

    if (!is_array($existingRecipe)) {

        throw new RuntimeException(
            'Seed the recipe dataset before testing.'
        );
    }

    $suffix = bin2hex(random_bytes(8));

    $newIngredientName =
        'Preview Test Ingredient ' . $suffix;

    $uniqueTitle =
        'Preview Test Recipe ' . $suffix;

    $ingredientCheck = $pdo->prepare(
        'SELECT COUNT(*)
         FROM ingredients
         WHERE name = :name'
    );

    $ingredientCheck->execute([
        'name' => $newIngredientName
    ]);

    check(
        'New test ingredient does not already exist',
        (int) $ingredientCheck->fetchColumn() === 0
    );

    /*
    |--------------------------------------------------------------------------
    | Temporary users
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

    check(
        'Temporary administrator created',
        $adminId > 0
    );

    check(
        'Temporary contributor created',
        $contributorId > 0
    );

    loginAs($contributorId);

    /*
    |--------------------------------------------------------------------------
    | Create test submissions
    |--------------------------------------------------------------------------
    */

    echo "\nTEMPORARY SUBMISSION CREATION\n";

    $knownIngredients = [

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

    $mixedIngredients = [

        $knownIngredients[0],

        [
            'name' => $newIngredientName,
            'quantity' => '1',
            'unit' => 'tsp'
        ]
    ];

    $existingOnlyId = createSubmission(
        $contributorId,
        $uniqueTitle . ' Existing',
        $knownIngredients
    );

    $newIngredientId = createSubmission(
        $contributorId,
        $uniqueTitle . ' New',
        $mixedIngredients
    );

    $duplicateTitleId = createSubmission(
        $contributorId,
        $existingRecipe['title'],
        $knownIngredients
    );

    $model = new RecipeSubmission();

    $originalRecords = [];

    foreach ([
        $existingOnlyId,
        $newIngredientId,
        $duplicateTitleId
    ] as $id) {

        $record = $model->getById($id);

        check(
            "Submission {$id} created",
            $record !== null
        );

        check(
            "Submission {$id} is Pending",
            ($record['status'] ?? null) === 'Pending'
        );

        $originalRecords[$id] = $record;
    }

    /*
    |--------------------------------------------------------------------------
    | Guest access protection
    |--------------------------------------------------------------------------
    */

    echo "\nGUEST SECURITY TESTS\n";

    Session::logout();

    expectException(
        'Guest cannot preview approval',
        static function () use ($existingOnlyId): void {

            $service = new RecipeApprovalService();

            $service->prepareApproval(
                $existingOnlyId
            );
        },
        AuthenticationException::class
    );

    /*
    |--------------------------------------------------------------------------
    | Contributor access protection
    |--------------------------------------------------------------------------
    */

    echo "\nCONTRIBUTOR SECURITY TESTS\n";

    loginAs($contributorId);

    expectException(
        'Contributor cannot preview own approval',
        static function () use ($existingOnlyId): void {

            $service = new RecipeApprovalService();

            $service->prepareApproval(
                $existingOnlyId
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
        'Administrator role verified',
        AuthMiddleware::isAdmin()
    );

    check(
        'Administrator approval permission granted',
        AuthMiddleware::hasPermission(
            'submission.approve'
        )
    );

    $service = new RecipeApprovalService();

    $beforePreview = getTableCounts($pdo);

    /*
    |--------------------------------------------------------------------------
    | Scenario A: Existing ingredients
    |--------------------------------------------------------------------------
    */

    echo "\nSCENARIO A - EXISTING INGREDIENTS\n";

    $existingPreview = $service->prepareApproval(
        $existingOnlyId
    );

    verifyPreview(
        'Existing ingredients preview',
        $existingPreview,
        $existingOnlyId,
        $contributorId,
        $adminId
    );

    verifyIngredientCounts(
        'Existing ingredients preview',
        $existingPreview,
        2,
        0
    );

    check(
        'Unique recipe has no matching titles',
        ($existingPreview['matching_recipes'] ?? null)
            === []
    );

    check(
        'Existing-only recipe requires no manual review',
        ($existingPreview['requires_manual_review'] ?? null)
            === false
    );

    /*
    |--------------------------------------------------------------------------
    | Scenario B: New ingredient
    |--------------------------------------------------------------------------
    */

    echo "\nSCENARIO B - NEW INGREDIENT DETECTION\n";

    $newPreview = $service->prepareApproval(
        $newIngredientId
    );

    verifyPreview(
        'New ingredient preview',
        $newPreview,
        $newIngredientId,
        $contributorId,
        $adminId
    );

    verifyIngredientCounts(
        'New ingredient preview',
        $newPreview,
        1,
        1
    );

    check(
        'New ingredient generates warning',
        !empty($newPreview['warnings'])
    );

    check(
        'New ingredient requires manual review',
        ($newPreview['requires_manual_review'] ?? null)
            === true
    );

    $newIngredients =
        $newPreview['ingredients']['new_ingredients']
        ?? [];

    check(
        'Correct new ingredient identified',
        in_array(
            $newIngredientName,
            array_column($newIngredients, 'name'),
            true
        )
    );

    /*
    |--------------------------------------------------------------------------
    | Scenario C: Duplicate recipe title
    |--------------------------------------------------------------------------
    */

    echo "\nSCENARIO C - DUPLICATE TITLE DETECTION\n";

    $duplicatePreview = $service->prepareApproval(
        $duplicateTitleId
    );

    verifyPreview(
        'Duplicate title preview',
        $duplicatePreview,
        $duplicateTitleId,
        $contributorId,
        $adminId
    );

    verifyIngredientCounts(
        'Duplicate title preview',
        $duplicatePreview,
        2,
        0
    );

    check(
        'Existing recipe title detected',
        !empty($duplicatePreview['matching_recipes'])
    );

    check(
        'Duplicate title generates warning',
        !empty($duplicatePreview['warnings'])
    );

    check(
        'Duplicate title requires manual review',
        ($duplicatePreview['requires_manual_review'] ?? null)
            === true
    );

    $matchingRecipes =
        $duplicatePreview['matching_recipes'] ?? [];

    $matchingIds = array_map(
        'intval',
        array_column($matchingRecipes, 'id')
    );

    check(
        'Correct existing recipe identified',
        in_array(
            (int) $existingRecipe['id'],
            $matchingIds,
            true
        )
    );

    /*
    |--------------------------------------------------------------------------
    | Response privacy
    |--------------------------------------------------------------------------
    */

    echo "\nRESPONSE PRIVACY TESTS\n";

    verifyNoSensitiveFields(
        'Existing ingredients preview',
        $existingPreview
    );

    verifyNoSensitiveFields(
        'New ingredient preview',
        $newPreview
    );

    verifyNoSensitiveFields(
        'Duplicate title preview',
        $duplicatePreview
    );

    /*
    |--------------------------------------------------------------------------
    | Print actual preview responses
    |--------------------------------------------------------------------------
    */

    echo "\nACTUAL NEW INGREDIENT PREVIEW\n";

    echo json_encode(
        $newPreview,
        JSON_PRETTY_PRINT
        | JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_THROW_ON_ERROR
    ) . PHP_EOL;

    echo "\nACTUAL DUPLICATE TITLE PREVIEW\n";

    echo json_encode(
        $duplicatePreview,
        JSON_PRETTY_PRINT
        | JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_THROW_ON_ERROR
    ) . PHP_EOL;

    /*
    |--------------------------------------------------------------------------
    | Read-only operation verification
    |--------------------------------------------------------------------------
    */

    echo "\nREAD-ONLY OPERATION TESTS\n";

    $afterPreview = getTableCounts($pdo);

    foreach ($beforePreview as $table => $count) {

        check(
            "{$table} unchanged during preview",
            $afterPreview[$table] === $count
        );
    }

    foreach ($originalRecords as $id => $original) {

        $current = $model->getById($id);

        check(
            "Submission {$id} unchanged",
            $current === $original
        );

        check(
            "Submission {$id} remains Pending",
            ($current['status'] ?? null) === 'Pending'
        );

        check(
            "Submission {$id} not published",
            array_key_exists(
                'published_recipe_id',
                $current ?? []
            )
            && $current['published_recipe_id'] === null
        );
    }

    $ingredientCheck->execute([
        'name' => $newIngredientName
    ]);

    check(
        'Preview did not create the new ingredient',
        (int) $ingredientCheck->fetchColumn() === 0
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

echo "ADMINISTRATOR APPROVAL PREVIEW RESULTS\n";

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
