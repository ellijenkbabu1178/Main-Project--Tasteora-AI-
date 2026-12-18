<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../backend/services/RecipeRejectionService.php';

require_once __DIR__ .
    '/../backend/models/RecipeSubmission.php';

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

    $email = 'rejection-test-' .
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
            'Temporary user not found.'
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

    $service = new RecipeRejectionService();

    $originalCounts = getCounts($pdo);

    $originalPending =
        $model->countByStatus('Pending');

    $originalRejected =
        $model->countByStatus('Rejected');

    $messages[] =
        PHP_EOL . "===== TEST ENVIRONMENT =====";

    $adminId = createTemporaryUser(
        $pdo,
        'Rejection Test Administrator',
        'admin'
    );

    $temporaryUsers[] = $adminId;

    $userId = createTemporaryUser(
        $pdo,
        'Rejection Test Contributor',
        'user'
    );

    $temporaryUsers[] = $userId;

    $base = [
        'user_id' => $userId,

        'title' => 'Rejection Test Kerala Puttu',

        'description' =>
            'Temporary rejection test recipe.',

        'ingredients' => [
            [
                'name' => 'Rice Flour',
                'quantity' => '2',
                'unit' => 'cups'
            ],
            [
                'name' => 'Coconut',
                'quantity' => '1',
                'unit' => 'cup'
            ]
        ],

        'instructions' =>
            'Mix ingredients and steam.',

        'prep_time' => 10,

        'cooking_time' => 20,

        'servings' => 4,

        'difficulty' => 'Easy',

        'region' => 'Kerala',

        'category' => 'Breakfast',

        'dietary_type' => 'Vegan'
    ];

    $pendingId = $model->create($base);

    $secondPendingId = $model->create(
        array_replace($base, [
            'title' => 'Second Pending Test Recipe'
        ])
    );

    $approvedId = $model->create(
        array_replace($base, [
            'title' => 'Approved Test Recipe'
        ])
    );

    // Simulate an approved test submission.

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

    $before = $model->getById($pendingId);

    checkTest(
        $model->isPending($pendingId),
        'Pending submission available'
    );

    checkTest(
        $model->isPending($secondPendingId),
        'Second pending submission available'
    );

    checkTest(
        $model->countByUser($userId) === 3,
        'Contributor has three submissions'
    );

    $messages[] =
        PHP_EOL . "===== ACCESS PROTECTION =====";

    expectException(
        fn() => $service->rejectSubmission(
            $pendingId,
            'Incomplete instructions.'
        ),
        AuthenticationException::class,
        'Guest cannot reject submissions'
    );

    loginTestUser($pdo, $userId);

    expectException(
        fn() => $service->rejectSubmission(
            $pendingId,
            'Incomplete instructions.'
        ),
        AuthorizationException::class,
        'Regular user cannot reject submissions'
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

    checkTest(
        AuthMiddleware::hasPermission(
            'submission.reject'
        ),
        'Rejection permission granted'
    );

    $messages[] =
        PHP_EOL . "===== INVALID REJECTION REASONS =====";

    $invalidReasons = [
        null,
        true,
        false,
        123,
        [],
        '',
        '   ',
        'Bad',
        str_repeat('A', 2001)
    ];

    foreach (
        $invalidReasons as $index => $reason
    ) {

        expectException(
            fn() => $service->rejectSubmission(
                $pendingId,
                $reason
            ),
            InvalidArgumentException::class,
            'Invalid reason rejected: case ' .
                ($index + 1)
        );
    }

    checkTest(
        $model->getById($pendingId) === $before,
        'Invalid reasons leave submission unchanged'
    );

    $messages[] =
        PHP_EOL . "===== SUCCESSFUL REJECTION =====";

    $reason =
        'Please provide more detailed cooking instructions.';

    $result = $service->rejectSubmission(
        $pendingId,
        $reason
    );

    checkTest(
        $result['action'] === 'rejected',
        'Rejection action returned'
    );

    checkTest(
        $result['submission_id'] === $pendingId,
        'Correct submission rejected'
    );

    checkTest(
        $result['contributor_id'] === $userId,
        'Correct contributor identified'
    );

    checkTest(
        $result['status'] === 'Rejected',
        'Rejected status returned'
    );

    checkTest(
        $result['reviewer_id'] === $adminId,
        'Reviewer obtained from session'
    );

    checkTest(
        $result['reviewer_name']
            === 'Rejection Test Administrator',
        'Reviewer name correct'
    );

    checkTest(
        $result['rejection_reason'] === $reason,
        'Rejection reason returned correctly'
    );

    checkTest(
        $result['reviewed_at'] !== null,
        'Review timestamp recorded'
    );

    checkTest(
        $result['published'] === false,
        'Rejected recipe is not published'
    );

    $messages[] =
        PHP_EOL . "===== DATABASE VERIFICATION =====";

    $record = $model->getById($pendingId);

    checkTest(
        $record['status'] === 'Rejected',
        'Rejected status stored'
    );

    checkTest(
        $record['reviewed_by'] === $adminId,
        'Reviewer ID stored'
    );

    checkTest(
        $record['reviewed_at'] !== null,
        'Review timestamp stored'
    );

    checkTest(
        $record['rejection_reason'] === $reason,
        'Rejection reason stored'
    );

    checkTest(
        $record['published_recipe_id'] === null,
        'No published recipe linked'
    );

    foreach ([
        'id',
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
        'image',
        'submitted_at'
    ] as $field) {

        checkTest(
            $record[$field] === $before[$field],
            "Original $field preserved"
        );
    }

    $messages[] =
        PHP_EOL . "===== REPEATED MODERATION =====";

    expectException(
        fn() => $service->rejectSubmission(
            $pendingId,
            'Different rejection reason.'
        ),
        RuntimeException::class,
        'Repeated rejection blocked'
    );

    checkTest(
        $model->getById($pendingId) === $record,
        'Original rejection details preserved'
    );

    $approvedBefore =
        $model->getById($approvedId);

    expectException(
        fn() => $service->rejectSubmission(
            $approvedId,
            'Attempt to reject approved recipe.'
        ),
        RuntimeException::class,
        'Approved submission cannot be rejected'
    );

    checkTest(
        $model->getById($approvedId)
            === $approvedBefore,
        'Approved submission unchanged'
    );

    $messages[] =
        PHP_EOL . "===== CONTRIBUTOR PROTECTION =====";

    checkTest(
        !$model->update(
            $pendingId,
            $userId,
            ['title' => 'Changed recipe']
        ),
        'Rejected submission cannot be edited'
    );

    checkTest(
        !$model->withdraw(
            $pendingId,
            $userId
        ),
        'Rejected submission cannot be withdrawn'
    );

    $detail = $model->getDetailedSubmission(
        $pendingId,
        $userId
    );

    checkTest(
        $detail['rejection_reason'] === $reason,
        'Contributor can retrieve rejection feedback'
    );

    checkTest(
        $detail['reviewer_name']
            === 'Rejection Test Administrator',
        'Contributor can retrieve reviewer name'
    );

    $messages[] =
        PHP_EOL . "===== INVALID SUBMISSION IDS =====";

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
            fn() => $service->rejectSubmission(
                $invalidId,
                'Valid rejection reason.'
            ),
            InvalidArgumentException::class,
            'Invalid submission ID rejected: case ' .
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
        fn() => $service->rejectSubmission(
            $missingId,
            'Valid rejection reason.'
        ),
        RuntimeException::class,
        'Missing submission rejected'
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
        fn() => $service->rejectSubmission(
            $secondPendingId,
            'Valid rejection reason.'
        ),
        AuthorizationException::class,
        'Demoted administrator loses rejection access'
    );

    checkTest(
        $model->isPending($secondPendingId),
        'Submission remains pending after denied request'
    );

    $stmt = $pdo->prepare(
        "UPDATE users
         SET role = 'admin'
         WHERE id = ?"
    );

    $stmt->execute([$adminId]);

    loginTestUser($pdo, $adminId);

    $messages[] =
        PHP_EOL . "===== UNICODE REJECTION REASON =====";

    $unicodeReason =
        "  പാചക നിർദ്ദേശങ്ങൾ കൂടുതൽ വിശദീകരിക്കുക.\r\nThank you.  ";

    $unicodeResult =
        $service->rejectSubmission(
            (string) $secondPendingId,
            $unicodeReason
        );

    checkTest(
        $unicodeResult['status'] === 'Rejected',
        'Unicode rejection successful'
    );

    checkTest(
        $unicodeResult['rejection_reason'] ===
            "പാചക നിർദ്ദേശങ്ങൾ കൂടുതൽ വിശദീകരിക്കുക.\nThank you.",
        'Malayalam and line endings preserved'
    );

    checkTest(
        $model->getById($secondPendingId)
            ['rejection_reason'] ===
                $unicodeResult['rejection_reason'],
        'Unicode feedback stored correctly'
    );

    $messages[] =
        PHP_EOL . "===== SUBMISSION STATISTICS =====";

    $summary = $model->getUserSummary(
        $userId
    );

    checkTest(
        $summary['total_submissions'] === 3,
        'Total submissions preserved'
    );

    checkTest(
        $summary['pending'] === 0,
        'No pending contributor submissions remain'
    );

    checkTest(
        $summary['approved'] === 1,
        'Approved count preserved'
    );

    checkTest(
        $summary['rejected'] === 2,
        'Rejected count updated'
    );

    checkTest(
        $model->countByStatus('Pending')
            === $originalPending,
        'Global pending count correct'
    );

    checkTest(
        $model->countByStatus('Rejected')
            === $originalRejected + 2,
        'Global rejected count correct'
    );

    $messages[] =
        PHP_EOL . "===== LOGOUT PROTECTION =====";

    Session::logout();

    expectException(
        fn() => $service->rejectSubmission(
            $pendingId,
            'Valid rejection reason.'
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
            $originalCounts['recipe_submissions'] + 3,
        'No unexpected submissions created or deleted'
    );

    $messages[] =
        PHP_EOL . "Example rejection response:";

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
echo " TASTEORA AI RECIPE REJECTION TEST" . PHP_EOL;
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

    echo "ALL RECIPE REJECTION TESTS PASSED!" .
        PHP_EOL;

    exit(0);
}

echo "RECIPE REJECTION TESTS FAILED." .
    PHP_EOL;

exit(1);
