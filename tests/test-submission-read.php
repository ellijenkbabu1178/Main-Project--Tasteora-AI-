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

    $email = 'submission-read-' .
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
        'recipe_submissions'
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
echo " TASTEORA AI SUBMISSION RETRIEVAL TEST" . PHP_EOL;
echo "==========================================" . PHP_EOL;

$pdo = null;
$originalCounts = null;

try {

    $pdo = getDatabaseConnection();

    $model = new RecipeSubmission();

    $originalCounts = getCounts($pdo);

    $originalPending =
        $model->countByStatus('Pending');

    $originalApproved =
        $model->countByStatus('Approved');

    $originalRejected =
        $model->countByStatus('Rejected');

    $user1 = createTemporaryUser(
        $pdo,
        'Test Contributor One'
    );

    $temporaryUsers[] = $user1;

    $user2 = createTemporaryUser(
        $pdo,
        'Test Contributor Two'
    );

    $temporaryUsers[] = $user2;

    $base = [
        'user_id' => $user1,
        'title' => 'Test Recipe',
        'ingredients' => [
            [
                'name' => 'Coconut',
                'quantity' => '1/2',
                'unit' => 'cup'
            ]
        ],
        'instructions' => 'Prepare ingredients.',
        'prep_time' => 10,
        'cooking_time' => 20,
        'servings' => 4,
        'category' => 'Breakfast',
        'dietary_type' => 'Vegan'
    ];

    echo PHP_EOL . "===== TEST DATA =====" . PHP_EOL;

    $ids = [];

    foreach ([
        'Alpha Recipe',
        'Beta Recipe',
        'Gamma Recipe',
        'Delta Recipe',
        'Epsilon Recipe'
    ] as $title) {

        $ids[] = $model->create(
            array_replace($base, [
                'title' => $title
            ])
        );
    }

    $otherId = $model->create(
        array_replace($base, [
            'user_id' => $user2,
            'title' => 'Other Contributor Recipe'
        ])
    );

    checkTest(
        count(array_unique($ids)) === 5,
        'Five unique submissions created'
    );

    checkTest(
        $model->countByUser($user1) === 5,
        'First contributor has five submissions'
    );

    checkTest(
        $model->countByUser($user2) === 1,
        'Second contributor has one submission'
    );

    // Simulate moderation states for retrieval tests.
    // This is not the actual approval workflow.

    $stmt = $pdo->prepare(
        "UPDATE recipe_submissions
         SET status = 'Approved'
         WHERE id = ?"
    );

    $stmt->execute([$ids[1]]);

    $stmt = $pdo->prepare(
        "UPDATE recipe_submissions
         SET status = 'Rejected',
             rejection_reason = ?
         WHERE id = ?"
    );

    $stmt->execute([
        'Please provide additional instructions.',
        $ids[2]
    ]);

    echo PHP_EOL . "===== USER RETRIEVAL =====" . PHP_EOL;

    $result = $model->getByUserId($user1);

    checkTest(
        count($result['records']) === 5,
        'All five user submissions retrieved'
    );

    checkTest(
        $result['pagination']['total_records'] === 5,
        'Total records correct'
    );

    checkTest(
        $result['pagination']['total_pages'] === 1,
        'Total pages correct'
    );

    checkTest(
        !in_array(
            $otherId,
            array_column($result['records'], 'id'),
            true
        ),
        'Other contributor submissions excluded'
    );

    foreach ($result['records'] as $record) {

        checkTest(
            $record['user_id'] === $user1,
            'Correct submission ownership'
        );
    }

    echo PHP_EOL . "===== STATUS FILTERING =====" . PHP_EOL;

    $pending = $model->getByUserId(
        $user1, 1, 10, 'Pending'
    );

    $approved = $model->getByUserId(
        $user1, 1, 10, 'Approved'
    );

    $rejected = $model->getByUserId(
        $user1, 1, 10, 'Rejected'
    );

    checkTest(
        count($pending['records']) === 3,
        'Three pending submissions retrieved'
    );

    checkTest(
        count($approved['records']) === 1,
        'One approved submission retrieved'
    );

    checkTest(
        count($rejected['records']) === 1,
        'One rejected submission retrieved'
    );

    checkTest(
        $approved['records'][0]['id'] === $ids[1],
        'Correct approved submission retrieved'
    );

    checkTest(
        $rejected['records'][0]['id'] === $ids[2],
        'Correct rejected submission retrieved'
    );

    checkTest(
        $rejected['records'][0]['rejection_reason']
            === 'Please provide additional instructions.',
        'Rejection reason preserved'
    );

    echo PHP_EOL . "===== PAGINATION =====" . PHP_EOL;

    $page1 = $model->getByUserId(
        $user1, 1, 2
    );

    $page2 = $model->getByUserId(
        $user1, 2, 2
    );

    $page3 = $model->getByUserId(
        $user1, 3, 2
    );

    $page4 = $model->getByUserId(
        $user1, 4, 2
    );

    checkTest(
        count($page1['records']) === 2,
        'First page contains two records'
    );

    checkTest(
        count($page2['records']) === 2,
        'Second page contains two records'
    );

    checkTest(
        count($page3['records']) === 1,
        'Final page contains one record'
    );

    checkTest(
        $page4['records'] === [],
        'Out-of-range page returns empty records'
    );

    checkTest(
        $page1['pagination']['total_pages'] === 3,
        'Three pages calculated correctly'
    );

    checkTest(
        $page1['pagination']['has_next'],
        'First page has next page'
    );

    checkTest(
        !$page1['pagination']['has_previous'],
        'First page has no previous page'
    );

    checkTest(
        $page2['pagination']['has_previous'],
        'Second page has previous page'
    );

    checkTest(
        !$page3['pagination']['has_next'],
        'Final page has no next page'
    );

    $allPageIds = array_merge(
        array_column($page1['records'], 'id'),
        array_column($page2['records'], 'id'),
        array_column($page3['records'], 'id')
    );

    checkTest(
        count(array_unique($allPageIds)) === 5,
        'Pagination does not duplicate records'
    );

    checkTest(
        array_diff($ids, $allPageIds) === [],
        'Pagination retrieves every submission'
    );

    echo PHP_EOL . "===== SORTING =====" . PHP_EOL;

    $newest = $model->getByUserId(
        $user1, 1, 10, null, 'newest'
    );

    $oldest = $model->getByUserId(
        $user1, 1, 10, null, 'oldest'
    );

    $ascending = $model->getByUserId(
        $user1, 1, 10, null, 'title_asc'
    );

    $descending = $model->getByUserId(
        $user1, 1, 10, null, 'title_desc'
    );

    checkTest(
        array_column($newest['records'], 'id')
            === array_reverse($ids),
        'Newest sorting correct'
    );

    checkTest(
        array_column($oldest['records'], 'id')
            === $ids,
        'Oldest sorting correct'
    );

    checkTest(
        array_column($ascending['records'], 'title')
            === [
                'Alpha Recipe',
                'Beta Recipe',
                'Delta Recipe',
                'Epsilon Recipe',
                'Gamma Recipe'
            ],
        'Ascending title sorting correct'
    );

    checkTest(
        array_column($descending['records'], 'title')
            === [
                'Gamma Recipe',
                'Epsilon Recipe',
                'Delta Recipe',
                'Beta Recipe',
                'Alpha Recipe'
            ],
        'Descending title sorting correct'
    );

    echo PHP_EOL . "===== DETAILED SUBMISSION =====" . PHP_EOL;

    $detail = $model->getDetailedSubmission(
        $ids[0],
        $user1
    );

    checkTest(
        $detail !== null,
        'Detailed submission retrieved'
    );

    if ($detail === null) {
        throw new RuntimeException(
            'Detailed submission is missing.'
        );
    }

    checkTest(
        $detail['contributor_name']
            === 'Test Contributor One',
        'Contributor name retrieved'
    );

    checkTest(
        $detail['ingredient_count'] === 1,
        'Ingredient count correct'
    );

    checkTest(
        $detail['ingredients'] === $base['ingredients'],
        'Full ingredient data retrieved'
    );

    checkTest(
        $detail['instructions'] === $base['instructions'],
        'Full instructions retrieved'
    );

    checkTest(
        $detail['total_time'] === 30,
        'Total preparation and cooking time correct'
    );

    checkTest(
        $detail['reviewer_name'] === null,
        'Unreviewed submission has no reviewer'
    );

    checkTest(
        $detail['published_recipe_title'] === null,
        'Unpublished recipe has no published title'
    );

    checkTest(
        $model->getDetailedSubmission(
            $ids[0], $user2
        ) === null,
        'Other contributor detail lookup blocked'
    );

    checkTest(
        !array_key_exists('password', $detail),
        'Password is not exposed'
    );

    checkTest(
        !array_key_exists('email', $detail),
        'Email is not exposed'
    );

    echo PHP_EOL . "===== LIGHTWEIGHT RECORDS =====" . PHP_EOL;

    $summaryRecord = $result['records'][0];

    checkTest(
        !array_key_exists(
            'ingredients',
            $summaryRecord
        ),
        'Listing excludes full ingredient data'
    );

    checkTest(
        !array_key_exists(
            'instructions',
            $summaryRecord
        ),
        'Listing excludes full cooking instructions'
    );

    checkTest(
        $summaryRecord['total_time'] === 30,
        'Listing contains calculated total time'
    );

    echo PHP_EOL . "===== USER DASHBOARD SUMMARY =====" . PHP_EOL;

    $summary = $model->getUserSummary($user1);

    checkTest(
        $summary['total_submissions'] === 5,
        'Dashboard total correct'
    );

    checkTest(
        $summary['pending'] === 3,
        'Dashboard pending count correct'
    );

    checkTest(
        $summary['approved'] === 1,
        'Dashboard approved count correct'
    );

    checkTest(
        $summary['rejected'] === 1,
        'Dashboard rejected count correct'
    );

    $history = $model->getSubmissionHistory($user1);

    checkTest(
        $history === $newest,
        'Submission history correct'
    );

    echo PHP_EOL . "===== ADMIN RETRIEVAL =====" . PHP_EOL;

    $all = $model->getAll();

    checkTest(
        $all['pagination']['total_records']
            === $originalCounts['recipe_submissions'] + 6,
        'Global submission count correct'
    );

    $allPending = $model->getByStatus('Pending');

    checkTest(
        $allPending['pagination']['total_records']
            === $originalPending + 4,
        'Global pending count correct'
    );

    $allApproved = $model->getByStatus('Approved');

    checkTest(
        $allApproved['pagination']['total_records']
            === $originalApproved + 1,
        'Global approved count correct'
    );

    $allRejected = $model->getByStatus('Rejected');

    checkTest(
        $allRejected['pagination']['total_records']
            === $originalRejected + 1,
        'Global rejected count correct'
    );

    $queue = $model->getPendingSubmissions();

    checkTest(
        $queue === $model->getByStatus(
            'Pending', 1, 10, 'oldest'
        ),
        'Moderation queue uses oldest-first ordering'
    );

    checkTest(
        $model->getDetailedSubmission($otherId)
            !== null,
        'Unrestricted model detail retrieval works'
    );

    echo PHP_EOL . "===== INVALID INPUTS =====" . PHP_EOL;

    $invalidOperations = [
        [
            fn() => $model->getByUserId(0),
            'Zero user ID rejected'
        ],
        [
            fn() => $model->getByUserId(true),
            'Boolean user ID rejected'
        ],
        [
            fn() => $model->getAll(0),
            'Zero page rejected'
        ],
        [
            fn() => $model->getAll(-1),
            'Negative page rejected'
        ],
        [
            fn() => $model->getAll(100001),
            'Oversized page rejected'
        ],
        [
            fn() => $model->getAll(1, 0),
            'Zero limit rejected'
        ],
        [
            fn() => $model->getAll(1, 101),
            'Oversized limit rejected'
        ],
        [
            fn() => $model->getAll(1.5),
            'Decimal page rejected'
        ],
        [
            fn() => $model->getAll(1, true),
            'Boolean limit rejected'
        ],
        [
            fn() => $model->getByStatus('Published'),
            'Invalid status rejected'
        ],
        [
            fn() => $model->getAll(
                1, 10, null, 'invalid'
            ),
            'Invalid sort rejected'
        ],
        [
            fn() => $model->getAll(
                1, 10, null, 'id; DROP TABLE users'
            ),
            'SQL-like sort input rejected'
        ],
        [
            fn() => $model->getDetailedSubmission(0),
            'Invalid submission ID rejected'
        ],
        [
            fn() => $model->getUserSummary(-1),
            'Invalid summary user ID rejected'
        ]
    ];

    foreach ($invalidOperations as [$operation, $message]) {

        expectRejected($operation, $message);
    }

    echo PHP_EOL . "===== EMPTY RESULTS =====" . PHP_EOL;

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

    $empty = $model->getByUserId($missingUser);

    checkTest(
        $empty['records'] === [],
        'Missing user returns empty records'
    );

    checkTest(
        $empty['pagination']['total_records'] === 0,
        'Missing user has zero records'
    );

    checkTest(
        $empty['pagination']['total_pages'] === 0,
        'Empty result has zero pages'
    );

    checkTest(
        !$empty['pagination']['has_next'],
        'Empty result has no next page'
    );

    checkTest(
        !$empty['pagination']['has_previous'],
        'Empty result has no previous page'
    );

    $emptySummary = $model->getUserSummary(
        $missingUser
    );

    checkTest(
        $emptySummary['total_submissions'] === 0 &&
        $emptySummary['pending'] === 0 &&
        $emptySummary['approved'] === 0 &&
        $emptySummary['rejected'] === 0,
        'Empty user summary correct'
    );

    echo PHP_EOL . "Example dashboard summary:" . PHP_EOL;

    echo json_encode(
        $summary,
        JSON_PRETTY_PRINT
    ) . PHP_EOL;

    echo PHP_EOL . "Example pagination:" . PHP_EOL;

    echo json_encode(
        $page1['pagination'],
        JSON_PRETTY_PRINT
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
                    'Temporary contributor removed'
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

$success = $failed === 0 && $passed === 87;

if ($success) {

    echo PHP_EOL;
    echo "ALL SUBMISSION RETRIEVAL TESTS PASSED!" . PHP_EOL;

    exit(0);
}

echo "SUBMISSION RETRIEVAL TESTS FAILED." . PHP_EOL;

exit(1);
