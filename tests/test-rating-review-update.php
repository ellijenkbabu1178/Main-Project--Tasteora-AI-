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

            (SELECT COUNT(*) FROM favourites)
                AS total_favourites,

            (SELECT COUNT(*) FROM ratings_reviews)
                AS total_ratings
    ")->fetch();
}

echo PHP_EOL;

echo "==========================================" .
    PHP_EOL;

echo "  TASTEORA AI RATING REVIEW UPDATE TEST  " .
    PHP_EOL;

echo "==========================================" .
    PHP_EOL;

try {

    $pdo = getDatabaseConnection();

    $userModel = new User();

    $model = new RatingReview();

    $initialCounts = getDatabaseCounts($pdo);

    // ======================================
    // PHASE 1 - UPDATE VALIDATION
    // ======================================

    echo PHP_EOL;
    echo "===== UPDATE VALIDATION =====" . PHP_EOL;

    $validUpdates = [

        ['rating' => 5],

        ['review' => 'Excellent recipe'],

        ['review' => null],

        ['review' => ''],

        [
            'rating' => '4',
            'review' => 'Updated review'
        ]
    ];

    foreach ($validUpdates as $index => $data) {

        checkTest(
            RatingReviewValidator
                ::validateUpdate($data) === [],

            'Valid update accepted: case '
                . ($index + 1)
        );
    }

    $invalidUpdates = [

        [],

        ['rating' => null],

        ['rating' => 0],

        ['rating' => 6],

        ['rating' => 4.5],

        ['rating' => true],

        ['review' => []],

        ['review' => str_repeat('A', 2001)],

        ['user_id' => 1],

        ['recipe_id' => 1],

        ['created_at' => '2026-01-01'],

        ['updated_at' => null],

        ['id' => 1],

        ['role' => 'admin']
    ];

    foreach ($invalidUpdates as $index => $data) {

        checkTest(
            RatingReviewValidator
                ::validateUpdate($data) !== [],

            'Invalid update rejected: case '
                . ($index + 1)
        );
    }

    // ======================================
    // PHASE 2 - TEST ENVIRONMENT
    // ======================================

    echo PHP_EOL;
    echo "===== TEST ENVIRONMENT =====" . PHP_EOL;

    $recipeId = $pdo->query("
        SELECT id
        FROM recipes
        ORDER BY id
        LIMIT 1
    ")->fetchColumn();

    if ($recipeId === false) {

        throw new RuntimeException(
            'At least one recipe is required.'
        );
    }

    $recipeId = (int) $recipeId;

    checkTest(
        $model->recipeExists($recipeId),
        'Existing recipe available'
    );

    $password = bin2hex(random_bytes(24));

    for ($i = 1; $i <= 2; $i++) {

        $userId = $userModel->create([

            'name' =>
                'Rating Update Test User ' . $i,

            'email' =>
                'rating-update-' .
                $i . '-' .
                bin2hex(random_bytes(8)) .
                '@example.com',

            'password' => $password,

            'confirm_password' => $password
        ]);

        $temporaryUsers[] = $userId;
    }

    $userOne = $temporaryUsers[0];

    $userTwo = $temporaryUsers[1];

    checkTest(
        $userOne !== $userTwo,
        'Two separate temporary users created'
    );

    $ratingOne = $model->create([

        'user_id' => $userOne,

        'recipe_id' => $recipeId,

        'rating' => 3,

        'review' => 'Original review'
    ]);

    $ratingTwo = $model->create([

        'user_id' => $userTwo,

        'recipe_id' => $recipeId,

        'rating' => 4,

        'review' => 'Second user review'
    ]);

    checkTest(
        $ratingOne > 0 &&
        $ratingTwo > 0 &&
        $ratingOne !== $ratingTwo,
        'Two separate ratings created'
    );

    $original = $model->getById($ratingOne);

    $otherOriginal =
        $model->getById($ratingTwo);

    checkTest(
        $original['updated_at'] === null,
        'New record has no update timestamp'
    );

    // ======================================
    // PHASE 3 - UPDATE RATING ONLY
    // ======================================

    echo PHP_EOL;
    echo "===== UPDATE RATING ONLY =====" . PHP_EOL;

    checkTest(
        $model->update(
            $ratingOne,
            $userOne,
            ['rating' => 5]
        ),
        'Rating-only update successful'
    );

    $record = $model->getById($ratingOne);

    checkTest(
        $record['rating'] === 5,
        'Rating changed to five'
    );

    checkTest(
        $record['review'] === 'Original review',
        'Existing review preserved'
    );

    checkTest(
        $record['created_at']
            === $original['created_at'],
        'Creation timestamp preserved'
    );

    checkTest(
        $record['updated_at'] !== null,
        'Modification timestamp generated'
    );

    // ======================================
    // PHASE 4 - UPDATE REVIEW ONLY
    // ======================================

    echo PHP_EOL;
    echo "===== UPDATE REVIEW ONLY =====" . PHP_EOL;

    checkTest(
        $model->update(
            $ratingOne,
            $userOne,
            ['review' => 'Updated written review']
        ),
        'Review-only update successful'
    );

    $record = $model->getById($ratingOne);

    checkTest(
        $record['review'] ===
            'Updated written review',
        'Written review changed'
    );

    checkTest(
        $record['rating'] === 5,
        'Existing star rating preserved'
    );

    // ======================================
    // PHASE 5 - UPDATE BOTH FIELDS
    // ======================================

    echo PHP_EOL;
    echo "===== UPDATE BOTH FIELDS =====" . PHP_EOL;

    $malayalam =
        'വളരെ രുചികരമായ വിഭവം 😊';

    checkTest(
        $model->update(
            (string) $ratingOne,
            (string) $userOne,
            [
                'rating' => '4',
                'review' => '  ' . $malayalam . '  '
            ]
        ),
        'Both fields updated successfully'
    );

    $record = $model->getById($ratingOne);

    checkTest(
        $record['rating'] === 4,
        'String rating normalised correctly'
    );

    checkTest(
        $record['review'] === $malayalam,
        'Malayalam review preserved and normalised'
    );

    // ======================================
    // PHASE 6 - CLEAR WRITTEN REVIEW
    // ======================================

    echo PHP_EOL;
    echo "===== CLEAR WRITTEN REVIEW =====" . PHP_EOL;

    $writtenBefore =
        $model->getWrittenReviewCount($recipeId);

    checkTest(
        $model->update(
            $ratingOne,
            $userOne,
            ['review' => null]
        ),
        'Explicit NULL review accepted'
    );

    $record = $model->getById($ratingOne);

    checkTest(
        $record['review'] === null,
        'Review cleared to SQL NULL'
    );

    checkTest(
        $record['rating'] === 4,
        'Rating preserved after clearing review'
    );

    checkTest(
        $model->getWrittenReviewCount($recipeId)
            === $writtenBefore - 1,
        'Written review count decreased'
    );

    checkTest(
        $model->update(
            $ratingOne,
            $userOne,
            ['review' => 'Restored review']
        ),
        'Written review restored'
    );

    checkTest(
        $model->update(
            $ratingOne,
            $userOne,
            ['review' => " \t\n "]
        ),
        'Whitespace review update accepted'
    );

    checkTest(
        $model->getById($ratingOne)['review']
            === null,
        'Whitespace review converted to NULL'
    );

    // ======================================
    // PHASE 7 - IDENTICAL UPDATE
    // ======================================

    echo PHP_EOL;
    echo "===== IDENTICAL UPDATE =====" . PHP_EOL;

    $before = $model->getById($ratingOne);

    // Ensure NOW() would produce a different
    // second if an unnecessary update occurred.

    sleep(2);

    checkTest(
        $model->update(
            $ratingOne,
            $userOne,
            [
                'rating' => 4,
                'review' => null
            ]
        ),
        'Identical update returns success'
    );

    $after = $model->getById($ratingOne);

    checkTest(
        $before === $after,
        'Identical update preserves entire record'
    );

    checkTest(
        $before['updated_at']
            === $after['updated_at'],
        'Identical update preserves timestamp'
    );

    // ======================================
    // PHASE 8 - OWNERSHIP PROTECTION
    // ======================================

    echo PHP_EOL;
    echo "===== OWNERSHIP PROTECTION =====" . PHP_EOL;

    checkTest(
        $model->update(
            $ratingOne,
            $userTwo,
            ['rating' => 1]
        ) === false,
        'Second user cannot update first user rating'
    );

    checkTest(
        $model->update(
            $ratingTwo,
            $userOne,
            ['review' => 'Unauthorised change']
        ) === false,
        'First user cannot update second user review'
    );

    checkTest(
        $model->getById($ratingOne) === $after,
        'First user rating remains unchanged'
    );

    checkTest(
        $model->getById($ratingTwo)
            === $otherOriginal,
        'Second user rating remains unchanged'
    );

    // ======================================
    // PHASE 9 - UPDATE BY USER AND RECIPE
    // ======================================

    echo PHP_EOL;
    echo "===== UPDATE BY USER AND RECIPE ====="
        . PHP_EOL;

    checkTest(
        $model->updateByUserAndRecipe(
            $userOne,
            $recipeId,
            [
                'rating' => 5,
                'review' => 'Final updated review'
            ]
        ),
        'Update using user and recipe successful'
    );

    $record = $model->getByUserAndRecipe(
        $userOne,
        $recipeId
    );

    checkTest(
        $record['rating'] === 5,
        'Pair update changes star rating'
    );

    checkTest(
        $record['review'] ===
            'Final updated review',
        'Pair update changes written review'
    );

    checkTest(
        $record['id'] === $ratingOne,
        'Original rating ID preserved'
    );

    // ======================================
    // PHASE 10 - INVALID UPDATE REQUESTS
    // ======================================

    echo PHP_EOL;
    echo "===== INVALID UPDATE REQUESTS ====="
        . PHP_EOL;

    $beforeInvalid =
        $model->getById($ratingOne);

    $invalidOperations = [

        'Invalid rating review ID' =>
            fn() => $model->update(
                0, $userOne, ['rating' => 5]
            ),

        'Invalid user ID' =>
            fn() => $model->update(
                $ratingOne, true, ['rating' => 5]
            ),

        'Empty update' =>
            fn() => $model->update(
                $ratingOne, $userOne, []
            ),

        'Invalid star rating' =>
            fn() => $model->update(
                $ratingOne, $userOne,
                ['rating' => 6]
            ),

        'Null star rating' =>
            fn() => $model->update(
                $ratingOne, $userOne,
                ['rating' => null]
            ),

        'Oversized review' =>
            fn() => $model->update(
                $ratingOne, $userOne,
                ['review' => str_repeat('A', 2001)]
            ),

        'Invalid review type' =>
            fn() => $model->update(
                $ratingOne, $userOne,
                ['review' => []]
            ),

        'Change owner' =>
            fn() => $model->update(
                $ratingOne, $userOne,
                ['user_id' => $userTwo]
            ),

        'Change recipe' =>
            fn() => $model->update(
                $ratingOne, $userOne,
                ['recipe_id' => $recipeId]
            ),

        'Change creation timestamp' =>
            fn() => $model->update(
                $ratingOne, $userOne,
                ['created_at' => '2026-01-01']
            ),

        'Change modification timestamp' =>
            fn() => $model->update(
                $ratingOne, $userOne,
                ['updated_at' => null]
            ),

        'Invalid pair update' =>
            fn() => $model->updateByUserAndRecipe(
                $userOne, $recipeId,
                ['rating' => 0]
            )
    ];

    foreach (
        $invalidOperations as $message => $operation
    ) {

        expectRejected(
            $operation,
            $message . ' rejected'
        );
    }

    checkTest(
        $model->getById($ratingOne)
            === $beforeInvalid,
        'Invalid requests did not modify record'
    );

    // ======================================
    // PHASE 11 - NONEXISTENT RECORDS
    // ======================================

    echo PHP_EOL;
    echo "===== NONEXISTENT RECORDS =====" . PHP_EOL;

    $missingId = 2147483647;

    while (
        $missingId > 0 &&
        $model->getById($missingId) !== null
    ) {
        $missingId--;
    }

    if ($missingId < 1) {

        throw new RuntimeException(
            'No unused rating ID available.'
        );
    }

    checkTest(
        $model->update(
            $missingId,
            $userOne,
            ['rating' => 5]
        ) === false,
        'Missing rating returns false'
    );

    $missingRecipeId = 2147483647;

    while (
        $missingRecipeId > 0 &&
        $model->recipeExists($missingRecipeId)
    ) {
        $missingRecipeId--;
    }

    if ($missingRecipeId < 1) {

        throw new RuntimeException(
            'No unused recipe ID available.'
        );
    }

    checkTest(
        $model->updateByUserAndRecipe(
            $userOne,
            $missingRecipeId,
            ['rating' => 5]
        ) === false,
        'Missing user-recipe pair returns false'
    );

    // ======================================
    // PHASE 12 - FINAL RECORD INTEGRITY
    // ======================================

    echo PHP_EOL;
    echo "===== FINAL RECORD INTEGRITY ====="
        . PHP_EOL;

    $finalRecord =
        $model->getById($ratingOne);

    checkTest(
        $finalRecord['id'] === $original['id'],
        'Original rating ID unchanged'
    );

    checkTest(
        $finalRecord['user_id']
            === $original['user_id'],
        'Original user ID unchanged'
    );

    checkTest(
        $finalRecord['recipe_id']
            === $original['recipe_id'],
        'Original recipe ID unchanged'
    );

    checkTest(
        $finalRecord['created_at']
            === $original['created_at'],
        'Original creation timestamp unchanged'
    );

    checkTest(
        $finalRecord['updated_at'] !== null,
        'Updated timestamp available'
    );

    checkTest(
        $model->countAll() ===
            (int) $initialCounts['total_ratings'] + 2,
        'Updates did not create duplicate records'
    );

    echo PHP_EOL;

    echo "Final updated rating:" . PHP_EOL;

    echo json_encode(
        $finalRecord,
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
    // PHASE 13 - AUTOMATIC CLEANUP
    // ======================================

    echo PHP_EOL;
    echo "===== AUTOMATIC CLEANUP =====" . PHP_EOL;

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

            foreach (
                $initialCounts as $key => $value
            ) {

                checkTest(
                    (int) $finalCounts[$key]
                        === (int) $value,

                    $key . ' preserved'
                );
            }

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

    19, // Update validation
    4,  // Test environment
    5,  // Rating-only update
    3,  // Review-only update
    3,  // Both fields
    7,  // Clear written review
    3,  // Identical update
    4,  // Ownership protection
    4,  // Update by pair
    13, // Invalid requests
    2,  // Nonexistent records
    6,  // Record integrity
    8   // Automatic cleanup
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

    echo "ALL RATING REVIEW UPDATE TESTS PASSED!"
        . PHP_EOL;

    exit(0);
}

echo PHP_EOL;

echo "RATING REVIEW UPDATE TESTS FAILED "
    . "OR INCOMPLETE." . PHP_EOL;

exit(1);