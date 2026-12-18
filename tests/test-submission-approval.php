<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../backend/services/RecipeApprovalService.php';

require_once __DIR__ .
    '/../backend/config/session.php';

$passed = 0;
$failed = 0;
$completed = false;
$messages = [];
$temporaryUsers = [];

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
    string $message
): void {

    try {

        $operation();

        checkTest(false, $message);

    } catch (Throwable $e) {

        checkTest(
            $e instanceof $exceptionClass,
            $message
        );
    }
}

function createTemporaryUser(
    PDO $pdo,
    string $name,
    string $role
): int {

    $email = 'approval-test-' .
        bin2hex(random_bytes(8)) .
        '@example.com';

    $password = password_hash(
        bin2hex(random_bytes(24)),
        PASSWORD_BCRYPT
    );

    $stmt = $pdo->prepare(
        "INSERT INTO users (
            name,
            email,
            password,
            role
        ) VALUES (?, ?, ?, ?)"
    );

    $stmt->execute([
        $name,
        $email,
        $password,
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

$pdo = null;
$originalCounts = null;

try {

    session_save_path(sys_get_temp_dir());

    Session::start();

    Session::logout();

    $pdo = getDatabaseConnection();

    $model = new RecipeSubmission();

    $service = new RecipeApprovalService();

    $originalCounts = getCounts($pdo);

    $messages[] =
        PHP_EOL . "===== TEST ENVIRONMENT =====";

    $adminId = createTemporaryUser(
        $pdo,
        'Approval Test Administrator',
        'admin'
    );

    $temporaryUsers[] = $adminId;

    $userId = createTemporaryUser(
        $pdo,
        'Approval Test Contributor',
        'user'
    );

    $temporaryUsers[] = $userId;

    checkTest(
        $adminId > 0,
        'Temporary administrator created'
    );

    checkTest(
        $userId > 0,
        'Temporary contributor created'
    );

    $newIngredientName =
        'Test Spice ' . bin2hex(random_bytes(8));

    $base = [
        'user_id' => $userId,

        'title' => 'Approval Test Kerala Recipe',

        'description' =>
            'Temporary approval test recipe.',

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
            ],
            [
                'name' => $newIngredientName,
                'quantity' => '1',
                'unit' => 'tsp'
            ]
        ],

        'instructions' =>
            'Mix ingredients and steam.',

        'prep_time' => 15,

        'cooking_time' => 25,

        'servings' => 4,

        'difficulty' => 'Easy',

        'region' => 'Kerala',

        'category' => 'Breakfast',

        'dietary_type' => 'Vegan',

        'image' => 'approval-test.jpg'
    ];

    $pendingId = $model->create($base);

    $approvedId = $model->create(
        array_replace($base, [
            'title' => 'Previously Approved Test'
        ])
    );

    $rejectedId = $model->create(
        array_replace($base, [
            'title' => 'Previously Rejected Test'
        ])
    );

    $duplicateId = $model->create(
        array_replace($base, [
            'title' => 'Kerala Puttu'
        ])
    );

    $stmt = $pdo->prepare(
        "UPDATE recipe_submissions
         SET status = 'Approved',
             reviewed_by = ?,
             reviewed_at = NOW()
         WHERE id = ?"
    );

    $stmt->execute([
        $adminId,
        $approvedId
    ]);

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
        'Additional details required.',
        $rejectedId
    ]);

    $before = $model->getById($pendingId);

    $messages[] =
        PHP_EOL . "===== ACCESS PROTECTION =====";

    expectException(
        fn() => $service->prepareApproval(
            $pendingId
        ),
        AuthenticationException::class,
        'Guest cannot prepare approval'
    );

    loginTestUser($pdo, $userId);

    expectException(
        fn() => $service->prepareApproval(
            $pendingId
        ),
        AuthorizationException::class,
        'Regular user cannot prepare approval'
    );

    loginTestUser($pdo, $adminId);

    checkTest(
        AuthMiddleware::isAdmin(),
        'Administrator authenticated'
    );

    checkTest(
        AuthMiddleware::hasPermission(
            'submission.approve'
        ),
        'Approval permission granted'
    );

    $messages[] =
        PHP_EOL . "===== APPROVAL PREPARATION =====";

    $result = $service->prepareApproval(
        $pendingId
    );

    checkTest(
        $result['submission_id'] === $pendingId,
        'Correct submission selected'
    );

    checkTest(
        $result['contributor_id'] === $userId,
        'Correct contributor identified'
    );

    checkTest(
        $result['reviewer_id'] === $adminId,
        'Reviewer obtained from session'
    );

    checkTest(
        $result['status'] === 'Pending',
        'Submission remains pending'
    );

    checkTest(
        $result['validation_passed'] === true,
        'Recipe validation successful'
    );

    checkTest(
        $result['published'] === false,
        'Recipe not published prematurely'
    );

    checkTest(
        $result['recipe']['title']
            === $base['title'],
        'Recipe title prepared correctly'
    );

    checkTest(
        $result['recipe']['instructions']
            === $base['instructions'],
        'Instructions preserved'
    );

    checkTest(
        $result['recipe']['prep_time'] === 15,
        'Preparation time preserved'
    );

    checkTest(
        $result['recipe']['cooking_time'] === 25,
        'Cooking time preserved'
    );

    checkTest(
        $result['recipe']['servings'] === 4,
        'Servings preserved'
    );

    checkTest(
        $result['recipe']['dietary_type']
            === 'Vegan',
        'Dietary classification preserved'
    );

    $messages[] =
        PHP_EOL . "===== INGREDIENT ANALYSIS =====";

    $analysis = $result['ingredients'];

    checkTest(
        $analysis['total_count'] === 3,
        'Total ingredient count correct'
    );

    checkTest(
        $analysis['existing_count'] === 2,
        'Existing ingredients identified'
    );

    checkTest(
        $analysis['new_count'] === 1,
        'New ingredient identified'
    );

    checkTest(
        $analysis['new_ingredients'][0]['name']
            === $newIngredientName,
        'New ingredient name preserved'
    );

    checkTest(
        $analysis['new_ingredients'][0]['quantity']
            === '1',
        'New ingredient quantity preserved'
    );

    foreach (
        $analysis['existing_ingredients']
        as $ingredient
    ) {

        checkTest(
            $ingredient['ingredient_id'] > 0,
            'Existing ingredient ID resolved'
        );
    }

    checkTest(
        $result['requires_manual_review'],
        'New ingredients trigger manual review'
    );

    $messages[] =
        PHP_EOL . "===== DUPLICATE RECIPE CHECK =====";

    $duplicate =
        $service->prepareApproval(
            $duplicateId
        );

    checkTest(
        count($duplicate['matching_recipes']) > 0,
        'Existing recipe title detected'
    );

    checkTest(
        $duplicate['requires_manual_review'],
        'Duplicate title triggers review'
    );

    checkTest(
        $duplicate['published'] === false,
        'Duplicate recipe not published'
    );

    $messages[] =
        PHP_EOL . "===== STATUS PROTECTION =====";

    expectException(
        fn() => $service->prepareApproval(
            $approvedId
        ),
        RuntimeException::class,
        'Previously approved submission rejected'
    );

    expectException(
        fn() => $service->prepareApproval(
            $rejectedId
        ),
        RuntimeException::class,
        'Previously rejected submission rejected'
    );

    $messages[] =
        PHP_EOL . "===== INVALID INPUTS =====";

    foreach ([
        0,
        -1,
        true,
        null,
        [],
        'invalid',
        '1 OR 1=1',
        2147483648
    ] as $index => $invalidId) {

        expectException(
            fn() => $service->prepareApproval(
                $invalidId
            ),
            InvalidArgumentException::class,
            'Invalid ID rejected: case ' .
                ($index + 1)
        );
    }

    $missingId = 2147483647;

    while (
        $missingId > 0 &&
        $model->submissionExists($missingId)
    ) {
        $missingId--;
    }

    if ($missingId < 1) {

        throw new RuntimeException(
            'No unused submission ID available.'
        );
    }

    expectException(
        fn() => $service->prepareApproval(
            $missingId
        ),
        RuntimeException::class,
        'Nonexistent submission rejected'
    );

    $messages[] =
        PHP_EOL . "===== REPEATED PREPARATION =====";

    $secondResult =
        $service->prepareApproval(
            (string) $pendingId
        );

    checkTest(
        $secondResult === $result,
        'Repeated preparation is consistent'
    );

    checkTest(
        $model->getById($pendingId) === $before,
        'Original submission remains unchanged'
    );

    $messages[] =
        PHP_EOL . "===== ROLE REVOCATION =====";

    $stmt = $pdo->prepare(
        "UPDATE users
         SET role = 'user'
         WHERE id = ?"
    );

    $stmt->execute([$adminId]);

    expectException(
        fn() => $service->prepareApproval(
            $pendingId
        ),
        AuthorizationException::class,
        'Demoted administrator loses approval access'
    );

    Session::logout();

    expectException(
        fn() => $service->prepareApproval(
            $pendingId
        ),
        AuthenticationException::class,
        'Logged-out administrator blocked'
    );

    $messages[] =
        PHP_EOL . "===== DATABASE INTEGRITY =====";

    $currentCounts = getCounts($pdo);

    foreach ([
        'recipes',
        'ingredients',
        'recipe_ingredients',
        'favourites',
        'ratings_reviews'
    ] as $table) {

        checkTest(
            $currentCounts[$table] ===
                $originalCounts[$table],
            "$table remains unchanged"
        );
    }

    checkTest(
        $currentCounts['recipe_submissions'] ===
            $originalCounts['recipe_submissions'] + 4,
        'No unexpected submissions created'
    );

    checkTest(
        $model->getById($pendingId)['reviewed_by']
            === null,
        'Reviewer not recorded prematurely'
    );

    checkTest(
        $model->getById($pendingId)['reviewed_at']
            === null,
        'Review timestamp not recorded prematurely'
    );

    checkTest(
        $model->getById($pendingId)['published_recipe_id']
            === null,
        'No published recipe linked prematurely'
    );

    $messages[] =
        PHP_EOL . "Example approval preparation:";

    $messages[] = json_encode(
        $result,
        JSON_PRETTY_PRINT |
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES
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

    } catch (Throwable $e) {

        $failed++;

        $messages[] =
            '[SESSION CLEANUP ERROR] ' .
            $e->getMessage();
    }

    if ($pdo instanceof PDO) {

        foreach (
            array_reverse($temporaryUsers)
            as $temporaryUserId
        ) {

            try {

                $stmt = $pdo->prepare(
                    "DELETE FROM users WHERE id = ?"
                );

                $stmt->execute([
                    $temporaryUserId
                ]);

                checkTest(
                    $stmt->rowCount() === 1,
                    'Temporary user removed'
                );

                $stmt = $pdo->prepare(
                    "SELECT COUNT(*)
                     FROM recipe_submissions
                     WHERE user_id = ?"
                );

                $stmt->execute([
                    $temporaryUserId
                ]);

                checkTest(
                    (int) $stmt->fetchColumn() === 0,
                    'Temporary submissions removed'
                );

            } catch (Throwable $e) {

                $failed++;

                $messages[] =
                    '[CLEANUP ERROR] ' .
                    $e->getMessage();
            }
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
}

echo "==========================================" . PHP_EOL;
echo " TASTEORA AI RECIPE APPROVAL TEST" . PHP_EOL;
echo "==========================================" . PHP_EOL;

foreach ($messages as $message) {

    echo $message . PHP_EOL;
}

echo PHP_EOL;
echo "==========================================" . PHP_EOL;
echo "              TEST SUMMARY" . PHP_EOL;
echo "==========================================" . PHP_EOL;

echo "Total tests: " .
    ($passed + $failed) .
    PHP_EOL;

echo "Passed: $passed" . PHP_EOL;

echo "Failed: $failed" . PHP_EOL;

$success =
    $completed &&
    $failed === 0 &&
    $passed > 0;

if ($success) {

    echo PHP_EOL;

    echo "ALL RECIPE APPROVAL TESTS PASSED!" .
        PHP_EOL;

    exit(0);
}

echo "RECIPE APPROVAL TESTS FAILED." .
    PHP_EOL;

exit(1);
