<?php

if (PHP_SAPI !== 'cli') {

    http_response_code(403);

    exit('CLI access only.');
}

require_once __DIR__ .
    '/../backend/validators/RatingReviewValidator.php';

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

        echo '[PASS] ' .
            $message . PHP_EOL;

    } else {

        $failed++;

        echo '[FAIL] ' .
            $message . PHP_EOL;
    }
}

// ==========================================
// EXPECT VALIDATION EXCEPTION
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

echo "==========================================" .
    PHP_EOL;

echo " TASTEORA AI RATING AND REVIEW VALIDATOR " .
    PHP_EOL;

echo "==========================================" .
    PHP_EOL;

// ==========================================
// PHASE 1 - VALID COMPLETE RECORDS
// ==========================================

echo PHP_EOL;
echo "===== VALID RECORDS =====" . PHP_EOL;

$validRecord = [
    'user_id' => 1,
    'recipe_id' => 1,
    'rating' => 5,
    'review' => 'Excellent recipe!'
];

checkTest(
    RatingReviewValidator::validate(
        $validRecord
    ) === [],
    'Complete valid record accepted'
);

checkTest(
    RatingReviewValidator::validate([
        'user_id' => 1,
        'recipe_id' => 1,
        'rating' => 4
    ]) === [],
    'Rating without review accepted'
);

checkTest(
    RatingReviewValidator::validate([
        'user_id' => '1',
        'recipe_id' => '2',
        'rating' => '5',
        'review' => null
    ]) === [],
    'Numeric strings accepted'
);

checkTest(
    RatingReviewValidator::validate([
        'user_id' => 1,
        'recipe_id' => 2,
        'rating' => 5,
        'review' => 'വളരെ രുചികരമായ വിഭവം'
    ]) === [],
    'Malayalam review accepted'
);

// ==========================================
// PHASE 2 - VALID ID TESTS
// ==========================================

echo PHP_EOL;
echo "===== VALID IDS =====" . PHP_EOL;

$validIds = [
    1,
    100,
    2147483647,
    '1',
    '100',
    '2147483647'
];

foreach ($validIds as $id) {

    checkTest(
        RatingReviewValidator::validateUserId(
            $id
        ) === null &&

        RatingReviewValidator::validateRecipeId(
            $id
        ) === null &&

        RatingReviewValidator
            ::validateRatingReviewId(
                $id
            ) === null,

        'Valid ID accepted: ' .
            var_export($id, true)
    );
}

// ==========================================
// PHASE 3 - INVALID ID TESTS
// ==========================================

echo PHP_EOL;
echo "===== INVALID IDS =====" . PHP_EOL;

$invalidIds = [
    0,
    -1,
    2147483648,
    '2147483648',
    '0',
    '-1',
    '01',
    '+1',
    ' 1',
    '1 ',
    '1.5',
    1.5,
    1.0,
    true,
    false,
    null,
    [],
    new stdClass(),
    '',
    '1 OR 1=1'
];

foreach ($invalidIds as $index => $id) {

    checkTest(
        RatingReviewValidator::validateUserId(
            $id
        ) !== null &&

        RatingReviewValidator::validateRecipeId(
            $id
        ) !== null &&

        RatingReviewValidator
            ::validateRatingReviewId(
                $id
            ) !== null,

        'Invalid ID rejected: case ' .
            ($index + 1)
    );
}

// ==========================================
// PHASE 4 - VALID STAR RATINGS
// ==========================================

echo PHP_EOL;
echo "===== VALID RATINGS =====" . PHP_EOL;

foreach (range(1, 5) as $rating) {

    checkTest(
        RatingReviewValidator::validateRating(
            $rating
        ) === null,
        'Integer rating accepted: ' . $rating
    );

    checkTest(
        RatingReviewValidator::validateRating(
            (string) $rating
        ) === null,
        'String rating accepted: ' . $rating
    );
}

// ==========================================
// PHASE 5 - INVALID STAR RATINGS
// ==========================================

echo PHP_EOL;
echo "===== INVALID RATINGS =====" . PHP_EOL;

$invalidRatings = [
    0,
    6,
    -1,
    100,
    4.5,
    5.0,
    '4.5',
    '5.0',
    '05',
    '+5',
    ' 5',
    '5 ',
    '5e0',
    true,
    false,
    null,
    [],
    new stdClass(),
    '',
    'excellent'
];

foreach (
    $invalidRatings as $index => $rating
) {

    checkTest(
        RatingReviewValidator::validateRating(
            $rating
        ) !== null,
        'Invalid rating rejected: case ' .
            ($index + 1)
    );
}

// ==========================================
// PHASE 6 - VALID WRITTEN REVIEWS
// ==========================================

echo PHP_EOL;
echo "===== VALID REVIEWS =====" . PHP_EOL;

$validReviews = [

    'Null review' => null,

    'Empty review' => '',

    'Whitespace review' => '   ',

    'English review' =>
        'Very tasty and easy to prepare.',

    'Malayalam review' =>
        'വളരെ നല്ല വിഭവം',

    'Mixed language review' =>
        'Excellent പുട്ട് recipe!',

    'Emoji review' =>
        'Excellent recipe! 😊',

    'Multiline review' =>
        "Easy preparation.\nExcellent taste.",

    'Review containing tabs' =>
        "Taste:\tExcellent",

    'Maximum English length' =>
        str_repeat('A', 2000),

    'Maximum Unicode length' =>
        str_repeat('ക', 2000),

    'Maximum emoji length' =>
        str_repeat('😊', 2000)
];

foreach (
    $validReviews as $message => $review
) {

    checkTest(
        RatingReviewValidator::validateReview(
            $review
        ) === null,
        $message . ' accepted'
    );
}

// ==========================================
// PHASE 7 - INVALID WRITTEN REVIEWS
// ==========================================

echo PHP_EOL;
echo "===== INVALID REVIEWS =====" . PHP_EOL;

$invalidReviews = [

    'Oversized English review' =>
        str_repeat('A', 2001),

    'Oversized Malayalam review' =>
        str_repeat('ക', 2001),

    'Oversized emoji review' =>
        str_repeat('😊', 2001),

    'Integer review' => 123,

    'Boolean review' => true,

    'Array review' => [],

    'Object review' => new stdClass(),

    'Null byte inside review' =>
        "Excellent\0recipe",

    'Control character inside review' =>
        "Excellent\x01recipe",

    'Invalid UTF-8 review' =>
        "\xC3\x28"
];

foreach (
    $invalidReviews as $message => $review
) {

    checkTest(
        RatingReviewValidator::validateReview(
            $review
        ) !== null,
        $message . ' rejected'
    );
}

// ==========================================
// PHASE 8 - REQUIRED FIELDS
// ==========================================

echo PHP_EOL;
echo "===== REQUIRED FIELDS =====" . PHP_EOL;

$errors = RatingReviewValidator::validate([]);

checkTest(
    isset($errors['user_id']),
    'Missing user ID rejected'
);

checkTest(
    isset($errors['recipe_id']),
    'Missing recipe ID rejected'
);

checkTest(
    isset($errors['rating']),
    'Missing rating rejected'
);

checkTest(
    !isset($errors['review']),
    'Missing optional review accepted'
);

// ==========================================
// PHASE 9 - UNAUTHORISED FIELDS
// ==========================================

echo PHP_EOL;
echo "===== UNAUTHORISED FIELDS =====" . PHP_EOL;

$unsupportedFields = [
    'id',
    'role',
    'password',
    'created_at',
    'updated_at',
    'average_rating',
    'is_admin'
];

foreach ($unsupportedFields as $field) {

    $data = $validRecord;

    $data[$field] = 'unexpected';

    $errors =
        RatingReviewValidator::validate(
            $data
        );

    checkTest(
        isset($errors[$field]),
        'Unsupported field rejected: ' . $field
    );
}

// ==========================================
// PHASE 10 - NORMALISATION
// ==========================================

echo PHP_EOL;
echo "===== NORMALISATION =====" . PHP_EOL;

checkTest(
    RatingReviewValidator::normaliseRating(
        '5'
    ) === 5,
    'String rating converted to integer'
);

checkTest(
    RatingReviewValidator::normaliseRating(
        3
    ) === 3,
    'Integer rating preserved'
);

checkTest(
    RatingReviewValidator::normaliseReview(
        null
    ) === null,
    'Null review preserved'
);

checkTest(
    RatingReviewValidator::normaliseReview(
        ''
    ) === null,
    'Empty review converted to null'
);

checkTest(
    RatingReviewValidator::normaliseReview(
        " \t\n "
    ) === null,
    'Whitespace review converted to null'
);

checkTest(
    RatingReviewValidator::normaliseReview(
        '  Excellent recipe!  '
    ) === 'Excellent recipe!',
    'Surrounding whitespace removed'
);

checkTest(
    RatingReviewValidator::normaliseReview(
        "First line\r\nSecond line"
    ) === "First line\nSecond line",
    'Windows line endings normalised'
);

checkTest(
    RatingReviewValidator::normaliseReview(
        '  വളരെ നല്ല വിഭവം  '
    ) === 'വളരെ നല്ല വിഭവം',
    'Malayalam review normalised correctly'
);

expectRejected(
    fn() =>
        RatingReviewValidator::normaliseRating(
            6
        ),
    'Invalid rating cannot be normalised'
);

expectRejected(
    fn() =>
        RatingReviewValidator::normaliseReview(
            str_repeat('A', 2001)
        ),
    'Oversized review cannot be normalised'
);

// ==========================================
// PHASE 11 - VALIDATION LIMITS
// ==========================================

echo PHP_EOL;
echo "===== VALIDATION LIMITS =====" . PHP_EOL;

$limits = RatingReviewValidator::getLimits();

checkTest(
    $limits['min_rating'] === 1,
    'Minimum rating is one'
);

checkTest(
    $limits['max_rating'] === 5,
    'Maximum rating is five'
);

checkTest(
    $limits['max_review_length'] === 2000,
    'Review limit is 2000 characters'
);

// ==========================================
// TEST SUMMARY
// ==========================================

$expectedTests = array_sum([
    4,  // Valid records
    6,  // Valid IDs
    20, // Invalid IDs
    10, // Valid ratings
    20, // Invalid ratings
    12, // Valid reviews
    10, // Invalid reviews
    4,  // Required fields
    7,  // Unauthorised fields
    10, // Normalisation
    3   // Validation limits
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

    echo "ALL RATING REVIEW VALIDATOR TESTS PASSED!"
        . PHP_EOL;

    exit(0);
}

echo PHP_EOL;

echo "RATING REVIEW VALIDATOR TESTS FAILED "
    . "OR INCOMPLETE." . PHP_EOL;

exit(1);