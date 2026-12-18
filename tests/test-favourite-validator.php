<?php

require_once __DIR__ .
    '/../backend/validators/FavouriteValidator.php';

if (PHP_SAPI !== 'cli') {

    http_response_code(403);

    exit('CLI access only.');
}

$passed = 0;
$failed = 0;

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

echo PHP_EOL;

echo "==========================================" . PHP_EOL;
echo "     TASTEORA AI FAVOURITE VALIDATOR       " . PHP_EOL;
echo "==========================================" . PHP_EOL;

// ==========================================
// PHASE 1 - VALID INPUT
// ==========================================

echo PHP_EOL;
echo "===== PHASE 1: VALID INPUT =====" . PHP_EOL;

checkTest(
    FavouriteValidator::validate([
        'user_id' => 1,
        'recipe_id' => 5
    ]) === [],
    'Valid integer IDs accepted'
);

checkTest(
    FavouriteValidator::validate([
        'user_id' => '1',
        'recipe_id' => '5'
    ]) === [],
    'Valid numeric strings accepted'
);

checkTest(
    FavouriteValidator::validate([
        'user_id' => 1,
        'recipe_id' => '5'
    ]) === [],
    'Mixed valid ID types accepted'
);

checkTest(
    FavouriteValidator::validate([
        'user_id' => 2147483647,
        'recipe_id' => 2147483647
    ]) === [],
    'Maximum valid integer accepted'
);

// ==========================================
// PHASE 2 - INVALID USER IDs
// ==========================================

echo PHP_EOL;
echo "===== PHASE 2: INVALID USER IDs =====" . PHP_EOL;

$invalidIds = [

    ['value' => 0, 'label' => 'Zero'],

    ['value' => -1, 'label' => 'Negative integer'],

    ['value' => 1.5, 'label' => 'Decimal number'],

    ['value' => 1.0, 'label' => 'Float number'],

    ['value' => '', 'label' => 'Empty string'],

    ['value' => null, 'label' => 'Null value'],

    ['value' => 'abc', 'label' => 'Alphabetic string'],

    ['value' => '5abc', 'label' => 'Mixed string'],

    ['value' => [], 'label' => 'Array'],

    ['value' => true, 'label' => 'Boolean true'],

    ['value' => false, 'label' => 'Boolean false'],

    ['value' => 2147483648, 'label' => 'Oversized integer'],

    ['value' => '1.5', 'label' => 'Decimal string'],

    ['value' => '1e3', 'label' => 'Scientific notation'],

    ['value' => ' 5 ', 'label' => 'Whitespace string'],

    ['value' => '05', 'label' => 'Leading zero'],

    ['value' => '+5', 'label' => 'Signed string'],

    ['value' => '1 OR 1=1', 'label' => 'SQL-like input']
];

foreach ($invalidIds as $test) {

    checkTest(
        FavouriteValidator::validateUserId(
            $test['value']
        ) !== null,

        $test['label'] . ' user ID rejected'
    );
}

// ==========================================
// PHASE 3 - INVALID RECIPE IDs
// ==========================================

echo PHP_EOL;
echo "===== PHASE 3: INVALID RECIPE IDs =====" . PHP_EOL;

foreach ($invalidIds as $test) {

    checkTest(
        FavouriteValidator::validateRecipeId(
            $test['value']
        ) !== null,

        $test['label'] . ' recipe ID rejected'
    );
}

// ==========================================
// PHASE 4 - MISSING FIELDS
// ==========================================

echo PHP_EOL;
echo "===== PHASE 4: MISSING FIELDS =====" . PHP_EOL;

$errors = FavouriteValidator::validate([]);

checkTest(
    isset($errors['user_id']),
    'Missing user ID rejected'
);

checkTest(
    isset($errors['recipe_id']),
    'Missing recipe ID rejected'
);

checkTest(
    count($errors) === 2,
    'Both missing fields reported'
);

$errors = FavouriteValidator::validate([
    'user_id' => 1
]);

checkTest(
    !isset($errors['user_id']) &&
    isset($errors['recipe_id']),
    'Only missing recipe ID reported'
);

$errors = FavouriteValidator::validate([
    'recipe_id' => 5
]);

checkTest(
    isset($errors['user_id']) &&
    !isset($errors['recipe_id']),
    'Only missing user ID reported'
);

// ==========================================
// PHASE 5 - UNEXPECTED FIELDS
// ==========================================

echo PHP_EOL;
echo "===== PHASE 5: FIELD PROTECTION =====" . PHP_EOL;

$unexpectedFields = [
    'id',
    'role',
    'created_at',
    'password'
];

foreach ($unexpectedFields as $field) {

    $errors = FavouriteValidator::validate([
        'user_id' => 1,
        'recipe_id' => 5,
        $field => 'unexpected value'
    ]);

    checkTest(
        isset($errors[$field]),
        'Unexpected field ' . $field . ' rejected'
    );
}

// ==========================================
// PHASE 6 - FAVOURITE RECORD ID
// ==========================================

echo PHP_EOL;
echo "===== PHASE 6: FAVOURITE ID =====" . PHP_EOL;

checkTest(
    FavouriteValidator::validateFavouriteId(1)
        === null,
    'Valid favourite ID accepted'
);

checkTest(
    FavouriteValidator::validateFavouriteId('10')
        === null,
    'Numeric string favourite ID accepted'
);

checkTest(
    FavouriteValidator::validateFavouriteId(0)
        !== null,
    'Zero favourite ID rejected'
);

checkTest(
    FavouriteValidator::validateFavouriteId(-5)
        !== null,
    'Negative favourite ID rejected'
);

checkTest(
    FavouriteValidator::validateFavouriteId(null)
        !== null,
    'Missing favourite ID rejected'
);

checkTest(
    FavouriteValidator::validateFavouriteId([])
        !== null,
    'Malformed favourite ID rejected'
);

// ==========================================
// PHASE 7 - INDIVIDUAL VALIDATION
// ==========================================

echo PHP_EOL;
echo "===== PHASE 7: INDIVIDUAL VALIDATION =====" . PHP_EOL;

checkTest(
    FavouriteValidator::validateUserId(1)
        === null,
    'Individual user ID validation successful'
);

checkTest(
    FavouriteValidator::validateRecipeId(5)
        === null,
    'Individual recipe ID validation successful'
);

// ==========================================
// DISPLAY TEST SUMMARY
// ==========================================

echo PHP_EOL;

echo "==========================================" . PHP_EOL;
echo "              TEST SUMMARY                " . PHP_EOL;
echo "==========================================" . PHP_EOL;

echo "Total tests: " .
    ($passed + $failed) . PHP_EOL;

echo "Passed: " .
    $passed . PHP_EOL;

echo "Failed: " .
    $failed . PHP_EOL;

if ($failed === 0 && $passed === 57) {

    echo PHP_EOL;

    echo "ALL FAVOURITE VALIDATOR TESTS PASSED!" .
        PHP_EOL;

    exit(0);
}

echo PHP_EOL;

echo "FAVOURITE VALIDATOR TESTS FAILED OR INCOMPLETE." .
    PHP_EOL;

exit(1);