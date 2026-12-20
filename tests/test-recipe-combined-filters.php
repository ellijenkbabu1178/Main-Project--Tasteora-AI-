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

function findIngredientId(
    PDO $pdo,
    string $name
): int {
    $statement = $pdo->prepare("
        SELECT id
        FROM ingredients
        WHERE name = :name
    ");

    $statement->execute([
        'name' => $name
    ]);

    $id = $statement->fetchColumn();

    if ($id === false) {
        throw new RuntimeException(
            "Ingredient not found: {$name}"
        );
    }

    return (int) $id;
}

function sortedIds(array $records): array
{
    $ids = array_map(
        'intval',
        array_column($records, 'id')
    );

    sort($ids, SORT_NUMERIC);

    return $ids;
}

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "TASTEORA AI - COMBINED FILTER TESTS" . PHP_EOL;
echo "========================================" . PHP_EOL;

$pdo = getDatabaseConnection();

$search = new RecipeSearch();

$initialCount = (int) $pdo->query("
    SELECT COUNT(*)
    FROM recipes
")->fetchColumn();

$coconutId = findIngredientId(
    $pdo,
    'Coconut'
);

$riceFlourId = findIngredientId(
    $pdo,
    'Rice Flour'
);

$allRecipes = $pdo->query("
    SELECT *
    FROM recipes
")->fetchAll(PDO::FETCH_ASSOC);

$relationships = $pdo->query("
    SELECT recipe_id, ingredient_id
    FROM recipe_ingredients
")->fetchAll(PDO::FETCH_ASSOC);

$recipeIngredients = [];

foreach ($relationships as $relationship) {

    $recipeId = (int) $relationship['recipe_id'];

    $ingredientId =
        (int) $relationship['ingredient_id'];

    $recipeIngredients[$recipeId][] =
        $ingredientId;
}

/*
|--------------------------------------------------------------------------
| Independent reference filtering
|--------------------------------------------------------------------------
*/

function referenceFilter(
    array $recipes,
    array $relationships,
    array $filters
): array {

    $matched = [];

    foreach ($recipes as $recipe) {

        $id = (int) $recipe['id'];

        $valid = true;

        $exactFields = [
            'category',
            'region',
            'dietary_type',
            'difficulty'
        ];

        foreach ($exactFields as $field) {

            if (
                isset($filters[$field]) &&
                strcasecmp(
                    (string) $recipe[$field],
                    (string) $filters[$field]
                ) !== 0
            ) {
                $valid = false;
            }
        }

        $timeFields = [
            'max_prep_time' => 'prep_time',
            'max_cooking_time' => 'cooking_time'
        ];

        foreach ($timeFields as $filter => $column) {

            if (
                isset($filters[$filter]) &&
                (
                    $recipe[$column] === null ||
                    (int) $recipe[$column] >
                    $filters[$filter]
                )
            ) {
                $valid = false;
            }
        }

        if (isset($filters['max_total_time'])) {

            if (
                $recipe['prep_time'] === null ||
                $recipe['cooking_time'] === null
            ) {

                $valid = false;

            } else {

                $totalTime =
                    (int) $recipe['prep_time'] +
                    (int) $recipe['cooking_time'];

                if (
                    $totalTime >
                    $filters['max_total_time']
                ) {
                    $valid = false;
                }
            }
        }

        if (isset($filters['min_servings'])) {

            if (
                $recipe['servings'] === null ||
                (int) $recipe['servings'] <
                $filters['min_servings']
            ) {
                $valid = false;
            }
        }

        if (!empty($filters['ingredients'])) {

            $required = array_values(
                array_unique($filters['ingredients'])
            );

            $available = $relationships[$id] ?? [];

            $intersection = array_intersect(
                $required,
                $available
            );

            $mode =
                $filters['ingredient_match'] ?? 'all';

            if (
                $mode === 'all' &&
                count($intersection) !== count($required)
            ) {
                $valid = false;
            }

            if (
                $mode === 'any' &&
                $intersection === []
            ) {
                $valid = false;
            }
        }

        if ($valid) {
            $matched[] = $recipe;
        }
    }

    return $matched;
}

/*
|--------------------------------------------------------------------------
| 1. Multiple filter combinations
|--------------------------------------------------------------------------
*/

$testCases = [

    'Category and diet' => [
        'category' => 'Breakfast',
        'dietary_type' => 'Vegan'
    ],

    'Diet and difficulty' => [
        'dietary_type' => 'Vegan',
        'difficulty' => 'Easy'
    ],

    'Region and category' => [
        'region' => 'Kerala',
        'category' => 'Breakfast'
    ],

    'Preparation and cooking time' => [
        'max_prep_time' => 20,
        'max_cooking_time' => 30
    ],

    'Total time and servings' => [
        'max_total_time' => 45,
        'min_servings' => 4
    ],

    'Diet, difficulty and time' => [
        'dietary_type' => 'Vegan',
        'difficulty' => 'Easy',
        'max_total_time' => 45
    ],

    'Category, diet and servings' => [
        'category' => 'Breakfast',
        'dietary_type' => 'Vegan',
        'min_servings' => 4
    ],

    'Ingredient and diet' => [
        'ingredients' => [$coconutId],
        'dietary_type' => 'Vegan'
    ],

    'Match ALL with time limit' => [
        'ingredients' => [
            $coconutId,
            $riceFlourId
        ],
        'ingredient_match' => 'all',
        'max_total_time' => 45
    ],

    'Match ANY with difficulty' => [
        'ingredients' => [
            $coconutId,
            $riceFlourId
        ],
        'ingredient_match' => 'any',
        'difficulty' => 'Easy'
    ],

    'Complete recipe preference' => [
        'category' => 'Breakfast',
        'region' => 'Kerala',
        'dietary_type' => 'Vegan',
        'difficulty' => 'Easy',
        'max_prep_time' => 15,
        'max_cooking_time' => 20,
        'max_total_time' => 35,
        'min_servings' => 4,
        'ingredients' => [
            $coconutId,
            $riceFlourId
        ],
        'ingredient_match' => 'all'
    ],

    'Unknown category' => [
        'category' => 'Nonexistent Test Category',
        'dietary_type' => 'Vegan',
        'difficulty' => 'Easy'
    ]
];

echo PHP_EOL;
echo "1. MULTIPLE FILTER COMBINATIONS" . PHP_EOL;

foreach ($testCases as $label => $filters) {

    $expected = referenceFilter(
        $allRecipes,
        $recipeIngredients,
        $filters
    );

    $result = $search->search(
        array_merge($filters, [
            'page' => 1,
            'limit' => 100
        ])
    );

    $actualRecords = $result['records'];

    $totalPages = (int)
        $result['pagination']['total_pages'];

    for ($page = 2; $page <= $totalPages; $page++) {

        $next = $search->search(
            array_merge($filters, [
                'page' => $page,
                'limit' => 100
            ])
        );

        $actualRecords = array_merge(
            $actualRecords,
            $next['records']
        );
    }

    check(
        "{$label}: correct recipe IDs",
        sortedIds($actualRecords) ===
        sortedIds($expected)
    );

    check(
        "{$label}: correct total count",
        $result['pagination']['total_records'] ===
        count($expected)
    );

    check(
        "{$label}: count method agrees",
        $search->countMatching($filters) ===
        count($expected)
    );

    $ids = sortedIds($actualRecords);

    check(
        "{$label}: no duplicate recipes",
        count($ids) === count(array_unique($ids))
    );

    echo "  Matching recipes: " .
        count($expected) . PHP_EOL;
}

/*
|--------------------------------------------------------------------------
| 2. Keyword combined with recipe preferences
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "2. KEYWORD AND RECIPE PREFERENCES" . PHP_EOL;

$puttuFilters = [

    'q' => 'Kerala Puttu',

    'category' => 'Breakfast',

    'region' => 'Kerala',

    'dietary_type' => 'Vegan',

    'difficulty' => 'Easy',

    'max_prep_time' => 15,

    'max_cooking_time' => 20,

    'max_total_time' => 35,

    'min_servings' => 4,

    'ingredients' => [
        $coconutId,
        $riceFlourId
    ],

    'ingredient_match' => 'all',

    'limit' => 100
];

$result = $search->search($puttuFilters);

check(
    'Puttu matches all expected preferences',
    in_array(
        'Kerala Puttu',
        array_column($result['records'], 'title'),
        true
    )
);

$allVegan = true;

foreach ($result['records'] as $recipe) {

    if ($recipe['dietary_type'] !== 'Vegan') {
        $allVegan = false;
    }
}

check(
    'All returned recipes are vegan',
    $result['records'] !== [] && $allVegan
);

$wrongDiet = $search->search(
    array_replace($puttuFilters, [
        'dietary_type' => 'Non-Vegetarian'
    ])
);

check(
    'Puttu excluded by incompatible diet',
    !in_array(
        'Kerala Puttu',
        array_column($wrongDiet['records'], 'title'),
        true
    )
);

$wrongTime = $search->search(
    array_replace($puttuFilters, [
        'max_total_time' => 34
    ])
);

check(
    'Puttu excluded by shorter total time',
    !in_array(
        'Kerala Puttu',
        array_column($wrongTime['records'], 'title'),
        true
    )
);

$wrongServings = $search->search(
    array_replace($puttuFilters, [
        'min_servings' => 5
    ])
);

check(
    'Puttu excluded by higher serving requirement',
    !in_array(
        'Kerala Puttu',
        array_column(
            $wrongServings['records'],
            'title'
        ),
        true
    )
);

/*
|--------------------------------------------------------------------------
| 3. Filter narrowing
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "3. FILTER NARROWING" . PHP_EOL;

$filterStages = [

    [],

    [
        'dietary_type' => 'Vegan'
    ],

    [
        'dietary_type' => 'Vegan',
        'difficulty' => 'Easy'
    ],

    [
        'dietary_type' => 'Vegan',
        'difficulty' => 'Easy',
        'max_total_time' => 45
    ],

    [
        'dietary_type' => 'Vegan',
        'difficulty' => 'Easy',
        'max_total_time' => 45,
        'ingredients' => [$coconutId]
    ]
];

$previousCount = $initialCount;

foreach ($filterStages as $index => $filters) {

    $currentCount =
        $search->countMatching($filters);

    check(
        'Filter stage ' . ($index + 1) .
        ' does not increase results',

        $currentCount <= $previousCount
    );

    echo "  Remaining recipes: " .
        $currentCount . PHP_EOL;

    $previousCount = $currentCount;
}

/*
|--------------------------------------------------------------------------
| 4. Combined filters and pagination
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "4. COMBINED FILTERS AND PAGINATION" . PHP_EOL;

$paginationFilters = [
    'dietary_type' => 'Vegan',
    'difficulty' => 'Easy',
    'sort' => 'title_asc',
    'limit' => 2
];

$pageOne = $search->search(
    array_merge($paginationFilters, [
        'page' => 1
    ])
);

$pageTwo = $search->search(
    array_merge($paginationFilters, [
        'page' => 2
    ])
);

$totalRecords =
    $pageOne['pagination']['total_records'];

check(
    'First page respects page size',
    count($pageOne['records']) <= 2
);

check(
    'Second page respects page size',
    count($pageTwo['records']) <= 2
);

check(
    'Both pages report the same total',
    $pageOne['pagination']['total_records'] ===
    $pageTwo['pagination']['total_records']
);

check(
    'Pagination total pages are calculated correctly',
    $pageOne['pagination']['total_pages'] ===
    (int) ceil($totalRecords / 2)
);

check(
    'No duplicate recipes between pages',
    array_intersect(
        sortedIds($pageOne['records']),
        sortedIds($pageTwo['records'])
    ) === []
);

check(
    'First page has correct next-page flag',
    $pageOne['pagination']['has_next'] ===
    ($totalRecords > 2)
);

/*
|--------------------------------------------------------------------------
| 5. Invalid combined filters
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "5. INVALID COMBINED FILTERS" . PHP_EOL;

$invalidCases = [

    [
        'dietary_type' => 'Vegan',
        'difficulty' => 'Impossible'
    ],

    [
        'category' => 'Breakfast',
        'max_total_time' => -1
    ],

    [
        'difficulty' => 'Easy',
        'min_servings' => 0
    ],

    [
        'dietary_type' => 'Vegan',
        'ingredients' => '1,invalid'
    ],

    [
        'region' => 'Kerala',
        'ingredient_match' => 'both'
    ],

    [
        'category' => 'Breakfast',
        'sort' => 'invalid_sort'
    ],

    [
        'dietary_type' => 'Vegan',
        'page' => 0
    ],

    [
        'difficulty' => 'Easy',
        'limit' => 101
    ]
];

foreach ($invalidCases as $index => $filters) {

    try {

        $search->search($filters);

        check(
            'Invalid combination rejected: ' .
            ($index + 1),
            false
        );

    } catch (InvalidArgumentException $exception) {

        check(
            'Invalid combination rejected: ' .
            ($index + 1),
            true
        );
    }
}

/*
|--------------------------------------------------------------------------
| 6. Database preservation
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "6. DATABASE PRESERVATION" . PHP_EOL;

$finalCount = (int) $pdo->query("
    SELECT COUNT(*)
    FROM recipes
")->fetchColumn();

check(
    'Database recipe count unchanged',
    $initialCount === $finalCount
);

check(
    'Search model count matches database',
    $search->countMatching() === $finalCount
);

/*
|--------------------------------------------------------------------------
| Final test report
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "COMBINED FILTER TEST RESULTS" . PHP_EOL;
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