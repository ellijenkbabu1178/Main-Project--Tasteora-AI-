<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../backend/services/RecipeModerationService.php';

require_once __DIR__ .
    '/../backend/config/session.php';

$passed = 0;
$failed = 0;
$completed = false;
$temporaryUsers = [];
$messages = [];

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

    $email = 'moderation-test-' .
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
            'Temporary test user not found.'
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

    // Use a separate temporary session.

    session_save_path(sys_get_temp_dir());

    Session::start();

    Session::logout();

    $pdo = getDatabaseConnection();

    $model = new RecipeSubmission();

    $service = new RecipeModerationService();

    $originalCounts = getCounts($pdo);

    $originalPending =
        $model->countByStatus('Pending');

    $originalApproved =
        $model->countByStatus('Approved');

    $originalRejected =
        $model->countByStatus('Rejected');

    $messages[] = PHP_EOL .
        "===== TEST ENVIRONMENT =====";

    $adminId = createTemporaryUser(
        $pdo,
        'Moderation Test Admin',
        'admin'
    );

    $temporaryUsers[] = $adminId;

    $userId = createTemporaryUser(
        $pdo,
        'Moderation Test Contributor',
        'user'
    );

    $temporaryUsers[] = $userId;

    $otherId = createTemporaryUser(
        $pdo,
        'Second Test Contributor',
        'user'
    );

    $temporaryUsers[] = $otherId;

    checkTest(
        $adminId > 0,
        'Temporary administrator created'
    );

    checkTest(
        $userId > 0 && $otherId > 0,
        'Temporary contributors created'
    );

    $base = [
        'user_id' => $userId,

        'title' => 'Moderation Test Puttu',

        'description' =>
            'Temporary moderation test recipe.',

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

        'category' => 'Breakfast',

        'dietary_type' => 'Vegan'
    ];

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

    $otherSubmissionId = $model->create(
        array_replace($base, [
            'user_id' => $otherId,
            'title' => 'Second Contributor Recipe'
        ])
    );

    // Simulate reviewed statuses for testing only.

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
        'Additional cooking details required.',
        $rejectedId
    ]);

    checkTest(
        $model->countByUser($userId) === 3,
        'First contributor has three submissions'
    );

    checkTest(
        $model->countByUser($otherId) === 1,
        'Second contributor has one submission'
    );

    // All protected service methods.

    $operations = [
        'moderation queue' =>
            fn() => $service->getModerationQueue(),

        'all submissions' =>
            fn() => $service->getAllSubmissions(),

        'status filtering' =>
            fn() => $service->getSubmissionsByStatus(
                'Pending'
            ),

        'submission details' =>
            fn() => $service->getSubmissionDetails(
                $pendingId
            ),

        'contributor submissions' =>
            fn() => $service->getContributorSubmissions(
                $userId
            ),

        'contributor summary' =>
            fn() => $service->getContributorSummary(
                $userId
            ),

        'dashboard summary' =>
            fn() => $service->getDashboardSummary(),

        'moderation options' =>
            fn() => $service->getModerationOptions(
                $pendingId
            )
    ];

    $messages[] = PHP_EOL .
        "===== GUEST ACCESS PROTECTION =====";

    foreach ($operations as $name => $operation) {

        expectException(
            $operation,
            AuthenticationException::class,
            "Guest blocked from $name"
        );
    }

    $messages[] = PHP_EOL .
        "===== REGULAR USER PROTECTION =====";

    loginTestUser($pdo, $userId);

    checkTest(
        AuthMiddleware::isAuthenticated(),
        'Regular user authenticated'
    );

    checkTest(
        AuthMiddleware::getCurrentRole() === 'user',
        'Regular user role detected'
    );

    foreach ($operations as $name => $operation) {

        expectException(
            $operation,
            AuthorizationException::class,
            "Regular user blocked from $name"
        );
    }

    $messages[] = PHP_EOL .
        "===== ADMINISTRATOR ACCESS =====";

    loginTestUser($pdo, $adminId);

    checkTest(
        AuthMiddleware::isAdmin(),
        'Administrator authenticated'
    );

    checkTest(
        AuthMiddleware::hasPermission(
            'admin.dashboard'
        ),
        'Administrator dashboard permission granted'
    );

    checkTest(
        AuthMiddleware::hasPermission(
            'submission.approve'
        ),
        'Approval permission granted'
    );

    checkTest(
        AuthMiddleware::hasPermission(
            'submission.reject'
        ),
        'Rejection permission granted'
    );

    $messages[] = PHP_EOL .
        "===== MODERATION QUEUE =====";

    $queue = $service->getModerationQueue();

    checkTest(
        $queue['pagination']['total_records']
            === $originalPending + 2,
        'Pending moderation count correct'
    );

    checkTest(
        $queue === $model->getPendingSubmissions(),
        'Queue uses oldest-first ordering'
    );

    foreach ($queue['records'] as $record) {

        checkTest(
            $record['status'] === 'Pending',
            'Moderation queue contains pending records only'
        );
    }

    $queuePage = $service->getModerationQueue(
        1,
        1
    );

    checkTest(
        count($queuePage['records']) === 1,
        'Moderation pagination works'
    );

    $messages[] = PHP_EOL .
        "===== ALL SUBMISSIONS =====";

    $all = $service->getAllSubmissions();

    checkTest(
        $all['pagination']['total_records']
            === $originalCounts['recipe_submissions'] + 4,
        'All submissions count correct'
    );

    foreach ([
        'Pending' => $originalPending + 2,
        'Approved' => $originalApproved + 1,
        'Rejected' => $originalRejected + 1
    ] as $status => $expected) {

        $result = $service->getSubmissionsByStatus(
            $status
        );

        checkTest(
            $result['pagination']['total_records']
                === $expected,
            "$status filter count correct"
        );
    }

    $messages[] = PHP_EOL .
        "===== SUBMISSION DETAILS =====";

    $detail = $service->getSubmissionDetails(
        $pendingId
    );

    checkTest(
        $detail !== null,
        'Administrator can retrieve submission'
    );

    checkTest(
        $detail['contributor_name']
            === 'Moderation Test Contributor',
        'Contributor name retrieved'
    );

    checkTest(
        $detail['ingredient_count'] === 2,
        'Ingredient count correct'
    );

    checkTest(
        $detail['ingredients'] === $base['ingredients'],
        'Full ingredients retrieved'
    );

    checkTest(
        $detail['instructions'] === $base['instructions'],
        'Cooking instructions retrieved'
    );

    checkTest(
        $detail['total_time'] === 30,
        'Total preparation and cooking time correct'
    );

    checkTest(
        !array_key_exists('password', $detail),
        'Contributor password not exposed'
    );

    checkTest(
        !array_key_exists('email', $detail),
        'Contributor email not exposed'
    );

    $rejectedDetail =
        $service->getSubmissionDetails(
            $rejectedId
        );

    checkTest(
        $rejectedDetail['reviewer_name']
            === 'Moderation Test Admin',
        'Reviewer name retrieved'
    );

    checkTest(
        $rejectedDetail['rejection_reason']
            === 'Additional cooking details required.',
        'Rejection reason retrieved'
    );

    checkTest(
        $rejectedDetail['reviewed_at'] !== null,
        'Review timestamp retrieved'
    );

    $messages[] = PHP_EOL .
        "===== CONTRIBUTOR HISTORY =====";

    $history =
        $service->getContributorSubmissions(
            $userId
        );

    checkTest(
        $history['pagination']['total_records'] === 3,
        'Contributor history count correct'
    );

    checkTest(
        !in_array(
            $otherSubmissionId,
            array_column($history['records'], 'id'),
            true
        ),
        'Unrelated contributor records excluded'
    );

    $summary = $service->getContributorSummary(
        $userId
    );

    checkTest(
        $summary['total_submissions'] === 3,
        'Contributor summary total correct'
    );

    checkTest(
        $summary['pending'] === 1,
        'Contributor pending count correct'
    );

    checkTest(
        $summary['approved'] === 1,
        'Contributor approved count correct'
    );

    checkTest(
        $summary['rejected'] === 1,
        'Contributor rejected count correct'
    );

    $messages[] = PHP_EOL .
        "===== DASHBOARD SUMMARY =====";

    $dashboard =
        $service->getDashboardSummary();

    checkTest(
        $dashboard['administrator']['id']
            === $adminId,
        'Correct administrator identity'
    );

    checkTest(
        $dashboard['administrator']['role']
            === 'admin',
        'Administrator role correct'
    );

    checkTest(
        $dashboard['total_submissions']
            === $originalCounts['recipe_submissions'] + 4,
        'Dashboard total correct'
    );

    checkTest(
        $dashboard['pending']
            === $originalPending + 2,
        'Dashboard pending count correct'
    );

    checkTest(
        $dashboard['approved']
            === $originalApproved + 1,
        'Dashboard approved count correct'
    );

    checkTest(
        $dashboard['rejected']
            === $originalRejected + 1,
        'Dashboard rejected count correct'
    );

    $messages[] = PHP_EOL .
        "===== MODERATION OPTIONS =====";

    $pendingOptions =
        $service->getModerationOptions(
            $pendingId
        );

    checkTest(
        $pendingOptions['can_review'],
        'Pending submission can be reviewed'
    );

    checkTest(
        $pendingOptions['can_approve'],
        'Pending submission eligible for approval'
    );

    checkTest(
        $pendingOptions['can_reject'],
        'Pending submission eligible for rejection'
    );

    checkTest(
        !$pendingOptions['is_published'],
        'Pending submission is not published'
    );

    checkTest(
        $pendingOptions['requires_rejection_reason'],
        'Rejection reason required'
    );

    foreach ([
        $approvedId,
        $rejectedId
    ] as $reviewedId) {

        $options =
            $service->getModerationOptions(
                $reviewedId
            );

        checkTest(
            $options['can_review'],
            'Reviewed submission remains viewable'
        );

        checkTest(
            !$options['can_approve'],
            'Reviewed submission cannot be approved again'
        );

        checkTest(
            !$options['can_reject'],
            'Reviewed submission cannot be rejected again'
        );
    }

    $messages[] = PHP_EOL .
        "===== INVALID INPUTS =====";

    expectException(
        fn() => $service->getModerationQueue(0),
        InvalidArgumentException::class,
        'Invalid page rejected'
    );

    expectException(
        fn() => $service->getModerationQueue(1, 101),
        InvalidArgumentException::class,
        'Oversized page limit rejected'
    );

    expectException(
        fn() => $service->getSubmissionsByStatus(
            'Unknown'
        ),
        InvalidArgumentException::class,
        'Invalid moderation status rejected'
    );

    expectException(
        fn() => $service->getSubmissionDetails(0),
        InvalidArgumentException::class,
        'Invalid submission ID rejected'
    );

    expectException(
        fn() => $service->getContributorSummary(-1),
        InvalidArgumentException::class,
        'Invalid contributor ID rejected'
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
            'No unused submission ID available.'
        );
    }

    checkTest(
        $service->getSubmissionDetails(
            $missingId
        ) === null,
        'Missing submission returns NULL'
    );

    checkTest(
        $service->getModerationOptions(
            $missingId
        ) === null,
        'Missing moderation options return NULL'
    );

    $messages[] = PHP_EOL .
        "===== ROLE CHANGE PROTECTION =====";

    // Revoke administrator privileges while logged in.

    $stmt = $pdo->prepare(
        "UPDATE users
         SET role = 'user'
         WHERE id = ?"
    );

    $stmt->execute([$adminId]);

    expectException(
        fn() => $service->getModerationQueue(),
        AuthorizationException::class,
        'Demoted administrator loses moderation access'
    );

    expectException(
        fn() => $service->getDashboardSummary(),
        AuthorizationException::class,
        'Demoted administrator loses dashboard access'
    );

    // Restore the temporary administrator.

    $stmt = $pdo->prepare(
        "UPDATE users
         SET role = 'admin'
         WHERE id = ?"
    );

    $stmt->execute([$adminId]);

    loginTestUser($pdo, $adminId);

    checkTest(
        AuthMiddleware::isAdmin(),
        'Restored administrator access verified'
    );

    $messages[] = PHP_EOL .
        "===== LOGOUT PROTECTION =====";

    Session::logout();

    expectException(
        fn() => $service->getModerationQueue(),
        AuthenticationException::class,
        'Logged-out administrator cannot access queue'
    );

    $messages[] = PHP_EOL .
        "===== DATABASE INTEGRITY =====";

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

    $messages[] = PHP_EOL .
        "Example dashboard summary:";

    $messages[] = json_encode(
        $dashboard,
        JSON_PRETTY_PRINT |
        JSON_UNESCAPED_UNICODE
    );

    $completed = true;

} catch (Throwable $e) {

    $failed++;

    $messages[] = '[ERROR] ' .
        $e->getMessage();

} finally {

    $messages[] = PHP_EOL .
        "===== AUTOMATIC CLEANUP =====";

    try {

        Session::logout();

    } catch (Throwable $e) {

        $failed++;

        $messages[] = '[SESSION CLEANUP ERROR] ' .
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

                $messages[] = '[CLEANUP ERROR] ' .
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

// Output after session operations are completed.

echo "==========================================" . PHP_EOL;
echo " TASTEORA AI ADMIN MODERATION TEST" . PHP_EOL;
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

    echo "ALL ADMIN MODERATION TESTS PASSED!" .
        PHP_EOL;

    exit(0);
}

echo "ADMIN MODERATION TESTS FAILED." .
    PHP_EOL;

exit(1);
