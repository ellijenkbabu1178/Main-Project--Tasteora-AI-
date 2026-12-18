<?php

if (PHP_SAPI !== 'cli') {

    http_response_code(403);

    exit('CLI access only.');
}

require_once __DIR__ .
    '/../backend/models/Favourite.php';

require_once __DIR__ .
    '/../backend/models/User.php';

$passed = 0;
$failed = 0;

$temporaryUsers = [];

$userModel = null;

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

        echo '[PASS] ' . $message . PHP_EOL;

    } else {

        $failed++;

        echo '[FAIL] ' . $message . PHP_EOL;
    }
}

// ==========================================
// EXPECT REJECTED OPERATION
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
    }
}

echo PHP_EOL;
echo "==========================================" . PHP_EOL;
echo "     TASTEORA AI FAVOURITE READ TEST       " . PHP_EOL;
echo "==========================================" . PHP_EOL;

try {

    $pdo = getDatabaseConnection();

    $favourite = new Favourite();

    $userModel = new User();

    $initialUsers = $userModel->countUsers();

    $initialFavourites = (int) $pdo->query("
        SELECT COUNT(*) FROM favourites
    ")->fetchColumn();

    // ======================================
    // PHASE 1 - TEST DATA
    // ======================================

    echo PHP_EOL;
    echo "===== TEST DATA =====" . PHP_EOL;

    $recipes = $pdo->query("
        SELECT *
        FROM recipes
        ORDER BY id
        LIMIT 3
    ")->fetchAll();

    if (count($recipes) < 3) {

        throw new RuntimeException(
            'At least three recipes are required.'
        );
    }

    $recipeOne = (int) $recipes[0]['id'];

    $recipeTwo = (int) $recipes[1]['id'];

    $recipeThree = (int) $recipes[2]['id'];

    $password = bin2hex(random_bytes(24));

    $userOne = $userModel->create([
        'name' => 'Favourite Read User One',
        'email' => 'favourite-read-one-' .
            bin2hex(random_bytes(8)) .
            '@example.com',
        'password' => $password,
        'confirm_password' => $password
    ]);

    $temporaryUsers[] = $userOne;

    $userTwo = $userModel->create([
        'name' => 'Favourite Read User Two',
        'email' => 'favourite-read-two-' .
            bin2hex(random_bytes(8)) .
            '@example.com',
        'password' => $password,
        'confirm_password' => $password
    ]);

    $temporaryUsers[] = $userTwo;

    checkTest(
        $userOne !== $userTwo,
        'Separate temporary users created'
    );

    checkTest(
        $favourite->getByUserId($userOne) === [],
        'New user has empty favourite collection'
    );

    checkTest(
        $favourite->getFavouriteRecipeIds($userOne)
            === [],
        'New user has empty recipe ID collection'
    );

    // ======================================
    // PHASE 2 - CREATE TEST FAVOURITES
    // ======================================

    echo PHP_EOL;
    echo "===== CREATE TEST FAVOURITES =====" . PHP_EOL;

    $firstId = $favourite->create([
        'user_id' => $userOne,
        'recipe_id' => $recipeOne
    ]);

    $secondId = $favourite->create([
        'user_id' => $userOne,
        'recipe_id' => $recipeTwo
    ]);

    $thirdId = $favourite->create([
        'user_id' => $userTwo,
        'recipe_id' => $recipeThree
    ]);

    checkTest(
        $firstId > 0 &&
        $secondId > 0 &&
        $thirdId > 0,
        'Three favourite records created'
    );

    // ======================================
    // PHASE 3 - RETRIEVE FAVOURITES
    // ======================================

    echo PHP_EOL;
    echo "===== RETRIEVE FAVOURITES =====" . PHP_EOL;

    $firstUserFavourites =
        $favourite->getByUserId($userOne);

    $secondUserFavourites =
        $favourite->getByUserId($userTwo);

    checkTest(
        count($firstUserFavourites) === 2,
        'First user has two saved recipes'
    );

    checkTest(
        count($secondUserFavourites) === 1,
        'Second user has one saved recipe'
    );

    checkTest(
        (int) $firstUserFavourites[0]['recipe_id']
            === $recipeTwo,
        'Most recently saved recipe appears first'
    );

    checkTest(
        (int) $firstUserFavourites[1]['recipe_id']
            === $recipeOne,
        'Older saved recipe appears second'
    );

    checkTest(
        (int) $firstUserFavourites[0]['favourite_id']
            === $secondId,
        'Correct favourite ID returned'
    );

    checkTest(
        !empty($firstUserFavourites[0]['saved_at']),
        'Saved timestamp returned'
    );

    // ======================================
    // PHASE 4 - RECIPE INFORMATION
    // ======================================

    echo PHP_EOL;
    echo "===== RECIPE INFORMATION =====" . PHP_EOL;

    $record = $firstUserFavourites[1];

    $originalRecipe = $recipes[0];

    $fields = [
        'title',
        'description',
        'prep_time',
        'cooking_time',
        'servings',
        'difficulty',
        'region',
        'category',
        'dietary_type',
        'image'
    ];

    foreach ($fields as $field) {

        checkTest(
            array_key_exists($field, $record) &&
            $record[$field] === $originalRecipe[$field],
            'Correct recipe ' . $field . ' returned'
        );
    }

    $expectedTotal =
        $originalRecipe['prep_time'] === null ||
        $originalRecipe['cooking_time'] === null
        ? null
        : (int) $originalRecipe['prep_time'] +
          (int) $originalRecipe['cooking_time'];

    $actualTotal = $record['total_time'] === null
        ? null
        : (int) $record['total_time'];

    checkTest(
        $actualTotal === $expectedTotal,
        'Total recipe duration calculated correctly'
    );

    checkTest(
        !array_key_exists('password', $record),
        'Password information is not exposed'
    );

    // ======================================
    // PHASE 5 - RECIPE ID COLLECTION
    // ======================================

    echo PHP_EOL;
    echo "===== RECIPE ID COLLECTION =====" . PHP_EOL;

    $firstIds =
        $favourite->getFavouriteRecipeIds($userOne);

    $secondIds =
        $favourite->getFavouriteRecipeIds($userTwo);

    checkTest(
        $firstIds === [$recipeTwo, $recipeOne],
        'First user receives correct recipe IDs'
    );

    checkTest(
        $secondIds === [$recipeThree],
        'Second user receives correct recipe IDs'
    );

    checkTest(
        is_int($firstIds[0]),
        'Recipe IDs returned as integers'
    );

    checkTest(
        $favourite->getFavouriteRecipeIds(
            (string) $userOne
        ) === $firstIds,
        'Numeric string user ID accepted'
    );

    // ======================================
    // PHASE 6 - DETAILED FAVOURITE
    // ======================================

    echo PHP_EOL;
    echo "===== DETAILED FAVOURITE =====" . PHP_EOL;

    $detail = $favourite->getDetailedFavourite(
        $userOne,
        $recipeOne
    );

    checkTest(
        $detail !== null,
        'Detailed favourite successfully retrieved'
    );

    checkTest(
        $detail['title'] === $originalRecipe['title'],
        'Detailed recipe title matches'
    );

    checkTest(
        $detail['instructions']
            === $originalRecipe['instructions'],
        'Complete cooking instructions returned'
    );

    checkTest(
        (int) $detail['favourite_id'] === $firstId,
        'Detailed favourite ID matches'
    );

    checkTest(
        $favourite->getDetailedFavourite(
            $userOne,
            $recipeThree
        ) === null,
        'Unsaved recipe returns null'
    );

    // ======================================
    // PHASE 7 - COLLECTION ISOLATION
    // ======================================

    echo PHP_EOL;
    echo "===== COLLECTION ISOLATION =====" . PHP_EOL;

    checkTest(
        !in_array($recipeThree, $firstIds, true),
        'First collection excludes second user recipe'
    );

    checkTest(
        !in_array($recipeOne, $secondIds, true),
        'Second collection excludes first user recipe'
    );

    checkTest(
        $favourite->getDetailedFavourite(
            $userTwo,
            $recipeOne
        ) === null,
        'Other user favourite not returned for this pair'
    );

    checkTest(
        $favourite->countByUser($userOne)
            === count($firstUserFavourites),
        'Retrieved collection matches favourite count'
    );

    // ======================================
    // PHASE 8 - INPUT VALIDATION
    // ======================================

    echo PHP_EOL;
    echo "===== INPUT VALIDATION =====" . PHP_EOL;

    expectRejected(
        fn() => $favourite->getByUserId(0),
        'Zero user ID rejected'
    );

    expectRejected(
        fn() => $favourite->getByUserId([]),
        'Malformed user ID rejected'
    );

    expectRejected(
        fn() => $favourite->getFavouriteRecipeIds(-1),
        'Negative user ID rejected'
    );

    expectRejected(
        fn() => $favourite->getFavouriteRecipeIds(true),
        'Boolean user ID rejected'
    );

    expectRejected(
        fn() => $favourite->getDetailedFavourite(
            $userOne,
            0
        ),
        'Invalid detailed recipe ID rejected'
    );

    expectRejected(
        fn() => $favourite->getDetailedFavourite(
            '1 OR 1=1',
            $recipeOne
        ),
        'SQL-like input rejected'
    );

    // ======================================
    // DISPLAY SAMPLE RESULT
    // ======================================

    echo PHP_EOL;
    echo "===== SAMPLE FAVOURITE COLLECTION =====" . PHP_EOL;

    echo json_encode(
        $firstUserFavourites,
        JSON_PRETTY_PRINT |
        JSON_UNESCAPED_UNICODE |
        JSON_THROW_ON_ERROR
    );

    echo PHP_EOL;

} catch (Throwable $e) {

    $failed++;

    echo '[ERROR] ' .
        $e->getMessage() . PHP_EOL;

} finally {

    // ======================================
    // PHASE 9 - CLEANUP
    // ======================================

    echo PHP_EOL;
    echo "===== CLEANUP =====" . PHP_EOL;

    if ($userModel !== null) {

        foreach ($temporaryUsers as $userId) {

            try {

                $userModel->delete($userId);

                checkTest(
                    $userModel->getById($userId)
                        === null,
                    'Temporary user removed'
                );

                checkTest(
                    $favourite->countByUser($userId)
                        === 0,
                    'Temporary favourites removed'
                );

            } catch (Throwable $e) {

                $failed++;

                echo '[CLEANUP ERROR] ' .
                    $e->getMessage() . PHP_EOL;
            }
        }

        try {

            if (isset($initialUsers)) {

                checkTest(
                    $userModel->countUsers()
                        === $initialUsers,
                    'Original user count preserved'
                );
            }

            if (isset($initialFavourites)) {

                $finalFavourites = (int) $pdo->query("
                    SELECT COUNT(*) FROM favourites
                ")->fetchColumn();

                checkTest(
                    $finalFavourites === $initialFavourites,
                    'Original favourite count preserved'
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

echo PHP_EOL;
echo "==========================================" . PHP_EOL;
echo "              TEST SUMMARY               " . PHP_EOL;
echo "==========================================" . PHP_EOL;

echo "Total tests: " .
    ($passed + $failed) . PHP_EOL;

echo "Passed: " .
    $passed . PHP_EOL;

echo "Failed: " .
    $failed . PHP_EOL;

$expectedTests = array_sum([
    3,  // Test data
    1,  // Create favourites
    6,  // Retrieve favourites
    12, // Recipe information
    4,  // Recipe ID collection
    5,  // Detailed favourite
    4,  // Collection isolation
    6,  // Input validation
    6   // Cleanup
]);

if ($failed === 0 && $passed === $expectedTests) {

    echo PHP_EOL;
    echo "ALL FAVOURITE READ TESTS PASSED!" .
        PHP_EOL;

    exit(0);
}

echo PHP_EOL;
echo "FAVOURITE READ TESTS FAILED OR INCOMPLETE." .
    PHP_EOL;

exit(1);