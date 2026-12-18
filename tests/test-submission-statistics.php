<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../backend/models/SubmissionStatistics.php';

require_once __DIR__ .
    '/../backend/models/RecipeSubmission.php';

$passed = 0;
$failed = 0;
$completed = false;

$temporaryUsers = [];

$pdo = null;
$originalCounts = null;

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

function expectException(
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
    string $name,
    string $role
): int {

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

        'statistics-test-' .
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
echo " TASTEORA AI SUBMISSION STATISTICS TEST" . PHP_EOL;
echo "==========================================" . PHP_EOL;

try {

    $pdo = getDatabaseConnection();

    $statistics = new SubmissionStatistics();

    $model = new RecipeSubmission();

    $originalCounts = getCounts($pdo);

    $original = $statistics
        ->getGlobalStatistics();

    $originalQueue = $statistics
        ->getPendingQueueStatistics();

    $originalTime = $statistics
        ->getModerationTime();

    // BASELINE STATISTICS

    echo PHP_EOL .
        "===== BASELINE STATISTICS =====" .
        PHP_EOL;

    checkTest(
        $original['total_submissions'] ===
            $originalCounts['recipe_submissions'],
        'Baseline submission count correct'
    );

    checkTest(
        $original['total_submissions'] ===
            $original['pending'] +
            $original['approved'] +
            $original['rejected'],
        'Status counts are consistent'
    );

    if ($original['total_submissions'] === 0) {

        checkTest(
            $original['approval_rate'] === 0.0,
            'Empty approval rate is zero'
        );

        checkTest(
            $original['rejection_rate'] === 0.0,
            'Empty rejection rate is zero'
        );

        checkTest(
            $originalTime['average_minutes'] === null,
            'Empty moderation time is NULL'
        );
    }

    // CREATE TEMPORARY USERS

    echo PHP_EOL .
        "===== TEST DATA =====" .
        PHP_EOL;

    $suffix = bin2hex(random_bytes(6));

    $adminId = createTemporaryUser(
        $pdo,
        'Statistics Test Admin',
        'admin'
    );

    $temporaryUsers[] = $adminId;

    $firstUser = createTemporaryUser(
        $pdo,
        'Statistics Contributor A',
        'user'
    );

    $temporaryUsers[] = $firstUser;

    $secondUser = createTemporaryUser(
        $pdo,
        'Statistics Contributor B',
        'user'
    );

    $temporaryUsers[] = $secondUser;

    $regionA = "Test Malabar $suffix";

    $regionB = "Test Travancore $suffix";

    $category = "Test Breakfast $suffix";

    $base = [
        'user_id' => $firstUser,

        'title' => 'Statistics Test Recipe',

        'description' =>
            'Temporary analytics test recipe.',

        'ingredients' => [
            [
                'name' => 'Coconut',
                'quantity' => '1',
                'unit' => 'cup'
            ]
        ],

        'instructions' => 'Mix and cook.',

        'prep_time' => 10,

        'cooking_time' => 20,

        'servings' => 2,

        'difficulty' => 'Easy',

        'region' => $regionA,

        'category' => $category,

        'dietary_type' => 'Vegan'
    ];

    $firstId = $model->create($base);

    $secondId = $model->create(
        array_replace($base, [
            'title' => 'Second Statistics Recipe'
        ])
    );

    $thirdId = $model->create(
        array_replace($base, [
            'title' => 'Third Statistics Recipe'
        ])
    );

    $fourthId = $model->create(
        array_replace($base, [
            'user_id' => $secondUser,
            'title' => 'Fourth Statistics Recipe',
            'region' => $regionB
        ])
    );

    $fifthId = $model->create(
        array_replace($base, [
            'user_id' => $secondUser,
            'title' => 'Fifth Statistics Recipe',
            'region' => $regionB,
            'difficulty' => 'Medium',
            'dietary_type' => 'Vegetarian'
        ])
    );

    // Simulate historical moderation records.
    // These fixtures do not publish real recipes.

    $stmt = $pdo->prepare(
        "UPDATE recipe_submissions
         SET status = 'Approved',

             reviewed_by = ?,

             submitted_at =
                 NOW() - INTERVAL 2 HOUR,

             reviewed_at = NOW()

         WHERE id = ?"
    );

    $stmt->execute([
        $adminId,
        $firstId
    ]);

    $stmt->execute([
        $adminId,
        $secondId
    ]);

    $stmt = $pdo->prepare(
        "UPDATE recipe_submissions
         SET status = 'Rejected',

             reviewed_by = ?,

             submitted_at =
                 NOW() - INTERVAL 4 HOUR,

             reviewed_at = NOW(),

             rejection_reason = ?

         WHERE id = ?"
    );

    $stmt->execute([
        $adminId,
        'Additional instructions required.',
        $thirdId
    ]);

    $stmt = $pdo->prepare(
        "UPDATE recipe_submissions
         SET submitted_at =
             NOW() - INTERVAL 8 DAY
         WHERE id = ?"
    );

    $stmt->execute([$fourthId]);

    $stmt = $pdo->prepare(
        "UPDATE recipe_submissions
         SET submitted_at =
             NOW() - INTERVAL 2 DAY
         WHERE id = ?"
    );

    $stmt->execute([$fifthId]);

    // GLOBAL STATISTICS

    echo PHP_EOL .
        "===== GLOBAL STATISTICS =====" .
        PHP_EOL;

    $global = $statistics
        ->getGlobalStatistics();

    checkTest(
        $global['total_submissions'] ===
            $original['total_submissions'] + 5,
        'Five additional submissions counted'
    );

    checkTest(
        $global['approved'] ===
            $original['approved'] + 2,
        'Approved count correct'
    );

    checkTest(
        $global['rejected'] ===
            $original['rejected'] + 1,
        'Rejected count correct'
    );

    checkTest(
        $global['pending'] ===
            $original['pending'] + 2,
        'Pending count correct'
    );

    checkTest(
        $global['reviewed'] ===
            $original['reviewed'] + 3,
        'Reviewed count correct'
    );

    checkTest(
        $global['total_contributors'] ===
            $original['total_contributors'] + 2,
        'Contributor count correct'
    );

    checkTest(
        $global['published'] ===
            $original['published'],
        'No recipes published by test fixtures'
    );

    // CONTRIBUTOR STATISTICS

    echo PHP_EOL .
        "===== CONTRIBUTOR STATISTICS =====" .
        PHP_EOL;

    $first = $statistics
        ->getContributorStatistics($firstUser);

    checkTest(
        $first['total_submissions'] === 3,
        'First contributor has three submissions'
    );

    checkTest(
        $first['approved'] === 2,
        'First contributor has two approvals'
    );

    checkTest(
        $first['rejected'] === 1,
        'First contributor has one rejection'
    );

    checkTest(
        $first['pending'] === 0,
        'First contributor has no pending recipes'
    );

    checkTest(
        $first['approval_rate'] === 66.67,
        'Approval percentage correct'
    );

    checkTest(
        $first['rejection_rate'] === 33.33,
        'Rejection percentage correct'
    );

    checkTest(
        $first['review_completion_rate'] === 100.0,
        'Review completion rate correct'
    );

    $second = $statistics
        ->getContributorStatistics($secondUser);

    checkTest(
        $second['total_submissions'] === 2,
        'Second contributor has two submissions'
    );

    checkTest(
        $second['pending_rate'] === 100.0,
        'Pending percentage correct'
    );

    checkTest(
        $second['approval_rate'] === 0.0,
        'No division by zero'
    );

    // MODERATION TIME

    echo PHP_EOL .
        "===== MODERATION TIME =====" .
        PHP_EOL;

    $time = $statistics->getModerationTime();

    checkTest(
        $time['reviewed_records'] ===
            $originalTime['reviewed_records'] + 3,
        'Three reviewed records included'
    );

    checkTest(
        $time['average_minutes'] !== null,
        'Average moderation time calculated'
    );

    checkTest(
        $time['fastest_minutes'] <=
            $time['slowest_minutes'],
        'Fastest and slowest times consistent'
    );

    if ($originalTime['reviewed_records'] === 0) {

        checkTest(
            $time['average_minutes'] === 160.0,
            'Average moderation time is 160 minutes'
        );

        checkTest(
            $time['fastest_minutes'] === 120.0,
            'Fastest moderation is 120 minutes'
        );

        checkTest(
            $time['slowest_minutes'] === 240.0,
            'Slowest moderation is 240 minutes'
        );
    }

    // CONTRIBUTOR RANKINGS

    echo PHP_EOL .
        "===== CONTRIBUTOR RANKINGS =====" .
        PHP_EOL;

    $rankings = $statistics
        ->getTopContributors(100);

    $rankingIds = array_column(
        $rankings,
        'user_id'
    );

    if ($original['total_contributors'] <= 98) {

        checkTest(
            in_array(
                $firstUser,
                $rankingIds,
                true
            ),
            'First contributor appears in rankings'
        );

        checkTest(
            in_array(
                $secondUser,
                $rankingIds,
                true
            ),
            'Second contributor appears in rankings'
        );
    }

    checkTest(
        count(
            $statistics->getTopContributors(1)
        ) === 1,
        'Contributor ranking limit works'
    );

    foreach (
        $statistics->getTopContributors(100, 3)
        as $contributor
    ) {

        checkTest(
            $contributor['total_submissions'] >= 3,
            'Minimum contribution filter works'
        );
    }

    // REGIONAL STATISTICS

    echo PHP_EOL .
        "===== REGIONAL STATISTICS =====" .
        PHP_EOL;

    $regions = array_column(
        $statistics->getRegionalStatistics(100),
        null,
        'region'
    );

    if (count($regions) < 100) {

        checkTest(
            isset($regions[$regionA]),
            'First test region exists'
        );

        checkTest(
            isset($regions[$regionB]),
            'Second test region exists'
        );

        checkTest(
            ($regions[$regionA]['total_submissions']
                ?? 0) === 3,
            'First region has three submissions'
        );

        checkTest(
            ($regions[$regionB]['total_submissions']
                ?? 0) === 2,
            'Second region has two submissions'
        );
    }

    // CATEGORY AND DIETARY STATISTICS

    echo PHP_EOL .
        "===== CLASSIFICATION STATISTICS =====" .
        PHP_EOL;

    $categories = array_column(
        $statistics->getCategoryStatistics(100),
        null,
        'category'
    );

    if (count($categories) < 100) {

        checkTest(
            ($categories[$category]
                ['total_submissions'] ?? 0) === 5,
            'Category submission count correct'
        );
    }

    $dietary = array_column(
        $statistics->getDietaryStatistics(),
        null,
        'dietary_type'
    );

    checkTest(
        $dietary['Vegan']['total_submissions'] >= 4,
        'Vegan submissions included'
    );

    checkTest(
        $dietary['Vegetarian']['total_submissions'] >= 1,
        'Vegetarian submissions included'
    );

    $difficulty = array_column(
        $statistics->getDifficultyStatistics(),
        null,
        'difficulty'
    );

    checkTest(
        $difficulty['Easy']['total_submissions'] >= 4,
        'Easy recipes included'
    );

    checkTest(
        $difficulty['Medium']['total_submissions'] >= 1,
        'Medium recipes included'
    );

    // MONTHLY TRENDS

    echo PHP_EOL .
        "===== MONTHLY TRENDS =====" .
        PHP_EOL;

    $monthly = $statistics
        ->getMonthlyTrends(6);

    checkTest(
        count($monthly) === 6,
        'Six monthly records returned'
    );

    $monthKeys = array_column(
        $monthly,
        'month'
    );

    $sortedMonths = $monthKeys;

    sort($sortedMonths);

    checkTest(
        $monthKeys === $sortedMonths,
        'Monthly records in chronological order'
    );

    checkTest(
        count(array_unique($monthKeys)) === 6,
        'No duplicate months'
    );

    checkTest(
        array_sum(
            array_column(
                $monthly,
                'total_submissions'
            )
        ) >= 5,
        'All five test submissions included'
    );

    checkTest(
        count(
            $statistics->getMonthlyTrends(12)
        ) === 12,
        'Twelve-month analytics supported'
    );

    // REVIEWER STATISTICS

    echo PHP_EOL .
        "===== REVIEWER STATISTICS =====" .
        PHP_EOL;

    $reviewers = array_column(
        $statistics->getReviewerStatistics(100),
        null,
        'reviewer_id'
    );

    if (count($reviewers) < 100) {

        $reviewer = $reviewers[$adminId] ?? [];

        checkTest(
            ($reviewer['total_reviewed'] ?? 0) === 3,
            'Reviewer processed three submissions'
        );

        checkTest(
            ($reviewer['approved'] ?? 0) === 2,
            'Reviewer approval count correct'
        );

        checkTest(
            ($reviewer['rejected'] ?? 0) === 1,
            'Reviewer rejection count correct'
        );

        checkTest(
            ($reviewer['average_moderation_minutes']
                ?? null) === 160.0,
            'Reviewer average moderation time correct'
        );
    }

    // PENDING QUEUE

    echo PHP_EOL .
        "===== PENDING QUEUE =====" .
        PHP_EOL;

    $queue = $statistics
        ->getPendingQueueStatistics();

    checkTest(
        $queue['total_pending'] ===
            $originalQueue['total_pending'] + 2,
        'Pending queue count correct'
    );

    checkTest(
        $queue['waiting_over_24_hours'] >=
            $originalQueue['waiting_over_24_hours'] + 2,
        'Two submissions waiting over 24 hours'
    );

    checkTest(
        $queue['waiting_over_7_days'] >=
            $originalQueue['waiting_over_7_days'] + 1,
        'One submission waiting over seven days'
    );

    checkTest(
        $queue['oldest_submission'] !== null,
        'Oldest pending submission identified'
    );

    // COMPLETE DASHBOARD

    echo PHP_EOL .
        "===== DASHBOARD ANALYTICS =====" .
        PHP_EOL;

    $dashboard = $statistics
        ->getDashboardAnalytics(6);

    foreach ([
        'overview',
        'moderation_time',
        'pending_queue',
        'top_contributors',
        'regional_statistics',
        'category_statistics',
        'dietary_statistics',
        'difficulty_statistics',
        'monthly_trends',
        'reviewer_statistics'
    ] as $key) {

        checkTest(
            array_key_exists($key, $dashboard),
            "Dashboard contains $key"
        );
    }

    checkTest(
        $dashboard['overview'] === $global,
        'Dashboard overview matches global statistics'
    );

    // INVALID INPUTS

    echo PHP_EOL .
        "===== INVALID INPUTS =====" .
        PHP_EOL;

    foreach ([
        0,
        -1,
        null,
        true,
        [],
        'invalid',
        '1 OR 1=1'
    ] as $index => $value) {

        expectException(
            fn() => $statistics
                ->getTopContributors($value),
            'Invalid ranking limit rejected: ' .
                ($index + 1)
        );

        expectException(
            fn() => $statistics
                ->getContributorStatistics($value),
            'Invalid contributor ID rejected: ' .
                ($index + 1)
        );

        expectException(
            fn() => $statistics
                ->getMonthlyTrends($value),
            'Invalid month range rejected: ' .
                ($index + 1)
        );
    }

    expectException(
        fn() => $statistics
            ->getTopContributors(101),
        'Oversized ranking limit rejected'
    );

    expectException(
        fn() => $statistics
            ->getMonthlyTrends(25),
        'Oversized month range rejected'
    );

    expectException(
        fn() => $statistics
            ->getRegionalStatistics(0),
        'Invalid regional limit rejected'
    );

    // DATABASE INTEGRITY

    echo PHP_EOL .
        "===== DATABASE INTEGRITY =====" .
        PHP_EOL;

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

    echo PHP_EOL .
        "Example analytics overview:" .
        PHP_EOL;

    echo json_encode(
        $global,
        JSON_PRETTY_PRINT |
        JSON_UNESCAPED_UNICODE
    ) . PHP_EOL;

    $completed = true;

} catch (Throwable $e) {

    $failed++;

    echo "[ERROR] " .
        $e->getMessage() .
        PHP_EOL;

} finally {

    echo PHP_EOL .
        "===== AUTOMATIC CLEANUP =====" .
        PHP_EOL;

    if ($pdo instanceof PDO) {

        foreach (
            array_reverse($temporaryUsers)
            as $userId
        ) {

            try {

                $stmt = $pdo->prepare(
                    "DELETE FROM users
                     WHERE id = ?"
                );

                $stmt->execute([$userId]);

                checkTest(
                    $stmt->rowCount() === 1,
                    'Temporary user removed'
                );

            } catch (Throwable $e) {

                $failed++;

                echo "[CLEANUP ERROR] " .
                    $e->getMessage() .
                    PHP_EOL;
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

    echo "ALL SUBMISSION STATISTICS TESTS PASSED!" .
        PHP_EOL;

    exit(0);
}

echo "SUBMISSION STATISTICS TESTS FAILED." .
    PHP_EOL;

exit(1);
