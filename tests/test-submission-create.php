<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../backend/models/RecipeSubmission.php';

$passed = 0;
$failed = 0;
$temporaryUsers = [];

function checkTest(
    bool $condition,
    string $message
): void {

    global $passed, $failed;

    if ($condition) {
        $passed++;
        echo "[PASS] $message" . PHP_EOL;
    } else {
        $failed++;
        echo "[FAIL] $message" . PHP_EOL;
    }
}

function expectRejected(
    callable $operation,
    string $message
): void {

    try {

        $operation();

        checkTest(false, $message);

    } catch (InvalidArgumentException $e) {

        checkTest(true, $message);
    }
}

function createTemporaryUser(PDO $pdo): int
{
    $email = 'submission-test-' .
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
         ) VALUES (
            :name,
            :email,
            :password,
            'user'
         )"
    );

    $stmt->execute([
        'name' => 'Submission Test User',
        'email' => $email,
        'password' => $password
    ]);

    return (int) $pdo->lastInsertId();
}

function getDatabaseCounts(PDO $pdo): array
{
    $counts = [];

    foreach ([
        'users',
        'recipes',
        'ingredients',
        'recipe_ingredients',
        'recipe_submissions'
    ] as $table) {

        $counts[$table] = (int) $pdo
            ->query("SELECT COUNT(*) FROM `$table`")
            ->fetchColumn();
    }

    return $counts;
}

echo "==========================================" . PHP_EOL;
echo " TASTEORA AI SUBMISSION CREATION TEST" . PHP_EOL;
echo "==========================================" . PHP_EOL;

$pdo = null;
$originalCounts = null;

try {

    $pdo = getDatabaseConnection();

    $model = new RecipeSubmission();

    $originalCounts = getDatabaseCounts($pdo);

    $originalPending =
        $model->countByStatus('Pending');

    $user1 = createTemporaryUser($pdo);
    $temporaryUsers[] = $user1;

    $user2 = createTemporaryUser($pdo);
    $temporaryUsers[] = $user2;

    echo PHP_EOL . "===== TEST ENVIRONMENT =====" . PHP_EOL;

    checkTest(
        $user1 > 0 && $user2 > 0 && $user1 !== $user2,
        'Two temporary users created'
    );

    checkTest(
        $model->userExists($user1),
        'First contributor exists'
    );

    checkTest(
        $model->userExists($user2),
        'Second contributor exists'
    );

    checkTest(
        $model->countByUser($user1) === 0,
        'First contributor has no submissions'
    );

    $valid = [
        'user_id' => $user1,
        'title' => 'Kerala Kadala Curry',
        'description' =>
            'Traditional black chickpea curry.',
        'ingredients' => [
            [
                'name' => 'Black Chickpeas',
                'quantity' => '2',
                'unit' => 'cups'
            ],
            [
                'name' => 'Coconut',
                'quantity' => '1/2',
                'unit' => 'cup'
            ],
            [
                'name' => 'Onion',
                'quantity' => '2',
                'unit' => null
            ]
        ],
        'instructions' =>
            "1. Soak chickpeas.\n" .
            "2. Cook until tender.\n" .
            "3. Prepare coconut masala.",
        'prep_time' => 15,
        'cooking_time' => 40,
        'servings' => 4,
        'difficulty' => 'Medium',
        'region' => 'Kerala',
        'category' => 'Side Dish',
        'dietary_type' => 'Vegan',
        'image' => 'kadala-curry.jpg'
    ];

    echo PHP_EOL . "===== COMPLETE SUBMISSION =====" . PHP_EOL;

    $submissionId = $model->create($valid);

    $record = $model->getById($submissionId);

    checkTest(
        $submissionId > 0,
        'Submission ID generated'
    );

    checkTest(
        $record !== null,
        'Submission retrieved successfully'
    );

    if ($record === null) {
        throw new RuntimeException(
            'Created submission could not be retrieved.'
        );
    }

    checkTest(
        $record['user_id'] === $user1,
        'Correct contributor stored'
    );

    checkTest(
        $record['title'] === $valid['title'],
        'Correct title stored'
    );

    checkTest(
        $record['description'] === $valid['description'],
        'Description preserved'
    );

    checkTest(
        $record['ingredients'] === $valid['ingredients'],
        'Structured ingredients preserved'
    );

    checkTest(
        $record['instructions'] === $valid['instructions'],
        'Cooking instructions preserved'
    );

    checkTest(
        $record['prep_time'] === 15,
        'Preparation time stored'
    );

    checkTest(
        $record['cooking_time'] === 40,
        'Cooking time stored'
    );

    checkTest(
        $record['servings'] === 4,
        'Servings stored'
    );

    checkTest(
        $record['difficulty'] === 'Medium',
        'Difficulty stored'
    );

    checkTest(
        $record['region'] === 'Kerala',
        'Region stored'
    );

    checkTest(
        $record['category'] === 'Side Dish',
        'Category stored'
    );

    checkTest(
        $record['dietary_type'] === 'Vegan',
        'Dietary type stored'
    );

    checkTest(
        $record['image'] === 'kadala-curry.jpg',
        'Image filename stored'
    );

    echo PHP_EOL . "===== MODERATION DEFAULTS =====" . PHP_EOL;

    checkTest(
        $record['status'] === 'Pending',
        'Initial status is Pending'
    );

    checkTest(
        $record['reviewed_by'] === null,
        'Reviewer initially NULL'
    );

    checkTest(
        $record['reviewed_at'] === null,
        'Review timestamp initially NULL'
    );

    checkTest(
        $record['rejection_reason'] === null,
        'Rejection reason initially NULL'
    );

    checkTest(
        $record['published_recipe_id'] === null,
        'Published recipe ID initially NULL'
    );

    checkTest(
        !empty($record['submitted_at']),
        'Submission timestamp generated'
    );

    checkTest(
        $model->isPending($submissionId),
        'Pending status correctly detected'
    );

    checkTest(
        $model->submissionExists($submissionId),
        'Submission existence confirmed'
    );

    echo PHP_EOL . "===== MINIMUM SUBMISSION =====" . PHP_EOL;

    $minimum = [
        'user_id' => $user1,
        'title' => 'Simple Puttu',
        'ingredients' => [
            [
                'name' => 'Rice Flour',
                'quantity' => '2',
                'unit' => 'cups'
            ]
        ],
        'instructions' => 'Prepare and steam.'
    ];

    $minimumId = $model->create($minimum);

    $minimumRecord = $model->getById($minimumId);

    checkTest(
        $minimumRecord !== null,
        'Minimum submission created'
    );

    checkTest(
        $minimumRecord['difficulty'] === 'Easy',
        'Default difficulty applied'
    );

    foreach ([
        'description',
        'prep_time',
        'cooking_time',
        'servings',
        'region',
        'category',
        'dietary_type',
        'image'
    ] as $field) {

        checkTest(
            array_key_exists($field, $minimumRecord) &&
            $minimumRecord[$field] === null,
            "Optional $field stored as NULL"
        );
    }

    echo PHP_EOL . "===== UNICODE AND NORMALISATION =====" . PHP_EOL;

    $malayalam = array_replace($minimum, [
        'user_id' => (string) $user2,
        'title' => '  കേരള പുട്ട്  ',
        'prep_time' => '15',
        'ingredients' => [
            [
                'name' => ' തേങ്ങ ',
                'quantity' => ' 1/2 ',
                'unit' => ' cup '
            ]
        ],
        'instructions' =>
            "തേങ്ങ ചേർത്ത് വേവിക്കുക.\r\n😊"
    ]);

    $malayalamId = $model->create($malayalam);

    $malayalamRecord = $model->getById($malayalamId);

    checkTest(
        $malayalamRecord !== null,
        'Malayalam submission created'
    );

    checkTest(
        $malayalamRecord['title'] === 'കേരള പുട്ട്',
        'Malayalam title normalised'
    );

    checkTest(
        $malayalamRecord['user_id'] === $user2,
        'String user ID converted'
    );

    checkTest(
        $malayalamRecord['prep_time'] === 15,
        'String preparation time converted'
    );

    checkTest(
        $malayalamRecord['ingredients'][0]['name'] === 'തേങ്ങ',
        'Malayalam ingredient preserved'
    );

    checkTest(
        $malayalamRecord['ingredients'][0]['quantity'] === '1/2',
        'Ingredient quantity normalised'
    );

    checkTest(
        $malayalamRecord['ingredients'][0]['unit'] === 'cup',
        'Ingredient unit normalised'
    );

    checkTest(
        $malayalamRecord['instructions'] ===
            "തേങ്ങ ചേർത്ത് വേവിക്കുക.\n😊",
        'Unicode and line endings preserved'
    );

    echo PHP_EOL . "===== OWNERSHIP LOOKUP =====" . PHP_EOL;

    checkTest(
        $model->getByIdAndUser(
            $submissionId,
            $user1
        ) !== null,
        'Owner-scoped lookup successful'
    );

    checkTest(
        $model->getByIdAndUser(
            $submissionId,
            $user2
        ) === null,
        'Other contributor excluded from owner-scoped lookup'
    );

    checkTest(
        $model->countByUser($user1) === 2,
        'First contributor has two submissions'
    );

    checkTest(
        $model->countByUser($user2) === 1,
        'Second contributor has one submission'
    );

    echo PHP_EOL . "===== INVALID SUBMISSIONS =====" . PHP_EOL;

    $invalidCases = [
        ['user_id', 0],
        ['user_id', -1],
        ['user_id', true],
        ['title', ''],
        ['title', str_repeat('A', 201)],
        ['ingredients', []],
        ['ingredients', 'Invalid ingredients'],
        ['instructions', ''],
        ['prep_time', -1],
        ['cooking_time', 1441],
        ['servings', 0],
        ['difficulty', 'Expert'],
        ['dietary_type', 'Unknown'],
        ['image', '../secret.php']
    ];

    foreach ($invalidCases as $index => $case) {

        [$field, $value] = $case;

        expectRejected(
            fn() => $model->create(
                array_replace(
                    $valid,
                    [$field => $value]
                )
            ),
            "Invalid $field rejected: case " .
                ($index + 1)
        );
    }

    $missingUser = 2147483647;

    while (
        $missingUser > 0 &&
        $model->userExists($missingUser)
    ) {
        $missingUser--;
    }

    if ($missingUser < 1) {
        throw new RuntimeException(
            'No unused user ID available.'
        );
    }

    expectRejected(
        fn() => $model->create(
            array_replace(
                $valid,
                ['user_id' => $missingUser]
            )
        ),
        'Nonexistent contributor rejected'
    );

    echo PHP_EOL . "===== PROTECTED FIELDS =====" . PHP_EOL;

    $protectedFields = [
        'id' => 999,
        'status' => 'Approved',
        'reviewed_by' => $user2,
        'reviewed_at' => '2026-12-18 10:00:00',
        'rejection_reason' => 'Unauthorised',
        'published_recipe_id' => 1,
        'submitted_at' => '2026-12-18 10:00:00',
        'role' => 'admin'
    ];

    foreach ($protectedFields as $field => $value) {

        expectRejected(
            fn() => $model->create(
                array_replace(
                    $valid,
                    [$field => $value]
                )
            ),
            "Protected field rejected: $field"
        );
    }

    echo PHP_EOL . "===== DATABASE VERIFICATION =====" . PHP_EOL;

    checkTest(
        $model->countAll() ===
            $originalCounts['recipe_submissions'] + 3,
        'Exactly three valid submissions created'
    );

    checkTest(
        $model->countByStatus('Pending') ===
            $originalPending + 3,
        'All new submissions are Pending'
    );

    $currentCounts = getDatabaseCounts($pdo);

    checkTest(
        $currentCounts['recipes'] ===
            $originalCounts['recipes'],
        'No recipe published before approval'
    );

    checkTest(
        $currentCounts['ingredients'] ===
            $originalCounts['ingredients'],
        'Ingredient database remains unchanged'
    );

    checkTest(
        $currentCounts['recipe_ingredients'] ===
            $originalCounts['recipe_ingredients'],
        'Recipe relationships remain unchanged'
    );

    $stmt = $pdo->prepare(
        "SELECT ingredients
         FROM recipe_submissions
         WHERE id = ?"
    );

    $stmt->execute([$submissionId]);

    $storedJson = $stmt->fetchColumn();

    checkTest(
        is_string($storedJson) &&
        json_validate($storedJson),
        'Ingredients stored as valid JSON'
    );

    echo PHP_EOL . "Example created submission:" . PHP_EOL;

    echo json_encode(
        $record,
        JSON_PRETTY_PRINT |
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES
    ) . PHP_EOL;

} catch (Throwable $e) {

    $failed++;

    echo '[ERROR] ' .
        $e->getMessage() .
        PHP_EOL;

} finally {

    echo PHP_EOL . "===== AUTOMATIC CLEANUP =====" . PHP_EOL;

    if ($pdo instanceof PDO) {

        foreach ($temporaryUsers as $userId) {

            try {

                $stmt = $pdo->prepare(
                    "DELETE FROM users WHERE id = ?"
                );

                $stmt->execute([$userId]);

                checkTest(
                    $stmt->rowCount() === 1,
                    'Temporary user removed'
                );

                $stmt = $pdo->prepare(
                    "SELECT COUNT(*)
                     FROM recipe_submissions
                     WHERE user_id = ?"
                );

                $stmt->execute([$userId]);

                checkTest(
                    (int) $stmt->fetchColumn() === 0,
                    'Temporary submissions removed'
                );

            } catch (Throwable $e) {

                $failed++;

                echo '[CLEANUP ERROR] ' .
                    $e->getMessage() .
                    PHP_EOL;
            }
        }

        if ($originalCounts !== null) {

            $finalCounts = getDatabaseCounts($pdo);

            foreach ($originalCounts as $table => $count) {

                checkTest(
                    $finalCounts[$table] === $count,
                    "Original $table count preserved"
                );
            }
        }
    }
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

$success = $failed === 0 && $passed === 87;

if ($success) {

    echo PHP_EOL;
    echo "ALL SUBMISSION CREATION TESTS PASSED!" . PHP_EOL;

    exit(0);
}

echo "SUBMISSION CREATION TESTS FAILED." . PHP_EOL;

exit(1);
