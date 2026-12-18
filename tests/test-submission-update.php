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

function createTemporaryUser(
    PDO $pdo,
    string $name
): int {

    $email = 'submission-update-' .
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
        ) VALUES (?, ?, ?, 'user')"
    );

    $stmt->execute([
        $name,
        $email,
        $password
    ]);

    return (int) $pdo->lastInsertId();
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

echo "==========================================" . PHP_EOL;
echo " TASTEORA AI SUBMISSION UPDATE TEST" . PHP_EOL;
echo "==========================================" . PHP_EOL;

$pdo = null;
$originalCounts = null;
$completed = false;

try {

    $pdo = getDatabaseConnection();

    $model = new RecipeSubmission();

    $originalCounts = getCounts($pdo);

    $user1 = createTemporaryUser(
        $pdo,
        'Update Test Owner'
    );

    $temporaryUsers[] = $user1;

    $user2 = createTemporaryUser(
        $pdo,
        'Update Test Other User'
    );

    $temporaryUsers[] = $user2;

    $base = [
        'user_id' => $user1,
        'title' => 'Original Kerala Puttu',
        'description' => 'Original description.',
        'ingredients' => [
            [
                'name' => 'Rice Flour',
                'quantity' => '2',
                'unit' => 'cups'
            ],
            [
                'name' => 'Coconut',
                'quantity' => '1/2',
                'unit' => 'cup'
            ]
        ],
        'instructions' => 'Mix and steam.',
        'prep_time' => 10,
        'cooking_time' => 20,
        'servings' => 2,
        'difficulty' => 'Easy',
        'region' => 'Kerala',
        'category' => 'Breakfast',
        'dietary_type' => 'Vegan',
        'image' => 'puttu.jpg'
    ];

    echo PHP_EOL . "===== TEST ENVIRONMENT =====" . PHP_EOL;

    $pendingId = $model->create($base);

    $approvedId = $model->create(
        array_replace($base, [
            'title' => 'Approved Test Recipe'
        ])
    );

    $rejectedId = $model->create(
        array_replace($base, [
            'title' => 'Rejected Test Recipe'
        ])
    );

    $otherId = $model->create(
        array_replace($base, [
            'user_id' => $user2,
            'title' => 'Other User Recipe'
        ])
    );

    // Simulate reviewed statuses for testing only.

    $stmt = $pdo->prepare(
        "UPDATE recipe_submissions
         SET status = 'Approved'
         WHERE id = ?"
    );

    $stmt->execute([$approvedId]);

    $stmt = $pdo->prepare(
        "UPDATE recipe_submissions
         SET status = 'Rejected',
             rejection_reason = ?
         WHERE id = ?"
    );

    $stmt->execute([
        'Additional information required.',
        $rejectedId
    ]);

    checkTest(
        $model->isPending($pendingId),
        'Pending test submission available'
    );

    checkTest(
        !$model->isPending($approvedId),
        'Approved test submission available'
    );

    checkTest(
        !$model->isPending($rejectedId),
        'Rejected test submission available'
    );

    checkTest(
        $model->countByUser($user1) === 3,
        'Owner has three submissions'
    );

    checkTest(
        $model->countByUser($user2) === 1,
        'Other user has one submission'
    );

    $original = $model->getById($pendingId);

    echo PHP_EOL . "===== PARTIAL UPDATE =====" . PHP_EOL;

    checkTest(
        $model->update(
            $pendingId,
            $user1,
            [
                'title' => 'Updated Kerala Puttu'
            ]
        ),
        'Title update successful'
    );

    $record = $model->getById($pendingId);

    checkTest(
        $record['title'] === 'Updated Kerala Puttu',
        'Updated title stored'
    );

    checkTest(
        $record['description'] ===
            $original['description'],
        'Unchanged description preserved'
    );

    checkTest(
        $record['ingredients'] ===
            $original['ingredients'],
        'Unchanged ingredients preserved'
    );

    checkTest(
        $record['instructions'] ===
            $original['instructions'],
        'Unchanged instructions preserved'
    );

    checkTest(
        $record['submitted_at'] ===
            $original['submitted_at'],
        'Original submission timestamp preserved'
    );

    echo PHP_EOL . "===== MULTIPLE FIELD UPDATE =====" . PHP_EOL;

    $changes = [
        'description' => 'Improved description.',
        'instructions' => 'Mix well and steam.',
        'prep_time' => 15,
        'cooking_time' => 25,
        'servings' => 4,
        'difficulty' => 'Medium',
        'region' => 'Malabar',
        'category' => 'Snack',
        'dietary_type' => 'Vegetarian',
        'image' => 'updated-puttu.webp'
    ];

    checkTest(
        $model->update(
            $pendingId,
            $user1,
            $changes
        ),
        'Multiple fields updated successfully'
    );

    $record = $model->getById($pendingId);

    foreach ($changes as $field => $value) {

        checkTest(
            $record[$field] === $value,
            "Updated $field stored correctly"
        );
    }

    $detail = $model->getDetailedSubmission(
        $pendingId,
        $user1
    );

    checkTest(
        $detail['total_time'] === 40,
        'Calculated total time updated'
    );

    echo PHP_EOL . "===== INGREDIENT UPDATE =====" . PHP_EOL;

    $ingredients = [
        [
            'name' => 'Rice Flour',
            'quantity' => '3',
            'unit' => 'cups'
        ],
        [
            'name' => 'Coconut',
            'quantity' => '1',
            'unit' => 'cup'
        ],
        [
            'name' => 'Water',
            'quantity' => 'As needed',
            'unit' => null
        ]
    ];

    checkTest(
        $model->update(
            $pendingId,
            $user1,
            ['ingredients' => $ingredients]
        ),
        'Ingredient list updated'
    );

    $record = $model->getById($pendingId);

    checkTest(
        $record['ingredients'] === $ingredients,
        'Updated ingredients preserved'
    );

    checkTest(
        count($record['ingredients']) === 3,
        'Updated ingredient count correct'
    );

    $stmt = $pdo->prepare(
        "SELECT ingredients
         FROM recipe_submissions
         WHERE id = ?"
    );

    $stmt->execute([$pendingId]);

    checkTest(
        json_validate($stmt->fetchColumn()),
        'Updated ingredient JSON is valid'
    );

    echo PHP_EOL . "===== UNICODE AND NORMALISATION =====" . PHP_EOL;

    checkTest(
        $model->update(
            (string) $pendingId,
            (string) $user1,
            [
                'title' => '  കേരള പുട്ട്  ',
                'prep_time' => '20',
                'instructions' =>
                    "തേങ്ങ ചേർത്ത് വേവിക്കുക.\r\n😊"
            ]
        ),
        'Unicode update accepted'
    );

    $record = $model->getById($pendingId);

    checkTest(
        $record['title'] === 'കേരള പുട്ട്',
        'Malayalam title normalised'
    );

    checkTest(
        $record['prep_time'] === 20,
        'Numeric string converted'
    );

    checkTest(
        $record['instructions'] ===
            "തേങ്ങ ചേർത്ത് വേവിക്കുക.\n😊",
        'Unicode and line endings preserved'
    );

    echo PHP_EOL . "===== NULL OPTIONAL FIELDS =====" . PHP_EOL;

    checkTest(
        $model->update(
            $pendingId,
            $user1,
            [
                'description' => '   ',
                'prep_time' => null,
                'image' => null
            ]
        ),
        'Optional fields cleared'
    );

    $record = $model->getById($pendingId);

    checkTest(
        $record['description'] === null,
        'Empty description converted to NULL'
    );

    checkTest(
        $record['prep_time'] === null,
        'Preparation time cleared'
    );

    checkTest(
        $record['image'] === null,
        'Image cleared'
    );

    checkTest(
        $model->getDetailedSubmission(
            $pendingId,
            $user1
        )['total_time'] === null,
        'Unknown total time returns NULL'
    );

    echo PHP_EOL . "===== IDENTICAL UPDATE =====" . PHP_EOL;

    $before = $model->getById($pendingId);

    checkTest(
        $model->update(
            $pendingId,
            $user1,
            ['title' => $before['title']]
        ),
        'Identical update succeeds'
    );

    checkTest(
        $model->getById($pendingId) === $before,
        'Identical update preserves record'
    );

    echo PHP_EOL . "===== OWNERSHIP PROTECTION =====" . PHP_EOL;

    checkTest(
        !$model->update(
            $pendingId,
            $user2,
            ['title' => 'Unauthorised change']
        ),
        'Other user cannot update owner submission'
    );

    checkTest(
        !$model->update(
            $otherId,
            $user1,
            ['title' => 'Unauthorised change']
        ),
        'Owner cannot update another user submission'
    );

    checkTest(
        $model->getById($pendingId) === $before,
        'Unauthorised update leaves record unchanged'
    );

    checkTest(
        $model->getById($otherId)['title']
            === 'Other User Recipe',
        'Other user record remains unchanged'
    );

    echo PHP_EOL . "===== MODERATION PROTECTION =====" . PHP_EOL;

    $approvedBefore =
        $model->getById($approvedId);

    $rejectedBefore =
        $model->getById($rejectedId);

    checkTest(
        !$model->update(
            $approvedId,
            $user1,
            ['title' => 'Changed Approved Recipe']
        ),
        'Approved submission cannot be edited'
    );

    checkTest(
        !$model->update(
            $rejectedId,
            $user1,
            ['title' => 'Changed Rejected Recipe']
        ),
        'Rejected submission cannot be edited'
    );

    checkTest(
        $model->getById($approvedId) ===
            $approvedBefore,
        'Approved submission preserved'
    );

    checkTest(
        $model->getById($rejectedId) ===
            $rejectedBefore,
        'Rejected submission preserved'
    );

    echo PHP_EOL . "===== INVALID CHANGES =====" . PHP_EOL;

    $invalidChanges = [
        [],
        ['title' => ''],
        ['title' => str_repeat('A', 201)],
        ['instructions' => ''],
        ['ingredients' => []],
        ['ingredients' => 'Coconut'],
        ['prep_time' => -1],
        ['cooking_time' => 1441],
        ['servings' => 0],
        ['difficulty' => 'Expert'],
        ['dietary_type' => 'Unknown'],
        ['image' => '../secret.php'],
        ['category' => str_repeat('A', 101)]
    ];

    foreach ($invalidChanges as $index => $invalid) {

        expectRejected(
            fn() => $model->update(
                $pendingId,
                $user1,
                $invalid
            ),
            'Invalid update rejected: case ' .
                ($index + 1)
        );
    }

    checkTest(
        $model->getById($pendingId) === $before,
        'Invalid updates leave record unchanged'
    );

    echo PHP_EOL . "===== PROTECTED FIELDS =====" . PHP_EOL;

    $protectedFields = [
        'id' => 999,
        'user_id' => $user2,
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
            fn() => $model->update(
                $pendingId,
                $user1,
                [$field => $value]
            ),
            "Protected field rejected: $field"
        );
    }

    checkTest(
        $model->getById($pendingId) === $before,
        'Protected fields remain unchanged'
    );

    echo PHP_EOL . "===== INVALID IDS =====" . PHP_EOL;

    expectRejected(
        fn() => $model->update(
            0,
            $user1,
            ['title' => 'Valid Title']
        ),
        'Zero submission ID rejected'
    );

    expectRejected(
        fn() => $model->update(
            $pendingId,
            -1,
            ['title' => 'Valid Title']
        ),
        'Negative user ID rejected'
    );

    expectRejected(
        fn() => $model->update(
            true,
            $user1,
            ['title' => 'Valid Title']
        ),
        'Boolean submission ID rejected'
    );

    $missingId = 2147483647;

    while (
        $missingId > 0 &&
        $model->submissionExists($missingId)
    ) {
        $missingId--;
    }

    if ($missingId < 1) {
        throw new RuntimeException(
            'No missing submission ID available.'
        );
    }

    checkTest(
        !$model->update(
            $missingId,
            $user1,
            ['title' => 'Valid Title']
        ),
        'Nonexistent submission returns false'
    );

    echo PHP_EOL . "===== DATABASE INTEGRITY =====" . PHP_EOL;

    $finalRecord = $model->getById($pendingId);

    checkTest(
        $finalRecord['status'] === 'Pending',
        'Pending status preserved'
    );

    checkTest(
        $finalRecord['user_id'] === $user1,
        'Original ownership preserved'
    );

    checkTest(
        $finalRecord['reviewed_by'] === null,
        'Reviewer remains NULL'
    );

    checkTest(
        $finalRecord['reviewed_at'] === null,
        'Review timestamp remains NULL'
    );

    checkTest(
        $finalRecord['published_recipe_id'] === null,
        'Published recipe ID remains NULL'
    );

    checkTest(
        $finalRecord['submitted_at'] ===
            $original['submitted_at'],
        'Original submission timestamp unchanged'
    );

    checkTest(
        $model->countAll() ===
            $originalCounts['recipe_submissions'] + 4,
        'No additional submissions created'
    );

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

    echo PHP_EOL . "Example updated submission:" . PHP_EOL;

    echo json_encode(
        $finalRecord,
        JSON_PRETTY_PRINT |
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES
    ) . PHP_EOL;

    $completed = true;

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

            $finalCounts = getCounts($pdo);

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

$success =
    $completed &&
    $failed === 0 &&
    $passed > 0;

if ($success) {

    echo PHP_EOL;
    echo "ALL SUBMISSION UPDATE TESTS PASSED!" . PHP_EOL;

    exit(0);
}

echo "SUBMISSION UPDATE TESTS FAILED." . PHP_EOL;

exit(1);
