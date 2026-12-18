<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../backend/services/RecipeSubmissionService.php';

require_once __DIR__ .
    '/../backend/config/session.php';

$passed = 0;
$failed = 0;
$completed = false;
$messages = [];
$temporaryUsers = [];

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

    $stmt = $pdo->prepare(
        "INSERT INTO users (
            name, email, password, role
         ) VALUES (?, ?, ?, ?)"
    );

    $stmt->execute([
        $name,

        'submission-service-' .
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

    $service = new RecipeSubmissionService();

    $originalCounts = getCounts($pdo);

    // CREATE TEMPORARY ACCOUNTS

    $firstUser = createTemporaryUser(
        $pdo,
        'Submission Service User A',
        'user'
    );

    $temporaryUsers[] = $firstUser;

    $secondUser = createTemporaryUser(
        $pdo,
        'Submission Service User B',
        'user'
    );

    $temporaryUsers[] = $secondUser;

    $adminId = createTemporaryUser(
        $pdo,
        'Submission Service Admin',
        'admin'
    );

    $temporaryUsers[] = $adminId;

    $recipe = [
        'title' => 'Test Kerala Puttu',

        'description' =>
            'Temporary service test recipe.',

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

        'instructions' => 'Mix and steam.',

        'prep_time' => 10,

        'cooking_time' => 20,

        'servings' => 4,

        'difficulty' => 'Easy',

        'region' => 'Kerala',

        'category' => 'Breakfast',

        'dietary_type' => 'Vegan'
    ];

    // GUEST ACCESS PROTECTION

    $messages[] =
        PHP_EOL . "===== GUEST PROTECTION =====";

    $guestOperations = [
        'Create submission' =>
            fn() => $service->submitRecipe($recipe),

        'View submissions' =>
            fn() => $service->getMySubmissions(),

        'View submission details' =>
            fn() => $service->getMySubmission(1),

        'Update submission' =>
            fn() => $service->updateSubmission(
                1,
                ['title' => 'Updated']
            ),

        'Withdraw submission' =>
            fn() => $service->withdrawSubmission(1),

        'View feedback' =>
            fn() => $service->getMySubmissionFeedback(1),

        'View actions' =>
            fn() => $service->getMySubmissionActions(1),

        'View statistics' =>
            fn() => $service->getMyStatistics(),

        'View dashboard' =>
            fn() => $service->getMyDashboard(),

        'View admin analytics' =>
            fn() => $service->getAdminAnalytics()
    ];

    foreach ($guestOperations as $name => $operation) {

        expectException(
            $operation,
            AuthenticationException::class,
            "Guest blocked: $name"
        );
    }

    // AUTHENTICATED USER

    $messages[] =
        PHP_EOL . "===== AUTHENTICATED USER =====";

    loginTestUser($pdo, $firstUser);

    checkTest(
        AuthMiddleware::isAuthenticated(),
        'User authenticated'
    );

    checkTest(
        AuthMiddleware::hasPermission(
            'submission.create'
        ),
        'Submission permission available'
    );

    // CREATE SUBMISSION

    $result = $service->submitRecipe($recipe);

    $submissionId = $result['submission_id'];

    checkTest(
        $result['action'] === 'submitted',
        'Submission created successfully'
    );

    checkTest(
        $submissionId > 0,
        'Valid submission ID returned'
    );

    checkTest(
        $result['submission']['user_id'] === $firstUser,
        'Contributor obtained from session'
    );

    checkTest(
        $result['submission']['status'] === 'Pending',
        'New submission is pending'
    );

    checkTest(
        $result['submission']['reviewed_by'] === null,
        'No administrator assigned initially'
    );

    checkTest(
        $result['submission']['published_recipe_id'] === null,
        'Submission not published automatically'
    );

    // PROTECTED FIELDS

    $messages[] =
        PHP_EOL . "===== FIELD PROTECTION =====";

    $protectedFields = [
        'user_id' => $secondUser,
        'id' => 100,
        'status' => 'Approved',
        'reviewed_by' => $adminId,
        'reviewed_at' => '2026-01-01 00:00:00',
        'rejection_reason' => 'Fake feedback',
        'published_recipe_id' => 1,
        'submitted_at' => '2026-01-01 00:00:00'
    ];

    foreach ($protectedFields as $field => $value) {

        expectException(
            fn() => $service->submitRecipe(
                array_replace(
                    $recipe,
                    [$field => $value]
                )
            ),
            InvalidArgumentException::class,
            "Protected creation field blocked: $field"
        );

        expectException(
            fn() => $service->updateSubmission(
                $submissionId,
                [$field => $value]
            ),
            InvalidArgumentException::class,
            "Protected update field blocked: $field"
        );
    }

    // READ PERSONAL SUBMISSIONS

    $messages[] =
        PHP_EOL . "===== PERSONAL SUBMISSIONS =====";

    $list = $service->getMySubmissions();

    checkTest(
        count($list['records']) === 1,
        'One personal submission returned'
    );

    checkTest(
        $list['records'][0]['id'] === $submissionId,
        'Correct submission returned'
    );

    $detail = $service->getMySubmission(
        $submissionId
    );

    checkTest(
        $detail['title'] === $recipe['title'],
        'Recipe title correct'
    );

    checkTest(
        $detail['ingredients'] === $recipe['ingredients'],
        'Recipe ingredients preserved'
    );

    checkTest(
        $detail['ingredient_count'] === 2,
        'Ingredient count correct'
    );

    checkTest(
        $detail['total_time'] === 30,
        'Total cooking time correct'
    );

    checkTest(
        !array_key_exists('password', $detail),
        'Password not exposed'
    );

    checkTest(
        !array_key_exists('email', $detail),
        'Email not exposed'
    );

    // STATUS FILTERS

    checkTest(
        count(
            $service->getMyPendingSubmissions()
                ['records']
        ) === 1,
        'Pending filter correct'
    );

    checkTest(
        count(
            $service->getMyApprovedSubmissions()
                ['records']
        ) === 0,
        'Approved filter correct'
    );

    checkTest(
        count(
            $service->getMyRejectedSubmissions()
                ['records']
        ) === 0,
        'Rejected filter correct'
    );

    // UPDATE SUBMISSION

    $messages[] =
        PHP_EOL . "===== UPDATE SUBMISSION =====";

    $updated = $service->updateSubmission(
        $submissionId,
        [
            'title' => 'Updated Kerala Puttu',
            'servings' => 6
        ]
    );

    checkTest(
        $updated['action'] === 'updated',
        'Update successful'
    );

    checkTest(
        $updated['submission']['title'] ===
            'Updated Kerala Puttu',
        'Updated title stored'
    );

    checkTest(
        $updated['submission']['servings'] === 6,
        'Updated servings stored'
    );

    checkTest(
        $updated['submission']['status'] === 'Pending',
        'Update preserves pending status'
    );

    checkTest(
        $updated['submission']['ingredients'] ===
            $recipe['ingredients'],
        'Unchanged ingredients preserved'
    );

    // PENDING ACTIONS

    $actions = $service->getMySubmissionActions(
        $submissionId
    );

    checkTest(
        $actions['can_edit'] === true,
        'Pending submission can be edited'
    );

    checkTest(
        $actions['can_withdraw'] === true,
        'Pending submission can be withdrawn'
    );

    checkTest(
        $actions['can_view_published_recipe'] === false,
        'Unpublished recipe unavailable'
    );

    // PERSONAL STATISTICS

    $statistics = $service->getMyStatistics();

    checkTest(
        $statistics['user_id'] === $firstUser,
        'Statistics belong to current user'
    );

    checkTest(
        $statistics['total_submissions'] === 1,
        'Personal submission count correct'
    );

    checkTest(
        $statistics['pending'] === 1,
        'Personal pending count correct'
    );

    $dashboard = $service->getMyDashboard();

    checkTest(
        $dashboard['user_id'] === $firstUser,
        'Dashboard belongs to current user'
    );

    checkTest(
        count($dashboard['recent_submissions']) === 1,
        'Dashboard contains recent submission'
    );

    // OWNERSHIP PROTECTION

    $messages[] =
        PHP_EOL . "===== OWNERSHIP PROTECTION =====";

    loginTestUser($pdo, $secondUser);

    $ownershipOperations = [
        'Read another submission' =>
            fn() => $service->getMySubmission(
                $submissionId
            ),

        'Edit another submission' =>
            fn() => $service->updateSubmission(
                $submissionId,
                ['title' => 'Unauthorised update']
            ),

        'Withdraw another submission' =>
            fn() => $service->withdrawSubmission(
                $submissionId
            ),

        'Read another user feedback' =>
            fn() => $service->getMySubmissionFeedback(
                $submissionId
            ),

        'Read another user actions' =>
            fn() => $service->getMySubmissionActions(
                $submissionId
            )
    ];

    foreach (
        $ownershipOperations as $name => $operation
    ) {

        expectException(
            $operation,
            AuthorizationException::class,
            "Ownership protection: $name"
        );
    }

    checkTest(
        count(
            $service->getMySubmissions()['records']
        ) === 0,
        'Other user cannot see private submissions'
    );

    checkTest(
        $service->getMyStatistics()
            ['total_submissions'] === 0,
        'Other user receives only personal statistics'
    );

    expectException(
        fn() => $service->getAdminAnalytics(),
        AuthorizationException::class,
        'Regular user cannot access admin analytics'
    );

    // ADMINISTRATOR ANALYTICS

    $messages[] =
        PHP_EOL . "===== ADMINISTRATOR ACCESS =====";

    loginTestUser($pdo, $adminId);

    $analytics = $service->getAdminAnalytics(6);

    checkTest(
        isset($analytics['overview']),
        'Administrator can access analytics'
    );

    checkTest(
        count($analytics['monthly_trends']) === 6,
        'Six monthly analytics records returned'
    );

    expectException(
        fn() => $service->getMySubmission(
            $submissionId
        ),
        AuthorizationException::class,
        'Personal service does not bypass ownership for admin'
    );

    // SIMULATE REJECTION FOR FEEDBACK TEST

    $stmt = $pdo->prepare(
        "UPDATE recipe_submissions
         SET status = 'Rejected',
             reviewed_by = ?,
             reviewed_at = NOW(),
             rejection_reason = ?
         WHERE id = ?"
    );

    $reason = 'Please improve cooking instructions.';

    $stmt->execute([
        $adminId,
        $reason,
        $submissionId
    ]);

    // CONTRIBUTOR FEEDBACK

    $messages[] =
        PHP_EOL . "===== MODERATION FEEDBACK =====";

    loginTestUser($pdo, $firstUser);

    $feedback = $service->getMySubmissionFeedback(
        $submissionId
    );

    checkTest(
        $feedback['status'] === 'Rejected',
        'Rejected status returned'
    );

    checkTest(
        $feedback['rejection_reason'] === $reason,
        'Correct administrator feedback returned'
    );

    checkTest(
        $feedback['reviewed_at'] !== null,
        'Review timestamp returned'
    );

    checkTest(
        $feedback['is_published'] === false,
        'Rejected recipe is not published'
    );

    $actions = $service->getMySubmissionActions(
        $submissionId
    );

    checkTest(
        $actions['can_edit'] === false,
        'Rejected submission cannot be edited'
    );

    checkTest(
        $actions['can_withdraw'] === false,
        'Rejected submission cannot be withdrawn'
    );

    checkTest(
        $actions['can_view_feedback'] === true,
        'Rejected submission feedback available'
    );

    expectException(
        fn() => $service->updateSubmission(
            $submissionId,
            ['title' => 'Invalid update']
        ),
        RuntimeException::class,
        'Rejected submission update blocked'
    );

    expectException(
        fn() => $service->withdrawSubmission(
            $submissionId
        ),
        RuntimeException::class,
        'Rejected submission withdrawal blocked'
    );

    // APPROVED SUBMISSION FIXTURE

    $approved = $service->submitRecipe(
        array_replace($recipe, [
            'title' => 'Approved Test Recipe'
        ])
    );

    $approvedId = $approved['submission_id'];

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

    checkTest(
        count(
            $service->getMyApprovedSubmissions()
                ['records']
        ) === 1,
        'Approved submission filter works'
    );

    expectException(
        fn() => $service->updateSubmission(
            $approvedId,
            ['title' => 'Invalid update']
        ),
        RuntimeException::class,
        'Approved submission update blocked'
    );

    expectException(
        fn() => $service->withdrawSubmission(
            $approvedId
        ),
        RuntimeException::class,
        'Approved submission withdrawal blocked'
    );

    // WITHDRAW PENDING SUBMISSION

    $messages[] =
        PHP_EOL . "===== WITHDRAW SUBMISSION =====";

    $pending = $service->submitRecipe(
        array_replace($recipe, [
            'title' => 'Withdrawal Test Recipe'
        ])
    );

    $pendingId = $pending['submission_id'];

    $withdrawn = $service->withdrawSubmission(
        $pendingId
    );

    checkTest(
        $withdrawn['action'] === 'withdrawn',
        'Withdrawal successful'
    );

    checkTest(
        $withdrawn['submission_id'] === $pendingId,
        'Correct submission withdrawn'
    );

    expectException(
        fn() => $service->getMySubmission($pendingId),
        AuthorizationException::class,
        'Withdrawn submission no longer accessible'
    );

    expectException(
        fn() => $service->withdrawSubmission($pendingId),
        AuthorizationException::class,
        'Repeated withdrawal blocked'
    );

    // FINAL PERSONAL STATISTICS

    $statistics = $service->getMyStatistics();

    checkTest(
        $statistics['total_submissions'] === 2,
        'Two retained submissions remain'
    );

    checkTest(
        $statistics['pending'] === 0,
        'No pending submissions remain'
    );

    checkTest(
        $statistics['approved'] === 1,
        'One approved submission counted'
    );

    checkTest(
        $statistics['rejected'] === 1,
        'One rejected submission counted'
    );

    checkTest(
        $statistics['approval_rate'] === 50.0,
        'Personal approval rate correct'
    );

    // INVALID INPUT PROTECTION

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
            fn() => $service->getMySubmission(
                $invalidId
            ),
            InvalidArgumentException::class,
            'Invalid submission ID blocked: ' .
                ($index + 1)
        );
    }

    expectException(
        fn() => $service->submitRecipe([]),
        InvalidArgumentException::class,
        'Empty recipe submission blocked'
    );

    expectException(
        fn() => $service->getMySubmissions(0),
        InvalidArgumentException::class,
        'Invalid pagination blocked'
    );

    expectException(
        fn() => $service->getMySubmissions(
            1,
            10,
            'Invalid'
        ),
        InvalidArgumentException::class,
        'Invalid status filter blocked'
    );

    // LOGOUT PROTECTION

    Session::logout();

    expectException(
        fn() => $service->getMyDashboard(),
        AuthenticationException::class,
        'Logged-out user cannot access dashboard'
    );

    // DATABASE INTEGRITY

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
            '[SESSION ERROR] ' . $e->getMessage();
    }

    if ($pdo instanceof PDO) {

        foreach (
            array_reverse($temporaryUsers)
            as $userId
        ) {

            try {

                $stmt = $pdo->prepare(
                    "DELETE FROM users WHERE id = ?"
                );

                $stmt->execute([$userId]);

                checkTest(
                    $stmt->rowCount() === 1,
                    'Temporary user removed'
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
echo " TASTEORA AI SUBMISSION SERVICE TEST" . PHP_EOL;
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

    echo "ALL SUBMISSION SERVICE TESTS PASSED!" .
        PHP_EOL;

    exit(0);
}

echo "SUBMISSION SERVICE TESTS FAILED." .
    PHP_EOL;

exit(1);
