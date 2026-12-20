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

function getExpectedIds(
    PDO $pdo,
    array $filters
): array {
    $allowedFields = [
        'category',
        'region',
        'dietary_type'
    ];

    $conditions = [];
    $parameters = [];

    foreach ($filters as $field => $value) {

        if (!in_array($field, $allowedFields, true)) {

            throw new InvalidArgumentException(
                'Unsupported test filter.'
            );
        }

        $conditions[] = "{$field} = :{$field}";

        $parameters[$field] = $value;
    }

    $sql = 'SELECT id FROM recipes';

    if ($conditions !== []) {

        $sql .= ' WHERE ' .
            implode(' AND ', $conditions);
    }

    $sql .= ' ORDER BY id ASC';

    $statement = $pdo->prepare($sql);

    $statement->execute($parameters);

    return array_map(
        'intval',
        $statement->fetchAll(PDO::FETCH_COLUMN)
    );
}

function verifyFilter(
    RecipeSearch $search,
    PDO $pdo,
    string $label,
    array $filters
): void {
    $expectedIds = getExpectedIds(
        $pdo,
        $filters
    );

    $result = $search->search(
        array_merge(
            $filters,
            ['limit' => 100]
        )
    );

    $actualIds = getRecipeIds($result);

    check(
        "{$label}: correct recipe IDs",
        $actualIds === $expectedIds
    );

    check(
        "{$label}: correct total count",
        $result['pagination']['total_records'] ===
        count($expectedIds)
    );

    check(
        "{$label}: count method agrees",
        $search->countMatching($filters) ===
        count($expectedIds)
    );

    echo "  Matching recipes: " .
        count($expectedIds) .
        PHP_EOL;
}

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "TASTEORA AI - RECIPE FILTER TESTS" . PHP_EOL;
echo "========================================" . PHP_EOL;

$pdo = getDatabaseConnection();

$search = new RecipeSearch();

$initialCount = $search->countMatching();

/*
|--------------------------------------------------------------------------
| 1. Category Filtering
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "1. CATEGORY FILTERING" . PHP_EOL;

$categories = [
    'Breakfast',
    'Main',
    'Side',
    'Snack',
    'Dessert',
    'Beverage'
];

foreach ($categories as $category) {

    verifyFilter(
        $search,
        $pdo,
        "Category: {$category}",
        ['category' => $category]
    );
}

/*
|--------------------------------------------------------------------------
| 2. Regional Filtering
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "2. REGIONAL FILTERING" . PHP_EOL;

$regions = $pdo->query("
    SELECT DISTINCT region
    FROM recipes
    WHERE region IS NOT NULL
    AND TRIM(region) <> ''
    ORDER BY region
")->fetchAll(PDO::FETCH_COLUMN);

check(
    'At least one region exists',
    $regions !== []
);

foreach ($regions as $region) {

    verifyFilter(
        $search,
        $pdo,
        "Region: {$region}",
        ['region' => $region]
    );
}

/*
|--------------------------------------------------------------------------
| 3. Dietary Filtering
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "3. DIETARY FILTERING" . PHP_EOL;

$dietaryTypes = [
    'Vegetarian',
    'Non-Vegetarian',
    'Vegan'
];

foreach ($dietaryTypes as $dietaryType) {

    verifyFilter(
        $search,
        $pdo,
        "Dietary type: {$dietaryType}",
        ['dietary_type' => $dietaryType]
    );
}

/*
|--------------------------------------------------------------------------
| 4. Dietary Separation
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "4. DIETARY SEPARATION" . PHP_EOL;

$vegan = $search->search([
    'dietary_type' => 'Vegan',
    'limit' => 100
]);

$vegetarian = $search->search([
    'dietary_type' => 'Vegetarian',
    'limit' => 100
]);

$nonVegetarian = $search->search([
    'dietary_type' => 'Non-Vegetarian',
    'limit' => 100
]);

check(
    'Vegan recipes exist',
    $vegan['records'] !== []
);

check(
    'Vegetarian recipes exist',
    $vegetarian['records'] !== []
);

check(
    'Non-vegetarian recipes exist',
    $nonVegetarian['records'] !== []
);

foreach ([
    'Vegan' => $vegan,
    'Vegetarian' => $vegetarian,
    'Non-Vegetarian' => $nonVegetarian
] as $type => $result) {

    $valid = true;

    foreach ($result['records'] as $recipe) {

        if ($recipe['dietary_type'] !== $type) {

            $valid = false;

            break;
        }
    }

    check(
        "{$type} contains only its own dietary type",
        $valid
    );
}

check(
    'Vegan and vegetarian categories do not overlap',
    array_intersect(
        getRecipeIds($vegan),
        getRecipeIds($vegetarian)
    ) === []
);

check(
    'Vegan and non-vegetarian categories do not overlap',
    array_intersect(
        getRecipeIds($vegan),
        getRecipeIds($nonVegetarian)
    ) === []
);

check(
    'Vegetarian and non-vegetarian categories do not overlap',
    array_intersect(
        getRecipeIds($vegetarian),
        getRecipeIds($nonVegetarian)
    ) === []
);

/*
|--------------------------------------------------------------------------
| 5. Combined Filters
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "5. COMBINED FILTERS" . PHP_EOL;

$combinations = [

    [
        'category' => 'Breakfast',
        'dietary_type' => 'Vegan'
    ],

    [
        'category' => 'Main',
        'dietary_type' => 'Non-Vegetarian'
    ],

    [
        'category' => 'Dessert',
        'dietary_type' => 'Vegetarian'
    ],

    [
        'category' => 'Breakfast',
        'region' => 'Kerala'
    ],

    [
        'region' => 'Kerala',
        'dietary_type' => 'Vegan'
    ],

    [
        'category' => 'Breakfast',
        'region' => 'Kerala',
        'dietary_type' => 'Vegan'
    ]
];

foreach ($combinations as $index => $filters) {

    verifyFilter(
        $search,
        $pdo,
        'Combination ' . ($index + 1),
        $filters
    );
}

/*
|--------------------------------------------------------------------------
| 6. Case-Insensitive Filtering
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "6. CASE-INSENSITIVE FILTERING" . PHP_EOL;

$normalCategory = $search->search([
    'category' => 'Breakfast',
    'limit' => 100
]);

$lowerCategory = $search->search([
    'category' => 'breakfast',
    'limit' => 100
]);

$upperCategory = $search->search([
    'category' => 'BREAKFAST',
    'limit' => 100
]);

check(
    'Lowercase category matches normal category',
    getRecipeIds($normalCategory) ===
    getRecipeIds($lowerCategory)
);

check(
    'Uppercase category matches normal category',
    getRecipeIds($normalCategory) ===
    getRecipeIds($upperCategory)
);

$normalRegion = $search->search([
    'region' => 'Kerala',
    'limit' => 100
]);

$lowerRegion = $search->search([
    'region' => 'kerala',
    'limit' => 100
]);

check(
    'Regional filter is case-insensitive',
    getRecipeIds($normalRegion) ===
    getRecipeIds($lowerRegion)
);

/*
|--------------------------------------------------------------------------
| 7. Whitespace Normalization
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "7. WHITESPACE NORMALIZATION" . PHP_EOL;

$result = $search->search([
    'category' => '  Breakfast  ',
    'region' => '  Kerala  ',
    'dietary_type' => '  Vegan  ',
    'limit' => 100
]);

check(
    'Category whitespace removed',
    $result['filters']['category'] === 'Breakfast'
);

check(
    'Region whitespace removed',
    $result['filters']['region'] === 'Kerala'
);

check(
    'Dietary whitespace removed',
    $result['filters']['dietary_type'] === 'Vegan'
);

check(
    'Normalized filters return correct recipes',
    getRecipeIds($result) ===
    getExpectedIds($pdo, [
        'category' => 'Breakfast',
        'region' => 'Kerala',
        'dietary_type' => 'Vegan'
    ])
);

/*
|--------------------------------------------------------------------------
| 8. Empty Filters
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "8. EMPTY FILTERS" . PHP_EOL;

$emptyCategory = $search->search([
    'category' => ''
]);

$emptyRegion = $search->search([
    'region' => '   '
]);

$nullDiet = $search->search([
    'dietary_type' => null
]);

check(
    'Empty category returns all recipes',
    $emptyCategory['pagination']['total_records'] ===
    $initialCount
);

check(
    'Empty region returns all recipes',
    $emptyRegion['pagination']['total_records'] ===
    $initialCount
);

check(
    'Null dietary filter returns all recipes',
    $nullDiet['pagination']['total_records'] ===
    $initialCount
);

/*
|--------------------------------------------------------------------------
| 9. Unknown Filters
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "9. UNKNOWN FILTERS" . PHP_EOL;

$unknownFilters = [

    ['category' => 'UnknownCategory_7f8e9d'],

    ['region' => 'UnknownRegion_7f8e9d']
];

foreach ($unknownFilters as $index => $filters) {

    $result = $search->search($filters);

    check(
        'Unknown filter returns empty records: ' .
        ($index + 1),

        $result['records'] === []
    );

    check(
        'Unknown filter returns zero total: ' .
        ($index + 1),

        $result['pagination']['total_records'] === 0
    );
}

/*
|--------------------------------------------------------------------------
| 10. Invalid Filters
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "10. INVALID FILTERS" . PHP_EOL;

$invalidFilters = [

    ['dietary_type' => 'Unknown'],

    ['dietary_type' => 'vegan'],

    ['dietary_type' => ''],

    ['dietary_type' => true],

    ['category' => ['Breakfast']],

    ['category' => str_repeat('a', 101)],

    ['region' => 123],

    ['region' => str_repeat('a', 101)],

    ['region' => "Kerala\0"],

    ['category' => "\xFF"]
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
| 11. Prepared Statement Protection
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "11. PREPARED STATEMENT PROTECTION" . PHP_EOL;

$specialFilters = [

    ['category' => "Breakfast' OR '1'='1"],

    ['region' => "Kerala' OR '1'='1"]
];

foreach ($specialFilters as $index => $filters) {

    $field = array_key_first($filters);

    $value = $filters[$field];

    $query = $search->buildQuery($filters);

    check(
        'Filter remains outside SQL: ' . ($index + 1),
        !str_contains($query['sql'], $value)
    );

    check(
        'Filter bound as parameter: ' . ($index + 1),
        $query['parameters'][$field] === $value
    );

    $result = $search->search($filters);

    check(
        'Special filter returns no unexpected recipes: ' .
        ($index + 1),

        $result['pagination']['total_records'] === 0
    );
}

/*
|--------------------------------------------------------------------------
| 12. Original Recipe Verification
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "12. ORIGINAL RECIPE VERIFICATION" . PHP_EOL;

$puttu = $search->search([
    'q' => 'Kerala Puttu',
    'category' => 'Breakfast',
    'region' => 'Kerala',
    'dietary_type' => 'Vegan',
    'limit' => 100
]);

check(
    'Puttu matches its original filters',
    in_array(
        'Kerala Puttu',
        array_column($puttu['records'], 'title'),
        true
    )
);

$wrongDiet = $search->search([
    'q' => 'Kerala Puttu',
    'dietary_type' => 'Non-Vegetarian',
    'limit' => 100
]);

check(
    'Puttu excluded by non-vegetarian filter',
    !in_array(
        'Kerala Puttu',
        array_column($wrongDiet['records'], 'title'),
        true
    )
);

check(
    'Database recipe count unchanged',
    $search->countMatching() === $initialCount
);

/*
|--------------------------------------------------------------------------
| Final Results
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "CATEGORY, REGION AND DIETARY RESULTS" . PHP_EOL;
echo "========================================" . PHP_EOL;

echo "Regions tested : " .
    count($regions) . PHP_EOL;

echo "Total tests    : " .
    ($passed + $failed) . PHP_EOL;

echo "Passed         : {$passed}" . PHP_EOL;

echo "Failed         : {$failed}" . PHP_EOL;

echo "Status         : " .
    ($failed === 0 ? 'PASSED' : 'FAILED') .
    PHP_EOL;

echo "========================================" . PHP_EOL;

exit($failed === 0 ? 0 : 1);