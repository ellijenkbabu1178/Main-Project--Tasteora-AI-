<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../backend/services/RecipePublishingService.php';

require_once __DIR__ .
    '/../backend/models/RecipeSubmission.php';

require_once __DIR__ .
    '/../backend/config/session.php';

$passed = 0;
$failed = 0;
$completed = false;
$messages = [];

$temporaryUsers = [];
$temporaryTitles = [];
$temporaryIngredients = [];

$pdo = null;
$originalCounts = null;

function checkTest(
    bool $condition,
    string $message
): void {

    global $passed, $failed, $messages;

    if ($condition) {

        $passed++;
        $messages[] = "[PASS] $message";

    } else {

        $failed++;
        $messages[] = "[FAIL] $message";
    }
}

function expectException(
    callable $operation,
    string $exceptionClass,
    string $message,
    ?string $expectedMessage = null
): void {

    try {

        $operation();

        checkTest(false, $message);

    } catch (Throwable $e) {

        $correctType =
            $e instanceof $exceptionClass;

        $correctMessage =
            $expectedMessage === null ||
            str_contains(
                $e->getMessage(),
                $expectedMessage
            );

        checkTest(
            $correctType && $correctMessage,
            $message
        );

        if (!$correctType || !$correctMessage) {

            global $messages;

            $messages[] =
                'Unexpected exception: ' .
                $e->getMessage();
        }
    }
}

function createTemporaryUser(
    PDO $pdo,
    string $name,
    string $role
): int {

    $stmt = $pdo->prepare(
        "INSERT INTO users (
            name, email, password, role
         ) VALUES (?, ?, ?, ?)"
    );

    $stmt->execute([
        $name,

        'publish-test-' .
            bin2hex(random_bytes(8)) .
            '@example.com',

        password_hash(
            bin2hex(random_bytes(24)),
            PASSWORD_BCRYPT
        ),

        $role
    ]);

    return (int) $pdo->lastInsertId();
}

function loginTestUser(
    PDO $pdo,
    int $userId
): void {

    Session::logout();

    $stmt = $pdo->prepare(
        "SELECT id, name, email, role, created_at
         FROM users
         WHERE id = ?"
    );

    $stmt->execute([$userId]);

    $user = $stmt->fetch();

    if ($user === false) {

        throw new RuntimeException(
            'Test user not found.'
        );
    }

    Session::login($user);
}

function getCounts(PDO $pdo): array
{
    $counts = [];

    foreach ([
        'users',
        'recipes',
        'ingredients',
        'recipe_ingredients',
        'recipe_submissions',
        'favourites',
        'ratings_reviews'
    ] as $table) {

        $counts[$table] = (int) $pdo
            ->query(
                "SELECT COUNT(*) FROM `$table`"
            )
            ->fetchColumn();
    }

    return $counts;
}

try {

    session_save_path(sys_get_temp_dir());

    Session::start();
    Session::logout();

    $pdo = getDatabaseConnection();

    $model = new RecipeSubmission();

    $service = new RecipePublishingService();

    $originalCounts = getCounts($pdo);

    $suffix = bin2hex(random_bytes(8));

    $adminId = createTemporaryUser(
        $pdo,
        'Publishing Test Admin',
        'admin'
    );

    $temporaryUsers[] = $adminId;

    $userId = createTemporaryUser(
        $pdo,
        'Publishing Test Contributor',
        'user'
    );

    $temporaryUsers[] = $userId;

    $newIngredient = "Test Spice $suffix";

    $temporaryIngredients[] = $newIngredient;

    $rollbackIngredient =
        "Rollback Spice $suffix";

    $temporaryIngredients[] =
        $rollbackIngredient;

    $base = [
        'user_id' => $userId,

        'title' => "Publishing Test $suffix",

        'description' =>
            'Temporary recipe for publishing tests.',

        'ingredients' => [
            [
                'name' => 'Coconut',
                'quantity' => '1',
                'unit' => 'cup'
            ],
            [
                'name' => 'Rice Flour',
                'quantity' => '2',
                'unit' => 'cups'
            ]
        ],

        'instructions' => 'Mix and steam.',
        'prep_time' => 10,
        'cooking_time' => 20,
        'servings' => 4,
        'difficulty' => 'Easy',
        'region' => 'Kerala',
        'category' => 'Breakfast',
        'dietary_type' => 'Vegan'
    ];

    $temporaryTitles[] = $base['title'];

    $pendingId = $model->create($base);

    $before = $model->getById($pendingId);

    // ACCESS PROTECTION

    $messages[] =
        PHP_EOL . "===== ACCESS PROTECTION =====";

    expectException(
        fn() => $service->publishSubmission(
            $pendingId
        ),
        AuthenticationException::class,
        'Guest cannot publish recipes'
    );

    loginTestUser($pdo, $userId);

    expectException(
        fn() => $service->publishSubmission(
            $pendingId
        ),
        AuthorizationException::class,
        'Regular user cannot publish recipes'
    );

    checkTest(
        $model->getById($pendingId) === $before,
        'Unauthorised requests change nothing'
    );

    loginTestUser($pdo, $adminId);

    checkTest(
        AuthMiddleware::isAdmin(),
        'Administrator authenticated'
    );

    // SUCCESSFUL PUBLISHING

    $messages[] =
        PHP_EOL . "===== SUCCESSFUL PUBLISHING =====";

    $result = $service->publishSubmission(
        $pendingId
    );

    $recipeId = $result['recipe_id'];

    checkTest(
        $recipeId > 0,
        'Public recipe created'
    );

    checkTest(
        $result['status'] === 'Approved',
        'Approved status returned'
    );

    checkTest(
        $result['published'] === true,
        'Publishing confirmed'
    );

    checkTest(
        $result['reviewer_id'] === $adminId,
        'Reviewer identity correct'
    );

    checkTest(
        $result['contributor_id'] === $userId,
        'Contributor identity correct'
    );

    checkTest(
        $result['total_ingredients'] === 2,
        'Ingredient count correct'
    );

    checkTest(
        $result['existing_ingredients'] === 2,
        'Existing ingredients reused'
    );

    checkTest(
        $result['new_ingredients'] === 0,
        'No unnecessary ingredients created'
    );

    // VERIFY SUBMISSION

    $submission = $model->getById($pendingId);

    checkTest(
        $submission['status'] === 'Approved',
        'Approved status stored'
    );

    checkTest(
        $submission['published_recipe_id'] ===
            $recipeId,
        'Published recipe linked'
    );

    checkTest(
        $submission['reviewed_by'] === $adminId,
        'Reviewer stored'
    );

    checkTest(
        $submission['reviewed_at'] !== null,
        'Review timestamp stored'
    );

    checkTest(
        $submission['rejection_reason'] === null,
        'No rejection reason recorded'
    );

    // VERIFY PUBLIC RECIPE

    $stmt = $pdo->prepare(
        "SELECT *
         FROM recipes
         WHERE id = ?"
    );

    $stmt->execute([$recipeId]);

    $recipe = $stmt->fetch();

    checkTest(
        $recipe !== false,
        'Published recipe exists'
    );

    checkTest(
        (int) $recipe['created_by'] === $userId,
        'Recipe attributed to contributor'
    );

    foreach ([
        'title',
        'description',
        'instructions',
        'difficulty',
        'region',
        'category',
        'dietary_type'
    ] as $field) {

        checkTest(
            $recipe[$field] === $base[$field],
            "Published $field preserved"
        );
    }

    foreach ([
        'prep_time',
        'cooking_time',
        'servings'
    ] as $field) {

        checkTest(
            (int) $recipe[$field] === $base[$field],
            "Published $field preserved"
        );
    }

    // VERIFY INGREDIENT RELATIONSHIPS

    $stmt = $pdo->prepare(
        "SELECT i.name, ri.quantity, ri.unit
         FROM recipe_ingredients ri
         JOIN ingredients i
             ON i.id = ri.ingredient_id
         WHERE ri.recipe_id = ?
         ORDER BY i.name"
    );

    $stmt->execute([$recipeId]);

    $links = $stmt->fetchAll();

    checkTest(
        count($links) === 2,
        'Two ingredient relationships created'
    );

    checkTest(
        $links === $base['ingredients'],
        'Ingredient quantities and units preserved'
    );

    // REPEATED PUBLISHING PROTECTION

    $messages[] =
        PHP_EOL . "===== REPEATED PUBLISHING =====";

    $beforeRepeat = getCounts($pdo);

    expectException(
        fn() => $service->publishSubmission(
            $pendingId
        ),
        RuntimeException::class,
        'Repeated publishing blocked',
        'Only pending submissions'
    );

    checkTest(
        getCounts($pdo) === $beforeRepeat,
        'Repeated publishing creates no records'
    );

    // NEW INGREDIENT APPROVAL

    $messages[] =
        PHP_EOL . "===== NEW INGREDIENT APPROVAL =====";

    $newData = array_replace($base, [
        'title' => "New Ingredient Recipe $suffix"
    ]);

    $temporaryTitles[] = $newData['title'];

    $newData['ingredients'][] = [
        'name' => $newIngredient,
        'quantity' => '1',
        'unit' => 'tsp'
    ];

    $newId = $model->create($newData);

    $beforeFailure = getCounts($pdo);

    $beforeSubmission = $model->getById($newId);

    expectException(
        fn() => $service->publishSubmission(
            $newId
        ),
        RuntimeException::class,
        'Unapproved new ingredient blocked',
        'New ingredient requires approval'
    );

    checkTest(
        getCounts($pdo) === $beforeFailure,
        'Failed publishing fully rolled back'
    );

    checkTest(
        $model->getById($newId) ===
            $beforeSubmission,
        'Failed submission remains unchanged'
    );

    $newResult = $service->publishSubmission(
        $newId,
        true
    );

    checkTest(
        $newResult['new_ingredients'] === 1,
        'Approved new ingredient created'
    );

    checkTest(
        $newResult['existing_ingredients'] === 2,
        'Existing ingredients reused'
    );

    checkTest(
        $newResult['total_ingredients'] === 3,
        'All three ingredients linked'
    );

    // DUPLICATE TITLE PROTECTION

    $messages[] =
        PHP_EOL . "===== DUPLICATE TITLE =====";

    $duplicateId = $model->create($base);

    $beforeDuplicate = getCounts($pdo);

    expectException(
        fn() => $service->publishSubmission(
            $duplicateId
        ),
        RuntimeException::class,
        'Duplicate title blocked',
        'already exists'
    );

    checkTest(
        getCounts($pdo) === $beforeDuplicate,
        'Duplicate title creates no records'
    );

    checkTest(
        $model->isPending($duplicateId),
        'Duplicate submission remains pending'
    );

    $duplicateResult =
        $service->publishSubmission(
            $duplicateId,
            false,
            true
        );

    checkTest(
        $duplicateResult['published'],
        'Explicitly permitted variation published'
    );

    checkTest(
        $duplicateResult['recipe_id'] !== $recipeId,
        'Variation receives separate recipe ID'
    );

    // TRANSACTION ROLLBACK AFTER NEW INSERTS

    $messages[] =
        PHP_EOL . "===== TRANSACTION ROLLBACK =====";

    $rollbackData = array_replace($base, [
        'title' => "Rollback Recipe $suffix",

        'ingredients' => [
            [
                'name' => $rollbackIngredient,
                'quantity' => '1',
                'unit' => 'tsp'
            ],
            [
                'name' => 'Coconut',
                'quantity' => '1',
                'unit' => 'cup'
            ],
            [
                'name' => 'Cocónut',
                'quantity' => '2',
                'unit' => 'cups'
            ]
        ]
    ]);

    $temporaryTitles[] = $rollbackData['title'];

    $rollbackId = $model->create(
        $rollbackData
    );

    $rollbackBefore = getCounts($pdo);

    $rollbackSubmission =
        $model->getById($rollbackId);

    expectException(
        fn() => $service->publishSubmission(
            $rollbackId,
            true
        ),
        RuntimeException::class,
        'Duplicate resolved ingredient detected',
        'Duplicate resolved ingredient'
    );

    checkTest(
        getCounts($pdo) === $rollbackBefore,
        'All recipe and ingredient inserts rolled back'
    );

    checkTest(
        $model->getById($rollbackId) ===
            $rollbackSubmission,
        'Original submission preserved after rollback'
    );

    $stmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM ingredients
         WHERE name = ?"
    );

    $stmt->execute([$rollbackIngredient]);

    checkTest(
        (int) $stmt->fetchColumn() === 0,
        'Newly created ingredient rolled back'
    );

    $stmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM recipes
         WHERE title = ?"
    );

    $stmt->execute([$rollbackData['title']]);

    checkTest(
        (int) $stmt->fetchColumn() === 0,
        'Partially inserted recipe rolled back'
    );

    // REJECTED SUBMISSION PROTECTION

    $messages[] =
        PHP_EOL . "===== REJECTED SUBMISSION =====";

    $rejectedData = array_replace($base, [
        'title' => "Rejected Recipe $suffix"
    ]);

    $temporaryTitles[] = $rejectedData['title'];

    $rejectedId = $model->create(
        $rejectedData
    );

    $stmt = $pdo->prepare(
        "UPDATE recipe_submissions
         SET status = 'Rejected',
             reviewed_by = ?,
             reviewed_at = NOW(),
             rejection_reason = ?
         WHERE id = ?"
    );

    $stmt->execute([
        $adminId,
        'Temporary rejection test.',
        $rejectedId
    ]);

    expectException(
        fn() => $service->publishSubmission(
            $rejectedId
        ),
        RuntimeException::class,
        'Rejected submission cannot be published',
        'Only pending submissions'
    );

    // INVALID INPUTS

    $messages[] =
        PHP_EOL . "===== INVALID INPUTS =====";

    foreach ([
        0,
        -1,
        null,
        true,
        [],
        'invalid',
        '1 OR 1=1',
        2147483648
    ] as $index => $invalidId) {

        expectException(
            fn() => $service->publishSubmission(
                $invalidId
            ),
            InvalidArgumentException::class,
            'Invalid ID rejected: case ' .
                ($index + 1)
        );
    }

    // ROLE REVOCATION

    $messages[] =
        PHP_EOL . "===== ROLE REVOCATION =====";

    $stmt = $pdo->prepare(
        "UPDATE users
         SET role = 'user'
         WHERE id = ?"
    );

    $stmt->execute([$adminId]);

    expectException(
        fn() => $service->publishSubmission(
            $rollbackId,
            true
        ),
        AuthorizationException::class,
        'Demoted administrator cannot publish'
    );

    Session::logout();

    expectException(
        fn() => $service->publishSubmission(
            $rollbackId
        ),
        AuthenticationException::class,
        'Logged-out administrator cannot publish'
    );

    $messages[] =
        PHP_EOL . "Example publishing result:";

    $messages[] = json_encode(
        $result,
        JSON_PRETTY_PRINT |
        JSON_UNESCAPED_UNICODE
    );

    $completed = true;

} catch (Throwable $e) {

    $failed++;

    $messages[] =
        '[ERROR] ' . $e->getMessage();

} finally {

    $messages[] =
        PHP_EOL . "===== AUTOMATIC CLEANUP =====";

    try {

        Session::logout();

        if ($pdo instanceof PDO) {

            // Remove only recipes belonging
            // to the temporary test users.

            foreach ($temporaryUsers as $userId) {

                $stmt = $pdo->prepare(
                    "DELETE FROM recipes
                     WHERE created_by = ?"
                );

                $stmt->execute([$userId]);
            }

            // Remove temporary submissions
            // through user deletion.

            foreach ($temporaryUsers as $userId) {

                $stmt = $pdo->prepare(
                    "DELETE FROM users
                     WHERE id = ?"
                );

                $stmt->execute([$userId]);

                checkTest(
                    $stmt->rowCount() === 1,
                    'Temporary user removed'
                );
            }

            // Remove unused temporary ingredients.

            foreach (
                $temporaryIngredients as $name
            ) {

                $stmt = $pdo->prepare(
                    "DELETE FROM ingredients
                     WHERE name = ?
                     AND NOT EXISTS (
                         SELECT 1
                         FROM recipe_ingredients ri
                         WHERE ri.ingredient_id =
                             ingredients.id
                     )"
                );

                $stmt->execute([$name]);
            }

            if ($originalCounts !== null) {

                $finalCounts = getCounts($pdo);

                foreach (
                    $originalCounts as $table => $count
                ) {

                    checkTest(
                        $finalCounts[$table] === $count,
                        "Original $table count preserved"
                    );
                }
            }
        }

    } catch (Throwable $e) {

        $failed++;

        $messages[] =
            '[CLEANUP ERROR] ' .
            $e->getMessage();
    }
}

echo "==========================================" . PHP_EOL;
echo " TASTEORA AI RECIPE PUBLISHING TEST" . PHP_EOL;
echo "==========================================" . PHP_EOL;

foreach ($messages as $message) {

    echo $message . PHP_EOL;
}

echo PHP_EOL;
echo "==========================================" . PHP_EOL;
echo "              TEST SUMMARY" . PHP_EOL;
echo "==========================================" . PHP_EOL;

echo "Total tests: " .
    ($passed + $failed) . PHP_EOL;

echo "Passed: $passed" . PHP_EOL;

echo "Failed: $failed" . PHP_EOL;

$success =
    $completed &&
    $failed === 0 &&
    $passed > 0;

if ($success) {

    echo PHP_EOL;

    echo "ALL RECIPE PUBLISHING TESTS PASSED!" .
        PHP_EOL;

    exit(0);
}

echo "RECIPE PUBLISHING TESTS FAILED." .
    PHP_EOL;

exit(1);
