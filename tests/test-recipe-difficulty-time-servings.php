<?php

declare(strict_types=1);

require_once __DIR__ .
    '/../backend/models/RecipeSearch.php';

if (PHP_SAPI !== 'cli') {
    exit('CLI execution only.');
}

$passed = 0;
$failed = 0;

function check(string $label, bool $condition): void
{
    global $passed, $failed;

    if ($condition) {

        echo "[PASS] {$label}" . PHP_EOL;

        $passed++;

    } else {

        echo "[FAIL] {$label}" . PHP_EOL;

        $failed++;
    }
}

function getRecipeIds(array $result): array
{
    $ids = array_map(
        'intval',
        array_column($result['records'], 'id')
    );

    sort($ids, SORT_NUMERIC);

    return $ids;
}

function verifyFilter(
    RecipeSearch $search,
    PDO $pdo,
    string $label,
    array $filters,
    string $condition,
    array $parameters = []
): void {
    /*
     * SQL conditions are supplied by this test file,
     * never by an external user.
     */

    $statement = $pdo->prepare(
        "SELECT id
         FROM recipes
         WHERE {$condition}
         ORDER BY id ASC"
    );

    foreach ($parameters as $name => $value) {

        $statement->bindValue(
            ':' . $name,
            $value,
            is_int($value)
                ? PDO::PARAM_INT
                : PDO::PARAM_STR
        );
    }

    $statement->execute();

    $expectedIds = array_map(
        'intval',
        $statement->fetchAll(PDO::FETCH_COLUMN)
    );

    $result = $search->search(
        array_merge(
            $filters,
            ['limit' => 100]
        )
    );

    check(
        "{$label}: correct recipe IDs",
        getRecipeIds($result) === $expectedIds
    );

    check(
        "{$label}: correct result count",
        $result['pagination']['total_records'] ===
        count($expectedIds)
    );

    check(
        "{$label}: count method agrees",
        $search->countMatching($filters) ===
        count($expectedIds)
    );

    echo "  Matching recipes: " .
        count($expectedIds) . PHP_EOL;
}

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "TASTEORA AI - DIFFICULTY AND TIME TESTS" . PHP_EOL;
echo "========================================" . PHP_EOL;

$pdo = getDatabaseConnection();

$search = new RecipeSearch();

$initialCount = $search->countMatching();

if ($initialCount > 100) {

    throw new RuntimeException(
        'This test suite requires a maximum of 100 recipes.'
    );
}

/*
|--------------------------------------------------------------------------
| 1. Difficulty Filtering
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "1. DIFFICULTY FILTERING" . PHP_EOL;

foreach (['Easy', 'Medium', 'Hard'] as $difficulty) {

    verifyFilter(
        $search,
        $pdo,
        "Difficulty: {$difficulty}",
        ['difficulty' => $difficulty],
        'difficulty = :difficulty',
        ['difficulty' => $difficulty]
    );
}

/*
|--------------------------------------------------------------------------
| 2. Preparation Time Filtering
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "2. PREPARATION TIME" . PHP_EOL;

foreach ([0, 5, 10, 15, 30, 60, 1440] as $minutes) {

    verifyFilter(
        $search,
        $pdo,
        "Maximum preparation time: {$minutes}",
        ['max_prep_time' => $minutes],
        'prep_time <= :minutes',
        ['minutes' => $minutes]
    );
}

/*
|--------------------------------------------------------------------------
| 3. Cooking Time Filtering
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "3. COOKING TIME" . PHP_EOL;

foreach ([0, 10, 20, 30, 60, 120, 1440] as $minutes) {

    verifyFilter(
        $search,
        $pdo,
        "Maximum cooking time: {$minutes}",
        ['max_cooking_time' => $minutes],
        'cooking_time <= :minutes',
        ['minutes' => $minutes]
    );
}

/*
|--------------------------------------------------------------------------
| 4. Total Time Filtering
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "4. TOTAL TIME" . PHP_EOL;

foreach ([0, 15, 30, 35, 45, 60, 120, 2880] as $minutes) {

    verifyFilter(
        $search,
        $pdo,
        "Maximum total time: {$minutes}",
        ['max_total_time' => $minutes],
        '(prep_time + cooking_time) <= :minutes',
        ['minutes' => $minutes]
    );
}

/*
|--------------------------------------------------------------------------
| 5. Minimum Servings
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "5. MINIMUM SERVINGS" . PHP_EOL;

foreach ([1, 2, 4, 6, 10, 100] as $servings) {

    verifyFilter(
        $search,
        $pdo,
        "Minimum servings: {$servings}",
        ['min_servings' => $servings],
        'servings >= :servings',
        ['servings' => $servings]
    );
}

/*
|--------------------------------------------------------------------------
| 6. Combined Filters
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "6. COMBINED FILTERS" . PHP_EOL;

verifyFilter(
    $search,
    $pdo,
    'Easy recipes within 30 minutes',
    [
        'difficulty' => 'Easy',
        'max_total_time' => 30
    ],
    'difficulty = :difficulty
     AND (prep_time + cooking_time) <= :minutes',
    [
        'difficulty' => 'Easy',
        'minutes' => 30
    ]
);

verifyFilter(
    $search,
    $pdo,
    'Preparation and cooking time combined',
    [
        'max_prep_time' => 15,
        'max_cooking_time' => 20
    ],
    'prep_time <= :prep
     AND cooking_time <= :cook',
    [
        'prep' => 15,
        'cook' => 20
    ]
);

verifyFilter(
    $search,
    $pdo,
    'Family meals within 60 minutes',
    [
        'min_servings' => 4,
        'max_total_time' => 60
    ],
    'servings >= :servings
     AND (prep_time + cooking_time) <= :minutes',
    [
        'servings' => 4,
        'minutes' => 60
    ]
);

verifyFilter(
    $search,
    $pdo,
    'All five filters combined',
    [
        'difficulty' => 'Easy',
        'max_prep_time' => 20,
        'max_cooking_time' => 30,
        'max_total_time' => 45,
        'min_servings' => 4
    ],
    'difficulty = :difficulty
     AND prep_time <= :prep
     AND cooking_time <= :cook
     AND (prep_time + cooking_time) <= :total
     AND servings >= :servings',
    [
        'difficulty' => 'Easy',
        'prep' => 20,
        'cook' => 30,
        'total' => 45,
        'servings' => 4
    ]
);

/*
|--------------------------------------------------------------------------
| 7. Original Puttu Boundary Tests
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "7. PUTTU BOUNDARY TESTS" . PHP_EOL;

$boundaryTests = [

    [
        'label' => 'Included at exact total time',
        'filters' => ['max_total_time' => 35],
        'expected' => true
    ],

    [
        'label' => 'Excluded below total time',
        'filters' => ['max_total_time' => 34],
        'expected' => false
    ],

    [
        'label' => 'Included at exact preparation time',
        'filters' => ['max_prep_time' => 15],
        'expected' => true
    ],

    [
        'label' => 'Excluded below preparation time',
        'filters' => ['max_prep_time' => 14],
        'expected' => false
    ],

    [
        'label' => 'Included at exact cooking time',
        'filters' => ['max_cooking_time' => 20],
        'expected' => true
    ],

    [
        'label' => 'Excluded below cooking time',
        'filters' => ['max_cooking_time' => 19],
        'expected' => false
    ],

    [
        'label' => 'Included at four servings',
        'filters' => ['min_servings' => 4],
        'expected' => true
    ],

    [
        'label' => 'Excluded at five servings',
        'filters' => ['min_servings' => 5],
        'expected' => false
    ],

    [
        'label' => 'Included with Easy difficulty',
        'filters' => ['difficulty' => 'Easy'],
        'expected' => true
    ],

    [
        'label' => 'Excluded with Hard difficulty',
        'filters' => ['difficulty' => 'Hard'],
        'expected' => false
    ]
];

foreach ($boundaryTests as $test) {

    $result = $search->search(
        array_merge(
            [
                'q' => 'Kerala Puttu',
                'limit' => 100
            ],
            $test['filters']
        )
    );

    $found = in_array(
        'Kerala Puttu',
        array_column($result['records'], 'title'),
        true
    );

    check(
        $test['label'],
        $found === $test['expected']
    );
}

/*
|--------------------------------------------------------------------------
| 8. Total Time Calculation
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "8. TOTAL TIME CALCULATION" . PHP_EOL;

$allRecipes = $search->search([
    'limit' => 100
]);

$allTimesCorrect = true;

$allTimeTypesCorrect = true;

foreach ($allRecipes['records'] as $recipe) {

    $expectedTime =
        $recipe['prep_time'] === null ||
        $recipe['cooking_time'] === null

        ? null

        : $recipe['prep_time'] +
          $recipe['cooking_time'];

    if ($recipe['total_time'] !== $expectedTime) {

        $allTimesCorrect = false;
    }

    if (
        $recipe['total_time'] !== null &&
        !is_int($recipe['total_time'])
    ) {

        $allTimeTypesCorrect = false;
    }
}

check(
    'All total times calculated correctly',
    $allRecipes['records'] !== [] &&
    $allTimesCorrect
);

check(
    'Total times are integers or null',
    $allTimeTypesCorrect
);

$puttuResult = $search->search([
    'q' => 'Kerala Puttu',
    'limit' => 100
]);

$puttu = null;

foreach ($puttuResult['records'] as $recipe) {

    if ($recipe['title'] === 'Kerala Puttu') {

        $puttu = $recipe;

        break;
    }
}

check(
    'Puttu total time is 35 minutes',
    $puttu !== null &&
    $puttu['total_time'] === 35
);

/*
|--------------------------------------------------------------------------
| 9. Missing Values
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "9. MISSING VALUES" . PHP_EOL;

$nullTests = [

    [
        'filter' => 'max_prep_time',
        'value' => 1440,
        'field' => 'prep_time'
    ],

    [
        'filter' => 'max_cooking_time',
        'value' => 1440,
        'field' => 'cooking_time'
    ],

    [
        'filter' => 'max_total_time',
        'value' => 2880,
        'field' => 'total_time'
    ],

    [
        'filter' => 'min_servings',
        'value' => 1,
        'field' => 'servings'
    ]
];

foreach ($nullTests as $test) {

    $result = $search->search([
        $test['filter'] => $test['value'],
        'limit' => 100
    ]);

    $containsNull = false;

    foreach ($result['records'] as $recipe) {

        if ($recipe[$test['field']] === null) {

            $containsNull = true;

            break;
        }
    }

    check(
        "Filtered results exclude null {$test['field']}",
        !$containsNull
    );
}

$missingValues = $pdo->query("
    SELECT COUNT(*)
    FROM recipes
    WHERE prep_time IS NULL
    OR cooking_time IS NULL
    OR servings IS NULL
")->fetchColumn();

echo "  Recipes with missing values: " .
    $missingValues . PHP_EOL;

if ((int) $missingValues === 0) {

    echo "  [NOTE] No existing NULL fixtures." .
        PHP_EOL;

    echo "  Dedicated NULL-value fixture testing remains pending." .
        PHP_EOL;
}

/*
|--------------------------------------------------------------------------
| 10. Numeric Normalization
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "10. NUMERIC NORMALIZATION" . PHP_EOL;

$result = $search->search([
    'max_prep_time' => '15',
    'max_cooking_time' => '20',
    'max_total_time' => '35',
    'min_servings' => '4',
    'difficulty' => ' Easy '
]);

check(
    'Preparation time converted to integer',
    $result['filters']['max_prep_time'] === 15
);

check(
    'Cooking time converted to integer',
    $result['filters']['max_cooking_time'] === 20
);

check(
    'Total time converted to integer',
    $result['filters']['max_total_time'] === 35
);

check(
    'Servings converted to integer',
    $result['filters']['min_servings'] === 4
);

check(
    'Difficulty whitespace removed',
    $result['filters']['difficulty'] === 'Easy'
);

/*
|--------------------------------------------------------------------------
| 11. Invalid Filters
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "11. INVALID FILTERS" . PHP_EOL;

$invalidFilters = [

    ['difficulty' => 'Expert'],
    ['difficulty' => 'easy'],
    ['difficulty' => true],
    ['difficulty' => ['Easy']],
    ['difficulty' => ''],

    ['max_prep_time' => -1],
    ['max_prep_time' => 1441],
    ['max_prep_time' => '1.5'],

    ['max_cooking_time' => -1],
    ['max_cooking_time' => 1441],
    ['max_cooking_time' => 'abc'],

    ['max_total_time' => -1],
    ['max_total_time' => 2881],
    ['max_total_time' => true],
    ['max_total_time' => [30]],

    ['min_servings' => 0],
    ['min_servings' => 101],
    ['min_servings' => '2.5'],
    ['min_servings' => false],

    ['max_total_time' => '30 OR 1=1']
];

foreach ($invalidFilters as $index => $filters) {

    try {

        $search->search($filters);

        check(
            'Invalid filter rejected: ' . ($index + 1),
            false
        );

    } catch (InvalidArgumentException $exception) {

        check(
            'Invalid filter rejected: ' . ($index + 1),
            true
        );
    }
}

/*
|--------------------------------------------------------------------------
| 12. Optional Filters
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "12. OPTIONAL FILTERS" . PHP_EOL;

foreach ([
    'difficulty',
    'max_prep_time',
    'max_cooking_time',
    'max_total_time',
    'min_servings'
] as $field) {

    check(
        "Null {$field} does not restrict results",
        $search->countMatching([
            $field => null
        ]) === $initialCount
    );
}

/*
|--------------------------------------------------------------------------
| 13. Database Preservation
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "13. DATABASE PRESERVATION" . PHP_EOL;

check(
    'Recipe count unchanged after tests',
    $search->countMatching() === $initialCount
);

/*
|--------------------------------------------------------------------------
| Final Results
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "DIFFICULTY, TIME AND SERVINGS RESULTS" . PHP_EOL;
echo "========================================" . PHP_EOL;

echo "Total tests : " .
    ($passed + $failed) . PHP_EOL;

echo "Passed      : {$passed}" . PHP_EOL;

echo "Failed      : {$failed}" . PHP_EOL;

echo "Status      : " .
    ($failed === 0 ? 'PASSED' : 'FAILED') .
    PHP_EOL;

echo "========================================" . PHP_EOL;

exit($failed === 0 ? 0 : 1);