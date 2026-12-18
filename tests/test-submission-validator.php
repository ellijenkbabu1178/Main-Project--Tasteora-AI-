<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../backend/validators/RecipeSubmissionValidator.php';

$passed = 0;
$failed = 0;

function checkTest(bool $condition, string $message): void
{
    global $passed, $failed;

    if ($condition) {
        $passed++;
        echo "[PASS] $message" . PHP_EOL;
    } else {
        $failed++;
        echo "[FAIL] $message" . PHP_EOL;
    }
}

echo "==========================================" . PHP_EOL;
echo " TASTEORA AI SUBMISSION VALIDATOR TEST" . PHP_EOL;
echo "==========================================" . PHP_EOL;

$valid = [
    'user_id' => 1,
    'title' => 'Kerala Puttu',
    'description' => 'Traditional Kerala breakfast.',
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
    'instructions' => 'Mix ingredients and steam.',
    'prep_time' => 15,
    'cooking_time' => 20,
    'servings' => 4,
    'difficulty' => 'Easy',
    'region' => 'Kerala',
    'category' => 'Breakfast',
    'dietary_type' => 'Vegan',
    'image' => 'kerala-puttu.jpg'
];

echo PHP_EOL . "===== VALID SUBMISSIONS =====" . PHP_EOL;

checkTest(
    RecipeSubmissionValidator::validate($valid) === [],
    'Complete submission accepted'
);

$minimum = [
    'user_id' => 1,
    'title' => 'Puttu',
    'ingredients' => $valid['ingredients'],
    'instructions' => 'Steam until cooked.'
];

checkTest(
    RecipeSubmissionValidator::validate($minimum) === [],
    'Minimum required submission accepted'
);

$malayalam = array_replace($valid, [
    'title' => 'കേരള പുട്ട്',
    'instructions' => 'അരിപ്പൊടിയും തേങ്ങയും ചേർത്ത് വേവിക്കുക.'
]);

checkTest(
    RecipeSubmissionValidator::validate($malayalam) === [],
    'Malayalam submission accepted'
);

checkTest(
    RecipeSubmissionValidator::validate(
        array_replace($valid, ['user_id' => '1'])
    ) === [],
    'Numeric string ID accepted'
);

checkTest(
    RecipeSubmissionValidator::validate(
        array_replace($valid, ['image' => null])
    ) === [],
    'Optional image accepted'
);

echo PHP_EOL . "===== REQUIRED FIELDS =====" . PHP_EOL;

foreach ([
    'user_id',
    'title',
    'ingredients',
    'instructions'
] as $field) {

    $data = $valid;

    unset($data[$field]);

    checkTest(
        isset(
            RecipeSubmissionValidator::validate($data)[$field]
        ),
        "Missing $field rejected"
    );
}

echo PHP_EOL . "===== INVALID VALUES =====" . PHP_EOL;

$invalidCases = [
    ['user_id', 0],
    ['user_id', -1],
    ['user_id', true],
    ['user_id', '1 OR 1=1'],
    ['user_id', 2147483648],

    ['title', ''],
    ['title', ' '],
    ['title', 'A'],
    ['title', str_repeat('A', 201)],
    ['title', 123],

    ['description', str_repeat('A', 5001)],

    ['instructions', ''],
    ['instructions', str_repeat('A', 20001)],

    ['prep_time', -1],
    ['prep_time', 1441],
    ['prep_time', 1.5],

    ['cooking_time', -1],
    ['cooking_time', true],

    ['servings', 0],
    ['servings', 101],

    ['difficulty', 'Expert'],
    ['dietary_type', 'Unknown'],

    ['region', str_repeat('A', 101)],
    ['category', str_repeat('A', 101)],

    ['image', '../secret.php'],
    ['image', 'photo.php'],
    ['image', 'https://example.com/photo.jpg'],
    ['image', 'photo.svg']
];

foreach ($invalidCases as $index => $case) {

    [$field, $value] = $case;

    $data = array_replace(
        $valid,
        [$field => $value]
    );

    checkTest(
        isset(
            RecipeSubmissionValidator::validate($data)[$field]
        ),
        "Invalid $field rejected: case " . ($index + 1)
    );
}

echo PHP_EOL . "===== INGREDIENT VALIDATION =====" . PHP_EOL;

$invalidIngredients = [
    [],
    'Rice Flour, Coconut',
    [123],
    [['quantity' => '2']],
    [['name' => 'Rice Flour']],
    [['name' => '', 'quantity' => '2']],
    [['name' => 'Rice Flour', 'quantity' => '']],
    [['name' => 'Rice Flour', 'quantity' => 2]],
    [['name' => 'Rice Flour', 'quantity' => '2', 'unit' => []]],
    [
        ['name' => 'Coconut', 'quantity' => '1'],
        ['name' => ' coconut ', 'quantity' => '2']
    ],
    [
        [
            'name' => 'Coconut',
            'quantity' => '1',
            'role' => 'admin'
        ]
    ],
    array_fill(
        0,
        101,
        ['name' => 'Ingredient', 'quantity' => '1']
    )
];

foreach ($invalidIngredients as $index => $ingredients) {

    checkTest(
        RecipeSubmissionValidator::validateIngredients(
            $ingredients
        ) !== null,
        'Invalid ingredients rejected: case ' . ($index + 1)
    );
}

checkTest(
    RecipeSubmissionValidator::validateIngredients([
        [
            'name' => 'Water',
            'quantity' => 'As needed',
            'unit' => null
        ]
    ]) === null,
    'Flexible ingredient quantity accepted'
);

checkTest(
    RecipeSubmissionValidator::validateIngredients([
        [
            'name' => 'തേങ്ങ',
            'quantity' => '1/2',
            'unit' => 'cup'
        ]
    ]) === null,
    'Malayalam ingredient accepted'
);

echo PHP_EOL . "===== PROTECTED FIELDS =====" . PHP_EOL;

foreach ([
    'id',
    'status',
    'reviewed_by',
    'reviewed_at',
    'rejection_reason',
    'published_recipe_id',
    'submitted_at',
    'role'
] as $field) {

    $data = array_replace(
        $valid,
        [$field => 'Unauthorised value']
    );

    checkTest(
        isset(
            RecipeSubmissionValidator::validate($data)[$field]
        ),
        "Protected field rejected: $field"
    );
}

echo PHP_EOL . "===== NORMALISATION =====" . PHP_EOL;

$normalised = RecipeSubmissionValidator::normalise(
    array_replace($valid, [
        'user_id' => '1',
        'title' => '  Kerala Puttu  ',
        'prep_time' => '15',
        'description' => '   ',
        'ingredients' => [
            [
                'name' => ' Coconut ',
                'quantity' => ' 1/2 ',
                'unit' => ' cup '
            ]
        ]
    ])
);

checkTest(
    $normalised['user_id'] === 1,
    'User ID converted to integer'
);

checkTest(
    $normalised['title'] === 'Kerala Puttu',
    'Title whitespace removed'
);

checkTest(
    $normalised['prep_time'] === 15,
    'Preparation time converted to integer'
);

checkTest(
    $normalised['description'] === null,
    'Empty optional description converted to NULL'
);

checkTest(
    $normalised['ingredients'][0]['name'] === 'Coconut',
    'Ingredient name normalised'
);

checkTest(
    $normalised['ingredients'][0]['quantity'] === '1/2',
    'Ingredient quantity normalised'
);

checkTest(
    $normalised['ingredients'][0]['unit'] === 'cup',
    'Ingredient unit normalised'
);

checkTest(
    RecipeSubmissionValidator::normalise($minimum)
        ['difficulty'] === 'Easy',
    'Default difficulty applied'
);

echo PHP_EOL . "===== UPDATE VALIDATION =====" . PHP_EOL;

checkTest(
    RecipeSubmissionValidator::validateUpdate([
        'title' => 'Updated Puttu'
    ]) === [],
    'Valid partial update accepted'
);

checkTest(
    RecipeSubmissionValidator::validateUpdate([]) !== [],
    'Empty update rejected'
);

checkTest(
    RecipeSubmissionValidator::validateUpdate([
        'user_id' => 2
    ]) !== [],
    'Ownership change rejected'
);

checkTest(
    RecipeSubmissionValidator::validateUpdate([
        'status' => 'Approved'
    ]) !== [],
    'Status manipulation rejected'
);

checkTest(
    RecipeSubmissionValidator::validateUpdate([
        'title' => ''
    ]) !== [],
    'Invalid title update rejected'
);

checkTest(
    RecipeSubmissionValidator::validateUpdate([
        'ingredients' => []
    ]) !== [],
    'Empty ingredient update rejected'
);

echo PHP_EOL . "===== MODERATION VALIDATION =====" . PHP_EOL;

foreach (['Pending', 'Approved', 'Rejected'] as $status) {

    checkTest(
        RecipeSubmissionValidator::validateStatus(
            $status
        ) === null,
        "Valid status accepted: $status"
    );
}

checkTest(
    RecipeSubmissionValidator::validateStatus(
        'Published'
    ) !== null,
    'Invalid status rejected'
);

checkTest(
    RecipeSubmissionValidator::validateRejectionReason(
        'Please provide complete cooking instructions.'
    ) === null,
    'Valid rejection reason accepted'
);

checkTest(
    RecipeSubmissionValidator::validateRejectionReason(
        ''
    ) !== null,
    'Empty rejection reason rejected'
);

checkTest(
    RecipeSubmissionValidator::validateRejectionReason(
        str_repeat('A', 2001)
    ) !== null,
    'Oversized rejection reason rejected'
);

echo PHP_EOL;
echo "==========================================" . PHP_EOL;
echo "              TEST SUMMARY" . PHP_EOL;
echo "==========================================" . PHP_EOL;

echo "Total tests: " . ($passed + $failed) . PHP_EOL;
echo "Passed: $passed" . PHP_EOL;
echo "Failed: $failed" . PHP_EOL;

if ($failed === 0 && $passed === 80) {
    echo PHP_EOL;
    echo "ALL SUBMISSION VALIDATOR TESTS PASSED!" . PHP_EOL;
    exit(0);
}

echo "SUBMISSION VALIDATOR TESTS FAILED." . PHP_EOL;

exit(1);
