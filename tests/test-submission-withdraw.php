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
$completed = false;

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

    $email = 'submission-withdraw-' .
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
echo " TASTEORA AI SUBMISSION WITHDRAWAL TEST" . PHP_EOL;
echo "==========================================" . PHP_EOL;

$pdo = null;
$originalCounts = null;

try {

    $pdo = getDatabaseConnection();

    $model = new RecipeSubmission();

    $originalCounts = getCounts($pdo);

    $originalPending =
        $model->countByStatus('Pending');

    $user1 = createTemporaryUser(
        $pdo,
        'Withdrawal Test Owner'
    );

    $temporaryUsers[] = $user1;

    $user2 = createTemporaryUser(
        $pdo,
        'Withdrawal Test Other User'
    );

    $temporaryUsers[] = $user2;

    $base = [
        'user_id' => $user1,
        'title' => 'Test Kerala Puttu',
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
        'servings' => 4,
        'difficulty' => 'Easy',
        'category' => 'Breakfast',
        'dietary_type' => 'Vegan'
    ];

    echo PHP_EOL . "===== TEST ENVIRONMENT =====" . PHP_EOL;

    $pendingId = $model->create($base);

    $secondPendingId = $model->create(
        array_replace($base, [
            'title' => 'Second Pending Recipe'
        ])
    );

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
        'More detailed instructions required.',
        $rejectedId
    ]);

    checkTest(
        $model->countByUser($user1) === 4,
        'Owner has four submissions'
    );

    checkTest(
        $model->countByUser($user2) === 1,
        'Other user has one submission'
    );

    checkTest(
        $model->isPending($pendingId),
        'Pending submission available'
    );

    checkTest(
        $model->getById($approvedId)['status']
            === 'Approved',
        'Approved submission available'
    );

    checkTest(
        $model->getById($rejectedId)['status']
            === 'Rejected',
        'Rejected submission available'
    );

    echo PHP_EOL . "===== SUCCESSFUL WITHDRAWAL =====" . PHP_EOL;

    checkTest(
        $model->withdraw($pendingId, $user1),
        'Owner successfully withdraws pending submission'
    );

    checkTest(
        !$model->submissionExists($pendingId),
        'Withdrawn submission no longer exists'
    );

    checkTest(
        $model->getById($pendingId) === null,
        'Withdrawn submission cannot be retrieved'
    );

    checkTest(
        $model->getByIdAndUser(
            $pendingId,
            $user1
        ) === null,
        'Owner lookup returns NULL'
    );

    checkTest(
        !$model->isPending($pendingId),
        'Withdrawn submission is no longer pending'
    );

    checkTest(
        $model->countByUser($user1) === 3,
        'Owner submission count reduced'
    );

    checkTest(
        $model->countByStatus('Pending')
            === $originalPending + 2,
        'Global pending count reduced correctly'
    );

    $summary = $model->getUserSummary($user1);

    checkTest(
        $summary['total_submissions'] === 3,
        'Dashboard total updated'
    );

    checkTest(
        $summary['pending'] === 1,
        'Dashboard pending count updated'
    );

    checkTest(
        $summary['approved'] === 1,
        'Dashboard approved count preserved'
    );

    checkTest(
        $summary['rejected'] === 1,
        'Dashboard rejected count preserved'
    );

    $history = $model->getSubmissionHistory($user1);

    checkTest(
        !in_array(
            $pendingId,
            array_column($history['records'], 'id'),
            true
        ),
        'Withdrawn submission excluded from history'
    );

    echo PHP_EOL . "===== REPEATED WITHDRAWAL =====" . PHP_EOL;

    checkTest(
        !$model->withdraw($pendingId, $user1),
        'Repeated withdrawal returns false'
    );

    checkTest(
        $model->countByUser($user1) === 3,
        'Repeated withdrawal changes no records'
    );

    echo PHP_EOL . "===== OWNERSHIP PROTECTION =====" . PHP_EOL;

    $ownerBefore =
        $model->getById($secondPendingId);

    $otherBefore =
        $model->getById($otherId);

    checkTest(
        !$model->withdraw(
            $secondPendingId,
            $user2
        ),
        'Other user cannot withdraw owner submission'
    );

    checkTest(
        !$model->withdraw(
            $otherId,
            $user1
        ),
        'Owner cannot withdraw another user submission'
    );

    checkTest(
        $model->getById($secondPendingId)
            === $ownerBefore,
        'Owner submission remains unchanged'
    );

    checkTest(
        $model->getById($otherId)
            === $otherBefore,
        'Other user submission remains unchanged'
    );

    echo PHP_EOL . "===== MODERATION PROTECTION =====" . PHP_EOL;

    $approvedBefore =
        $model->getById($approvedId);

    $rejectedBefore =
        $model->getById($rejectedId);

    checkTest(
        !$model->withdraw(
            $approvedId,
            $user1
        ),
        'Approved submission cannot be withdrawn'
    );

    checkTest(
        !$model->withdraw(
            $rejectedId,
            $user1
        ),
        'Rejected submission cannot be withdrawn'
    );

    checkTest(
        $model->getById($approvedId)
            === $approvedBefore,
        'Approved submission preserved'
    );

    checkTest(
        $model->getById($rejectedId)
            === $rejectedBefore,
        'Rejected submission preserved'
    );

    echo PHP_EOL . "===== INVALID INPUTS =====" . PHP_EOL;

    $invalidIds = [
        0,
        -1,
        true,
        false,
        null,
        [],
        1.5,
        '',
        'abc',
        '1 OR 1=1',
        2147483648
    ];

    foreach ($invalidIds as $index => $invalidId) {

        expectRejected(
            fn() => $model->withdraw(
                $invalidId,
                $user1
            ),
            'Invalid submission ID rejected: case ' .
                ($index + 1)
        );

        expectRejected(
            fn() => $model->withdraw(
                $secondPendingId,
                $invalidId
            ),
            'Invalid user ID rejected: case ' .
                ($index + 1)
        );
    }

    checkTest(
        $model->getById($secondPendingId)
            === $ownerBefore,
        'Invalid requests leave submission unchanged'
    );

    echo PHP_EOL . "===== NONEXISTENT RECORDS =====" . PHP_EOL;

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
        !$model->withdraw(
            $missingId,
            $user1
        ),
        'Nonexistent submission returns false'
    );

    $missingUser = 2147483647;

    while (
        $missingUser > 0 &&
        $model->userExists($missingUser)
    ) {
        $missingUser--;
    }

    if ($missingUser < 1) {
        throw new RuntimeException(
            'No missing user ID available.'
        );
    }

    checkTest(
        !$model->withdraw(
            $secondPendingId,
            $missingUser
        ),
        'Nonexistent contributor cannot withdraw'
    );

    echo PHP_EOL . "===== NUMERIC STRING IDS =====" . PHP_EOL;

    checkTest(
        $model->withdraw(
            (string) $secondPendingId,
            (string) $user1
        ),
        'Valid numeric string IDs accepted'
    );

    checkTest(
        !$model->submissionExists($secondPendingId),
        'Second pending submission removed'
    );

    checkTest(
        $model->countByUser($user1) === 2,
        'Only reviewed owner submissions remain'
    );

    echo PHP_EOL . "===== DATABASE INTEGRITY =====" . PHP_EOL;

    checkTest(
        $model->countAll() ===
            $originalCounts['recipe_submissions'] + 3,
        'Exactly three test submissions remain'
    );

    checkTest(
        $model->countByStatus('Pending')
            === $originalPending + 1,
        'Only other user pending submission remains'
    );

    checkTest(
        $model->getById($otherId) === $otherBefore,
        'Unrelated pending submission preserved'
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
    echo "ALL SUBMISSION WITHDRAWAL TESTS PASSED!" . PHP_EOL;

    exit(0);
}

echo "SUBMISSION WITHDRAWAL TESTS FAILED." . PHP_EOL;

exit(1);
