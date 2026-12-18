<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI access only.');
}

require_once __DIR__ .
    '/../backend/models/RatingReview.php';

require_once __DIR__ .
    '/../backend/models/User.php';

$passed = 0;
$failed = 0;

$temporaryUsers = [];

$userModel = null;
$model = null;

// ==========================================
// TEST RESULT FUNCTION
// ==========================================

function checkTest(
    bool $condition,
    string $message
): void {

    global $passed, $failed;

    if ($condition) {

        $passed++;

        echo '[PASS] ' .
            $message . PHP_EOL;

    } else {

        $failed++;

        echo '[FAIL] ' .
            $message . PHP_EOL;
    }
}

// ==========================================
// EXPECT INVALID INPUT EXCEPTION
// ==========================================

function expectRejected(
    callable $operation,
    string $message
): void {

    try {

        $operation();

        checkTest(false, $message);

    } catch (InvalidArgumentException $e) {

        checkTest(true, $message);

    } catch (Throwable $e) {

        checkTest(false, $message);

        echo 'Unexpected exception: ' .
            $e->getMessage() . PHP_EOL;
    }
}

// ==========================================
// EXPECT DATABASE CONSTRAINT ERROR
// ==========================================

function expectDatabaseError(
    callable $operation,
    int $expectedCode,
    string $message
): void {

    try {

        $operation();

        checkTest(false, $message);

    } catch (PDOException $e) {

        $actualCode =
            (int) ($e->errorInfo[1] ?? 0);

        checkTest(
            $actualCode === $expectedCode,
            $message
        );

        if ($actualCode !== $expectedCode) {

            echo 'Unexpected MySQL error: ' .
                $actualCode . PHP_EOL;
        }

    } catch (Throwable $e) {

        checkTest(false, $message);

        echo 'Unexpected exception: ' .
            $e->getMessage() . PHP_EOL;
    }
}

// ==========================================
// DATABASE COUNTS
// ==========================================

function getDatabaseCounts(PDO $pdo): array
{
    return $pdo->query("
        SELECT
            (SELECT COUNT(*) FROM users)
                AS total_users,

            (SELECT COUNT(*) FROM recipes)
                AS total_recipes,

            (SELECT COUNT(*) FROM ratings_reviews)
                AS total_ratings
    ")->fetch();
}

// ==========================================
// FIND UNUSED DATABASE ID
// ==========================================

function findMissingId(
    PDO $pdo,
    string $table
): int {

    if (!in_array(
        $table,
        ['users', 'recipes'],
        true
    )) {

        throw new InvalidArgumentException(
            'Unsupported table.'
        );
    }

    $statement = $pdo->prepare("
        SELECT 1
        FROM `$table`
        WHERE id = :id
        LIMIT 1
    ");

    for ($id = 2147483647; $id > 0; $id--) {

        $statement->execute([
            'id' => $id
        ]);

        if ($statement->fetchColumn() === false) {

            return $id;
        }
    }

    throw new RuntimeException(
        'Unable to find unused ID.'
    );
}

echo PHP_EOL;

echo "==========================================" .
    PHP_EOL;

echo " TASTEORA AI RATING REVIEW CREATION TEST " .
    PHP_EOL;

echo "==========================================" .
    PHP_EOL;

try {

    $pdo = getDatabaseConnection();

    $userModel = new User();

    $model = new RatingReview();

    $initialCounts = getDatabaseCounts($pdo);

    // ======================================
    // PHASE 1 - TEST ENVIRONMENT
    // ======================================

    echo PHP_EOL;
    echo "===== TEST ENVIRONMENT =====" .
        PHP_EOL;

    $recipeIds = $pdo->query("
        SELECT id
        FROM recipes
        ORDER BY id
        LIMIT 3
    ")->fetchAll(PDO::FETCH_COLUMN);

    if (count($recipeIds) < 3) {

        throw new RuntimeException(
            'At least three recipes are required.'
        );
    }

    $recipeOne = (int) $recipeIds[0];

    $recipeTwo = (int) $recipeIds[1];

    $recipeThree = (int) $recipeIds[2];

    checkTest(
        count(array_unique($recipeIds)) === 3,
        'Three different recipes available'
    );

    $password = bin2hex(random_bytes(24));

    $userOne = $userModel->create([
        'name' => 'Rating Test User One',

        'email' =>
            'rating-create-one-' .
            bin2hex(random_bytes(8)) .
            '@example.com',

        'password' => $password,

        'confirm_password' => $password
    ]);

    $temporaryUsers[] = $userOne;

    $userTwo = $userModel->create([
        'name' => 'Rating Test User Two',

        'email' =>
            'rating-create-two-' .
            bin2hex(random_bytes(8)) .
            '@example.com',

        'password' => $password,

        'confirm_password' => $password
    ]);

    $temporaryUsers[] = $userTwo;

    checkTest(
        $userOne > 0 &&
        $userTwo > 0 &&
        $userOne !== $userTwo,
        'Two temporary users created'
    );

    checkTest(
        $model->countByUser($userOne) === 0 &&
        $model->countByUser($userTwo) === 0,
        'Temporary users have no ratings'
    );

    $missingUserId = findMissingId(
        $pdo,
        'users'
    );

    $missingRecipeId = findMissingId(
        $pdo,
        'recipes'
    );

    // ======================================
    // PHASE 2 - CREATE COMPLETE RATING
    // ======================================

    echo PHP_EOL;
    echo "===== CREATE COMPLETE RATING =====" .
        PHP_EOL;

    $ratingId = $model->create([
        'user_id' => $userOne,
        'recipe_id' => $recipeOne,
        'rating' => 5,
        'review' => 'Excellent Kerala recipe!'
    ]);

    checkTest(
        $ratingId > 0,
        'Rating ID successfully generated'
    );

    $record = $model->getById($ratingId);

    checkTest(
        $record !== null,
        'Created rating retrieved'
    );

    checkTest(
        $record['user_id'] === $userOne,
        'Correct user ID stored'
    );

    checkTest(
        $record['recipe_id'] === $recipeOne,
        'Correct recipe ID stored'
    );

    checkTest(
        $record['rating'] === 5,
        'Correct integer rating stored'
    );

    checkTest(
        $record['review'] ===
            'Excellent Kerala recipe!',
        'Written review stored correctly'
    );

    checkTest(
        !empty($record['created_at']),
        'Creation timestamp generated'
    );

    checkTest(
        $record['updated_at'] === null,
        'New rating has no update timestamp'
    );

    // ======================================
    // PHASE 3 - OPTIONAL WRITTEN REVIEWS
    // ======================================

    echo PHP_EOL;
    echo "===== OPTIONAL REVIEWS =====" .
        PHP_EOL;

    $ratingOnlyId = $model->create([
        'user_id' => $userOne,
        'recipe_id' => $recipeTwo,
        'rating' => 4
    ]);

    checkTest(
        $ratingOnlyId > 0,
        'Rating without written review created'
    );

    checkTest(
        $model->getById(
            $ratingOnlyId
        )['review'] === null,
        'Missing review stored as SQL NULL'
    );

    $blankReviewId = $model->create([
        'user_id' => $userOne,
        'recipe_id' => $recipeThree,
        'rating' => 3,
        'review' => " \t\n "
    ]);

    checkTest(
        $model->getById(
            $blankReviewId
        )['review'] === null,
        'Whitespace review normalised to NULL'
    );

    // ======================================
    // PHASE 4 - MALAYALAM AND UNICODE
    // ======================================

    echo PHP_EOL;
    echo "===== MALAYALAM AND UNICODE =====" .
        PHP_EOL;

    $malayalamReview =
        'വളരെ രുചികരമായ വിഭവം 😊';

    $malayalamId = $model->create([
        'user_id' => (string) $userTwo,
        'recipe_id' => (string) $recipeOne,
        'rating' => '5',
        'review' => '  ' . $malayalamReview . '  '
    ]);

    $malayalamRecord =
        $model->getById($malayalamId);

    checkTest(
        $malayalamId > 0,
        'Malayalam rating successfully created'
    );

    checkTest(
        $malayalamRecord['review'] ===
            $malayalamReview,
        'Malayalam and emoji preserved'
    );

    checkTest(
        $malayalamRecord['rating'] === 5,
        'String rating normalised to integer'
    );

    // ======================================
    // PHASE 5 - DUPLICATE PREVENTION
    // ======================================

    echo PHP_EOL;
    echo "===== DUPLICATE PREVENTION =====" .
        PHP_EOL;

    expectRejected(
        fn() => $model->create([
            'user_id' => $userOne,
            'recipe_id' => $recipeOne,
            'rating' => 2
        ]),
        'Duplicate rating rejected'
    );

    checkTest(
        $model->getById(
            $ratingId
        )['rating'] === 5,
        'Original rating remains unchanged'
    );

    checkTest(
        $model->exists(
            $userOne,
            $recipeOne
        ) &&
        $model->exists(
            $userTwo,
            $recipeOne
        ),
        'Different users can rate same recipe'
    );

    checkTest(
        $model->countByUser($userOne) === 3,
        'First user has exactly three ratings'
    );

    checkTest(
        $model->countByUser($userTwo) === 1,
        'Second user has exactly one rating'
    );

    // ======================================
    // PHASE 6 - INVALID INPUTS
    // ======================================

    echo PHP_EOL;
    echo "===== INVALID INPUTS =====" .
        PHP_EOL;

    $validData = [
        'user_id' => $userTwo,
        'recipe_id' => $recipeTwo,
        'rating' => 4
    ];

    $invalidCases = [

        'Zero rating' =>
            ['rating' => 0],

        'Rating above five' =>
            ['rating' => 6],

        'Decimal rating' =>
            ['rating' => 4.5],

        'Boolean rating' =>
            ['rating' => true],

        'Missing rating' =>
            ['rating' => null],

        'Invalid user ID' =>
            ['user_id' => 0],

        'Invalid recipe ID' =>
            ['recipe_id' => -1],

        'Nonexistent user' =>
            ['user_id' => $missingUserId],

        'Nonexistent recipe' =>
            ['recipe_id' => $missingRecipeId],

        'Oversized review' =>
            ['review' => str_repeat('A', 2001)],

        'Invalid review type' =>
            ['review' => []],

        'Unsupported role field' =>
            ['role' => 'admin'],

        'Unsupported timestamp field' =>
            ['created_at' => '2026-01-01'],

        'Invalid UTF-8 review' =>
            ['review' => "\xC3\x28"]
    ];

    foreach (
        $invalidCases as $message => $changes
    ) {

        $data = array_replace(
            $validData,
            $changes
        );

        expectRejected(
            fn() => $model->create($data),
            $message . ' rejected'
        );
    }

    checkTest(
        $model->countByUser($userTwo) === 1,
        'Invalid submissions created no records'
    );

    // ======================================
    // PHASE 7 - DATABASE CONSTRAINTS
    // ======================================

    echo PHP_EOL;
    echo "===== DATABASE CONSTRAINTS =====" .
        PHP_EOL;

    // Direct SQL tests bypass the validator.
    // All operations use temporary users.

    $statement = $pdo->prepare("
        INSERT INTO ratings_reviews (
            user_id,
            recipe_id,
            rating
        )
        VALUES (
            :user_id,
            :recipe_id,
            :rating
        )
    ");

    expectDatabaseError(
        fn() => $statement->execute([
            'user_id' => $userOne,
            'recipe_id' => $recipeOne,
            'rating' => 4
        ]),
        1062,
        'Database rejects duplicate rating'
    );

    expectDatabaseError(
        fn() => $statement->execute([
            'user_id' => $userTwo,
            'recipe_id' => $recipeTwo,
            'rating' => 0
        ]),
        3819,
        'Database rejects zero rating'
    );

    expectDatabaseError(
        fn() => $statement->execute([
            'user_id' => $userTwo,
            'recipe_id' => $recipeThree,
            'rating' => 6
        ]),
        3819,
        'Database rejects rating above five'
    );

    expectDatabaseError(
        fn() => $statement->execute([
            'user_id' => $userTwo,
            'recipe_id' => $missingRecipeId,
            'rating' => 5
        ]),
        1452,
        'Database rejects nonexistent recipe'
    );

    checkTest(
        $model->countAll() ===
            (int) $initialCounts['total_ratings']
            + 4,
        'Exactly four valid ratings created'
    );

    // ======================================
    // PHASE 8 - RETRIEVAL VERIFICATION
    // ======================================

    echo PHP_EOL;
    echo "===== RETRIEVAL VERIFICATION =====" .
        PHP_EOL;

    checkTest(
        $model->getByUserAndRecipe(
            $userOne,
            $recipeOne
        ) === $model->getById($ratingId),
        'Pair lookup returns correct record'
    );

    checkTest(
        $model->getByUserAndRecipe(
            $userTwo,
            $recipeOne
        )['id'] === $malayalamId,
        'Second user rating retrieved correctly'
    );

    checkTest(
        !array_key_exists(
            'password',
            $malayalamRecord
        ),
        'Password information not exposed'
    );

    echo PHP_EOL;

    echo "Example rating record:" . PHP_EOL;

    echo json_encode(
        $malayalamRecord,
        JSON_PRETTY_PRINT |
        JSON_UNESCAPED_UNICODE |
        JSON_THROW_ON_ERROR
    ) . PHP_EOL;

} catch (Throwable $e) {

    $failed++;

    echo '[ERROR] ' .
        $e->getMessage() . PHP_EOL;

} finally {

    // ======================================
    // PHASE 9 - AUTOMATIC CLEANUP
    // ======================================

    echo PHP_EOL;
    echo "===== AUTOMATIC CLEANUP =====" .
        PHP_EOL;

    if ($userModel !== null) {

        foreach ($temporaryUsers as $userId) {

            try {

                $userModel->delete($userId);

                checkTest(
                    $userModel->getById(
                        $userId
                    ) === null,
                    'Temporary user removed'
                );

                checkTest(
                    $model->countByUser(
                        $userId
                    ) === 0,
                    'Temporary ratings removed'
                );

            } catch (Throwable $e) {

                $failed++;

                echo '[CLEANUP ERROR] ' .
                    $e->getMessage() . PHP_EOL;
            }
        }
    }

    if (isset($initialCounts)) {

        try {

            $finalCounts =
                getDatabaseCounts($pdo);

            checkTest(
                (int) $finalCounts['total_users']
                ===
                (int) $initialCounts['total_users'],
                'Original user count preserved'
            );

            checkTest(
                (int) $finalCounts['total_recipes']
                ===
                (int) $initialCounts['total_recipes'],
                'Original recipe count preserved'
            );

            checkTest(
                (int) $finalCounts['total_ratings']
                ===
                (int) $initialCounts['total_ratings'],
                'Original rating count preserved'
            );

        } catch (Throwable $e) {

            $failed++;

            echo '[VERIFICATION ERROR] ' .
                $e->getMessage() . PHP_EOL;
        }
    }
}

// ==========================================
// TEST SUMMARY
// ==========================================

$expectedTests = array_sum([
    3,  // Test environment
    8,  // Complete rating
    3,  // Optional reviews
    3,  // Malayalam and Unicode
    5,  // Duplicate prevention
    15, // Invalid inputs
    5,  // Database constraints
    3,  // Retrieval verification
    7   // Automatic cleanup
]);

echo PHP_EOL;

echo "==========================================" .
    PHP_EOL;

echo "              TEST SUMMARY               " .
    PHP_EOL;

echo "==========================================" .
    PHP_EOL;

echo "Total tests: " .
    ($passed + $failed) . PHP_EOL;

echo "Passed: " .
    $passed . PHP_EOL;

echo "Failed: " .
    $failed . PHP_EOL;

if (
    $failed === 0 &&
    $passed === $expectedTests
) {

    echo PHP_EOL;

    echo "ALL RATING REVIEW CREATION TESTS PASSED!"
        . PHP_EOL;

    exit(0);
}

echo PHP_EOL;

echo "RATING REVIEW CREATION TESTS FAILED "
    . "OR INCOMPLETE." . PHP_EOL;

exit(1);