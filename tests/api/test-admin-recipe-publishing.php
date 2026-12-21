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
require_once $root . '/backend/services/RecipePublishingService.php';

$passed = 0;
$failed = 0;

$temporaryUsers = [];
$temporarySubmissions = [];
$temporaryRecipes = [];
$temporaryIngredients = [];

$pdo = null;
$baseline = null;
$contributorId = null;
$newIngredientName = null;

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

        'name' => 'Publishing Test ' . $role,

        'email' => 'admin.publishing.'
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
            'Temporary publishing test recipe.',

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

function verifyUnchangedCounts(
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

function verifyPublishedRecipe(
    PDO $pdo,
    array $result,
    int $submissionId,
    int $contributorId,
    int $adminId,
    string $title,
    int $ingredientCount
): int {

    global $temporaryRecipes;

    $recipeId = (int) ($result['recipe_id'] ?? 0);

    if ($recipeId <= 0) {

        throw new RuntimeException(
            'Publishing did not return a valid recipe ID.'
        );
    }

    $statement = $pdo->prepare(
        'SELECT *
         FROM recipes
         WHERE id = :id
         AND created_by = :contributor_id'
    );

    $statement->execute([
        'id' => $recipeId,
        'contributor_id' => $contributorId
    ]);

    $recipe = $statement->fetch(PDO::FETCH_ASSOC);

    if (!is_array($recipe)) {

        throw new RuntimeException(
            'Published recipe ownership verification failed.'
        );
    }

    $temporaryRecipes[] = $recipeId;

    check(
        'Publishing response indicates success',
        ($result['published'] ?? null) === true
    );

    check(
        'Publishing action is published',
        ($result['action'] ?? null) === 'published'
    );

    check(
        'Publishing response submission ID correct',
        (int) ($result['submission_id'] ?? 0)
            === $submissionId
    );

    check(
        'Publishing response status Approved',
        ($result['status'] ?? null) === 'Approved'
    );

    check(
        'Published recipe exists',
        is_array($recipe)
    );

    check(
        'Recipe title preserved',
        $recipe['title'] === $title
    );

    check(
        'Recipe contributor preserved',
        (int) $recipe['created_by']
            === $contributorId
    );

    check(
        'Recipe description preserved',
        $recipe['description']
            === 'Temporary publishing test recipe.'
    );

    check(
        'Recipe instructions preserved',
        $recipe['instructions']
            === 'Combine ingredients and cook until ready.'
    );

    check(
        'Preparation time preserved',
        (int) $recipe['prep_time'] === 10
    );

    check(
        'Cooking time preserved',
        (int) $recipe['cooking_time'] === 20
    );

    check(
        'Servings preserved',
        (int) $recipe['servings'] === 4
    );

    check(
        'Difficulty preserved',
        $recipe['difficulty'] === 'Easy'
    );

    check(
        'Region preserved',
        $recipe['region'] === 'Kerala'
    );

    check(
        'Category preserved',
        $recipe['category'] === 'Main Course'
    );

    check(
        'Dietary type preserved',
        $recipe['dietary_type'] === 'Vegan'
    );

    /*
    |--------------------------------------------------------------------------
    | Verify recipe ingredient relationships
    |--------------------------------------------------------------------------
    */

    $statement = $pdo->prepare(
        'SELECT
            ri.ingredient_id,
            ri.quantity,
            ri.unit,
            i.name
         FROM recipe_ingredients ri
         INNER JOIN ingredients i
            ON i.id = ri.ingredient_id
         WHERE ri.recipe_id = :recipe_id'
    );

    $statement->execute([
        'recipe_id' => $recipeId
    ]);

    $ingredients = $statement->fetchAll(
        PDO::FETCH_ASSOC
    );

    check(
        'Correct number of ingredient relationships',
        count($ingredients) === $ingredientCount
    );

    check(
        'No duplicate ingredient relationships',
        count(array_unique(
            array_column($ingredients, 'ingredient_id')
        )) === count($ingredients)
    );

    /*
    |--------------------------------------------------------------------------
    | Verify submission approval metadata
    |--------------------------------------------------------------------------
    */

    $submission = (new RecipeSubmission())
        ->getById($submissionId);

    check(
        'Original submission still exists',
        $submission !== null
    );

    check(
        'Submission status changed to Approved',
        ($submission['status'] ?? null)
            === 'Approved'
    );

    check(
        'Correct administrator recorded',
        (int) ($submission['reviewed_by'] ?? 0)
            === $adminId
    );

    check(
        'Review timestamp recorded',
        !empty($submission['reviewed_at'])
    );

    check(
        'Published recipe ID recorded',
        (int) ($submission['published_recipe_id'] ?? 0)
            === $recipeId
    );

    check(
        'Approved submission has no rejection reason',
        array_key_exists(
            'rejection_reason',
            $submission ?? []
        )
        && $submission['rejection_reason'] === null
    );

    return $recipeId;
}

ob_start();

try {

    Session::start();

    echo str_repeat('=', 65) . PHP_EOL;

    echo "TASTEORA AI\n";

    echo "ADMINISTRATOR RECIPE PUBLISHING TESTS\n";

    echo str_repeat('=', 65) . PHP_EOL;

    $pdo = getDatabaseConnection();

    $baseline = getTableCounts($pdo);

    /*
    |--------------------------------------------------------------------------
    | Database fixtures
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

    $existingRecipe = $pdo->query(
        'SELECT id, title
         FROM recipes
         ORDER BY id ASC
         LIMIT 1'
    )->fetch(PDO::FETCH_ASSOC);

    if (!is_array($existingRecipe)) {

        throw new RuntimeException(
            'An existing recipe is required.'
        );
    }

    $suffix = bin2hex(random_bytes(8));

    $titleA = 'Publishing Test Existing ' . $suffix;

    $titleB = 'Publishing Test New ' . $suffix;

    $newIngredientName =
        'Publishing Test Ingredient ' . $suffix;

    $ingredientStatement = $pdo->prepare(
        'SELECT id
         FROM ingredients
         WHERE name = :name'
    );

    $ingredientStatement->execute([
        'name' => $newIngredientName
    ]);

    if ($ingredientStatement->fetchColumn() !== false) {

        $newIngredientName = null;

        throw new RuntimeException(
            'Temporary ingredient name already exists.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Create temporary accounts
    |--------------------------------------------------------------------------
    */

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

    $idA = createSubmission(
        $contributorId,
        $titleA,
        $knownIngredients
    );

    $idB = createSubmission(
        $contributorId,
        $titleB,
        $mixedIngredients
    );

    $idC = createSubmission(
        $contributorId,
        $existingRecipe['title'],
        $knownIngredients
    );

    $model = new RecipeSubmission();

    foreach ([$idA, $idB, $idC] as $id) {

        check(
            "Submission {$id} is Pending",
            ($model->getById($id)['status'] ?? null)
                === 'Pending'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Guest security
    |--------------------------------------------------------------------------
    */

    echo "\nGUEST SECURITY TESTS\n";

    Session::logout();

    $before = getTableCounts($pdo);

    expectException(
        'Guest cannot publish recipes',
        static function () use ($idA): void {

            (new RecipePublishingService())
                ->publishSubmission($idA);
        },
        AuthenticationException::class
    );

    verifyUnchangedCounts(
        'Guest publishing denied',
        $before,
        getTableCounts($pdo)
    );

    /*
    |--------------------------------------------------------------------------
    | Contributor security
    |--------------------------------------------------------------------------
    */

    echo "\nCONTRIBUTOR SECURITY TESTS\n";

    loginAs($contributorId);

    $before = getTableCounts($pdo);

    expectException(
        'Contributor cannot approve own submission',
        static function () use ($idA): void {

            (new RecipePublishingService())
                ->publishSubmission($idA);
        },
        AuthorizationException::class
    );

    verifyUnchangedCounts(
        'Contributor publishing denied',
        $before,
        getTableCounts($pdo)
    );

    /*
    |--------------------------------------------------------------------------
    | Administrator authentication
    |--------------------------------------------------------------------------
    */

    loginAs($adminId);

    check(
        'Administrator role verified',
        AuthMiddleware::isAdmin()
    );

    check(
        'Approval permission granted',
        AuthMiddleware::hasPermission(
            'submission.approve'
        )
    );

    $service = new RecipePublishingService();

    /*
    |--------------------------------------------------------------------------
    | Scenario A: Publish with existing ingredients
    |--------------------------------------------------------------------------
    */

    echo "\nSCENARIO A - EXISTING INGREDIENTS\n";

    $before = getTableCounts($pdo);

    $resultA = $service->publishSubmission(
        $idA,
        false,
        false
    );

    $recipeA = verifyPublishedRecipe(
        $pdo,
        $resultA,
        $idA,
        $contributorId,
        $adminId,
        $titleA,
        2
    );

    $after = getTableCounts($pdo);

    check(
        'Exactly one recipe created',
        $after['recipes'] === $before['recipes'] + 1
    );

    check(
        'No unnecessary ingredients created',
        $after['ingredients'] === $before['ingredients']
    );

    check(
        'Exactly two ingredient links created',
        $after['recipe_ingredients']
            === $before['recipe_ingredients'] + 2
    );

    /*
    |--------------------------------------------------------------------------
    | Repeated approval protection
    |--------------------------------------------------------------------------
    */

    echo "\nREPEATED APPROVAL PROTECTION\n";

    $before = getTableCounts($pdo);

    $originalApproved = $model->getById($idA);

    expectException(
        'Repeated approval is blocked',
        static function () use ($service, $idA): void {

            $service->publishSubmission($idA);
        },
        RuntimeException::class
    );

    verifyUnchangedCounts(
        'Repeated approval',
        $before,
        getTableCounts($pdo)
    );

    check(
        'Approved submission remains unchanged',
        $model->getById($idA) === $originalApproved
    );

    /*
    |--------------------------------------------------------------------------
    | Scenario B: Block unauthorised new ingredients
    |--------------------------------------------------------------------------
    */

    echo "\nSCENARIO B - NEW INGREDIENT RESTRICTION\n";

    $before = getTableCounts($pdo);

    $originalPending = $model->getById($idB);

    expectException(
        'New ingredient publishing blocked by default',
        static function () use ($service, $idB): void {

            $service->publishSubmission(
                $idB,
                false,
                false
            );
        },
        RuntimeException::class
    );

    verifyUnchangedCounts(
        'Blocked new ingredient publishing',
        $before,
        getTableCounts($pdo)
    );

    check(
        'Failed publishing leaves submission unchanged',
        $model->getById($idB) === $originalPending
    );

    /*
    |--------------------------------------------------------------------------
    | Publish with explicit new ingredient permission
    |--------------------------------------------------------------------------
    */

    echo "\nNEW INGREDIENT PUBLISHING\n";

    $before = getTableCounts($pdo);

    $resultB = $service->publishSubmission(
        $idB,
        true,
        false
    );

    $recipeB = verifyPublishedRecipe(
        $pdo,
        $resultB,
        $idB,
        $contributorId,
        $adminId,
        $titleB,
        2
    );

    $ingredientStatement->execute([
        'name' => $newIngredientName
    ]);

    $newIngredientId = (int)
        $ingredientStatement->fetchColumn();

    check(
        'New ingredient created successfully',
        $newIngredientId > 0
    );

    if ($newIngredientId > 0) {

        $temporaryIngredients[] = $newIngredientId;
    }

    $after = getTableCounts($pdo);

    check(
        'Exactly one new ingredient created',
        $after['ingredients']
            === $before['ingredients'] + 1
    );

    check(
        'Exactly one new recipe created',
        $after['recipes']
            === $before['recipes'] + 1
    );

    check(
        'Exactly two ingredient links created',
        $after['recipe_ingredients']
            === $before['recipe_ingredients'] + 2
    );

    $statement = $pdo->prepare(
        'SELECT COUNT(*)
         FROM recipe_ingredients
         WHERE recipe_id = :recipe_id
         AND ingredient_id = :ingredient_id'
    );

    $statement->execute([
        'recipe_id' => $recipeB,
        'ingredient_id' => $newIngredientId
    ]);

    check(
        'New ingredient linked to published recipe',
        (int) $statement->fetchColumn() === 1
    );

    /*
    |--------------------------------------------------------------------------
    | Scenario C: Duplicate title restriction
    |--------------------------------------------------------------------------
    */

    echo "\nSCENARIO C - DUPLICATE TITLE RESTRICTION\n";

    $before = getTableCounts($pdo);

    $originalPending = $model->getById($idC);

    expectException(
        'Duplicate title blocked by default',
        static function () use ($service, $idC): void {

            $service->publishSubmission(
                $idC,
                false,
                false
            );
        },
        RuntimeException::class
    );

    verifyUnchangedCounts(
        'Blocked duplicate title publishing',
        $before,
        getTableCounts($pdo)
    );

    check(
        'Duplicate title failure leaves submission unchanged',
        $model->getById($idC) === $originalPending
    );

    /*
    |--------------------------------------------------------------------------
    | Explicit duplicate title permission
    |--------------------------------------------------------------------------
    */

    echo "\nEXPLICIT DUPLICATE TITLE PUBLISHING\n";

    $before = getTableCounts($pdo);

    $resultC = $service->publishSubmission(
        $idC,
        false,
        true
    );

    $recipeC = verifyPublishedRecipe(
        $pdo,
        $resultC,
        $idC,
        $contributorId,
        $adminId,
        $existingRecipe['title'],
        2
    );

    check(
        'New recipe ID differs from original recipe',
        $recipeC !== (int) $existingRecipe['id']
    );

    $after = getTableCounts($pdo);

    check(
        'Duplicate override creates exactly one recipe',
        $after['recipes'] === $before['recipes'] + 1
    );

    check(
        'Duplicate override creates no new ingredients',
        $after['ingredients'] === $before['ingredients']
    );

    /*
    |--------------------------------------------------------------------------
    | Verify original recipe remains available
    |--------------------------------------------------------------------------
    */

    $statement = $pdo->prepare(
        'SELECT title
         FROM recipes
         WHERE id = :id'
    );

    $statement->execute([
        'id' => $existingRecipe['id']
    ]);

    check(
        'Original recipe remains unchanged in title',
        $statement->fetchColumn()
            === $existingRecipe['title']
    );

    /*
    |--------------------------------------------------------------------------
    | Final publishing verification
    |--------------------------------------------------------------------------
    */

    echo "\nFINAL PUBLISHING VERIFICATION\n";

    foreach ([$idA, $idB, $idC] as $id) {

        $submission = $model->getById($id);

        check(
            "Submission {$id} is Approved",
            ($submission['status'] ?? null)
                === 'Approved'
        );

        check(
            "Submission {$id} has published recipe",
            (int) ($submission['published_recipe_id'] ?? 0)
                > 0
        );
    }

    check(
        'Three distinct published recipes created',
        count(array_unique([
            $recipeA,
            $recipeB,
            $recipeC
        ])) === 3
    );

    echo "\nACTUAL PUBLISHING RESPONSE\n";

    echo json_encode(
        $resultB,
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

        try {

            /*
             * Recover any recipes created by the
             * dedicated temporary contributor.
             */

            if ($contributorId !== null) {

                $statement = $pdo->prepare(
                    'SELECT id
                     FROM recipes
                     WHERE created_by = :user_id'
                );

                $statement->execute([
                    'user_id' => $contributorId
                ]);

                $temporaryRecipes = array_unique(
                    array_merge(
                        $temporaryRecipes,
                        array_map(
                            'intval',
                            $statement->fetchAll(
                                PDO::FETCH_COLUMN
                            )
                        )
                    )
                );
            }

            /*
             * Recover the uniquely named test
             * ingredient if publishing returned
             * an unexpected response.
             */

            if ($newIngredientName !== null) {

                $statement = $pdo->prepare(
                    'SELECT id
                     FROM ingredients
                     WHERE name = :name'
                );

                $statement->execute([
                    'name' => $newIngredientName
                ]);

                $id = $statement->fetchColumn();

                if ($id !== false) {

                    $temporaryIngredients[] = (int) $id;
                }
            }

        } catch (Throwable $exception) {

            check('Temporary record recovery', false);
        }

        /*
        |--------------------------------------------------------------------------
        | Delete submissions first
        |--------------------------------------------------------------------------
        */

        foreach (
            array_unique($temporarySubmissions)
            as $id
        ) {

            try {

                $statement = $pdo->prepare(
                    'DELETE FROM recipe_submissions
                     WHERE id = :id'
                );

                $statement->execute(['id' => $id]);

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
        | Delete temporary published recipes
        |--------------------------------------------------------------------------
        */

        foreach (
            array_unique($temporaryRecipes)
            as $id
        ) {

            try {

                $statement = $pdo->prepare(
                    'DELETE FROM recipes
                     WHERE id = :id
                     AND created_by = :user_id'
                );

                $statement->execute([
                    'id' => $id,
                    'user_id' => $contributorId
                ]);

                check(
                    "Temporary recipe {$id} removed",
                    $statement->rowCount() === 1
                );

            } catch (Throwable $exception) {

                check(
                    "Temporary recipe {$id} removed",
                    false
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Delete temporary ingredients only if unused
        |--------------------------------------------------------------------------
        */

        foreach (
            array_unique($temporaryIngredients)
            as $id
        ) {

            try {

                $statement = $pdo->prepare(
                    'DELETE FROM ingredients
                     WHERE id = :id
                     AND name = :name
                     AND NOT EXISTS (
                         SELECT 1
                         FROM recipe_ingredients
                         WHERE ingredient_id = :linked_id
                     )'
                );

                $statement->execute([
                    'id' => $id,
                    'name' => $newIngredientName,
                    'linked_id' => $id
                ]);

                check(
                    "Temporary ingredient {$id} removed",
                    $statement->rowCount() === 1
                );

            } catch (Throwable $exception) {

                check(
                    "Temporary ingredient {$id} removed",
                    false
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Delete temporary users
        |--------------------------------------------------------------------------
        */

        foreach (
            array_unique($temporaryUsers)
            as $id
        ) {

            try {

                $statement = $pdo->prepare(
                    'DELETE FROM users
                     WHERE id = :id'
                );

                $statement->execute(['id' => $id]);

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

echo "ADMINISTRATOR RECIPE PUBLISHING RESULTS\n";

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
