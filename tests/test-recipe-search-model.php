<?php

declare(strict_types=1);

require_once __DIR__ .
    '/../backend/models/RecipeSearch.php';

if (PHP_SAPI !== 'cli') {
    exit('CLI execution only.');
}

$passed = 0;
$failed = 0;

function check(
    string $label,
    bool $condition
): void {
    global $passed, $failed;

    if ($condition) {

        echo "[PASS] {$label}" . PHP_EOL;

        $passed++;

    } else {

        echo "[FAIL] {$label}" . PHP_EOL;

        $failed++;
    }
}

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "TASTEORA AI - RECIPE SEARCH MODEL" . PHP_EOL;
echo "========================================" . PHP_EOL;

$search = new RecipeSearch();

$pdo = getDatabaseConnection();

$actualRecipeCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM recipes"
)->fetchColumn();

$expectedTotalPages = (int) ceil(
    $actualRecipeCount / 10
);

/*
|--------------------------------------------------------------------------
| Default Query
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "1. DEFAULT QUERY" . PHP_EOL;

$query = $search->buildQuery();

check(
    'Search SQL generated',
    $query['sql'] !== ''
);

check(
    'Count SQL generated',
    $query['count_sql'] !== ''
);

check(
    'Recipes table selected',
    str_contains(
        $query['sql'],
        'FROM recipes r'
    )
);

check(
    'Default limit is 10',
    $query['parameters']['limit'] === 10
);

check(
    'Default offset is zero',
    $query['parameters']['offset'] === 0
);

check(
    'No default count parameters',
    $query['count_parameters'] === []
);

/*
|--------------------------------------------------------------------------
| Keyword Query
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "2. KEYWORD QUERY" . PHP_EOL;

$query = $search->buildQuery([
    'q' => 'puttu'
]);

check(
    'Title keyword condition',
    str_contains(
        $query['sql'],
        'r.title LIKE :keyword_title'
    )
);

check(
    'Description keyword condition',
    str_contains(
        $query['sql'],
        'r.description LIKE :keyword_description'
    )
);

check(
    'Ingredient keyword condition',
    str_contains(
        $query['sql'],
        'i.name LIKE :keyword_ingredient'
    )
);

check(
    'Malayalam keyword condition',
    str_contains(
        $query['sql'],
        'i.malayalam_name LIKE :keyword_malayalam'
    )
);

check(
    'Keyword bound as parameter',
    $query['parameters']['keyword_title'] ===
        '%puttu%'
);

/*
|--------------------------------------------------------------------------
| Basic Filters
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "3. BASIC FILTERS" . PHP_EOL;

$query = $search->buildQuery([
    'category' => 'Breakfast',
    'region' => 'Kerala',
    'dietary_type' => 'Vegan',
    'difficulty' => 'Easy'
]);

check(
    'Category condition generated',
    str_contains(
        $query['sql'],
        'r.category = :category'
    )
);

check(
    'Category parameter bound',
    $query['parameters']['category'] ===
        'Breakfast'
);

check(
    'Region condition generated',
    str_contains(
        $query['sql'],
        'r.region = :region'
    )
);

check(
    'Region parameter bound',
    $query['parameters']['region'] ===
        'Kerala'
);

check(
    'Dietary condition generated',
    str_contains(
        $query['sql'],
        'r.dietary_type = :dietary_type'
    )
);

check(
    'Dietary parameter bound',
    $query['parameters']['dietary_type'] ===
        'Vegan'
);

check(
    'Difficulty condition generated',
    str_contains(
        $query['sql'],
        'r.difficulty = :difficulty'
    )
);

check(
    'Difficulty parameter bound',
    $query['parameters']['difficulty'] ===
        'Easy'
);

/*
|--------------------------------------------------------------------------
| Time and Serving Filters
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "4. TIME AND SERVINGS" . PHP_EOL;

$query = $search->buildQuery([
    'max_prep_time' => '15',
    'max_cooking_time' => '30',
    'max_total_time' => '45',
    'min_servings' => '4'
]);

check(
    'Preparation time condition',
    str_contains(
        $query['sql'],
        'r.prep_time <= :max_prep_time'
    )
);

check(
    'Preparation time integer parameter',
    $query['parameters']['max_prep_time'] === 15
);

check(
    'Cooking time condition',
    str_contains(
        $query['sql'],
        'r.cooking_time <= :max_cooking_time'
    )
);

check(
    'Cooking time integer parameter',
    $query['parameters']['max_cooking_time'] === 30
);

check(
    'Total time parameter',
    $query['parameters']['max_total_time'] === 45
);

check(
    'Unknown preparation time excluded',
    str_contains(
        $query['sql'],
        'r.prep_time IS NOT NULL'
    )
);

check(
    'Unknown cooking time excluded',
    str_contains(
        $query['sql'],
        'r.cooking_time IS NOT NULL'
    )
);

check(
    'Minimum servings parameter',
    $query['parameters']['min_servings'] === 4
);

/*
|--------------------------------------------------------------------------
| Ingredient Matching
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "5. INGREDIENT MATCHING" . PHP_EOL;

$query = $search->buildQuery([
    'ingredients' => '2,1,2',
    'ingredient_match' => 'all'
]);

check(
    'First ingredient parameter',
    $query['parameters']['ingredient_0'] === 1
);

check(
    'Second ingredient parameter',
    $query['parameters']['ingredient_1'] === 2
);

check(
    'Duplicate ingredients removed',
    !isset(
        $query['parameters']['ingredient_2']
    )
);

check(
    'Match all ingredient count',
    $query['parameters']['ingredient_count'] === 2
);

check(
    'Distinct ingredient matching',
    str_contains(
        $query['sql'],
        'DISTINCT ri.ingredient_id'
    )
);

$query = $search->buildQuery([
    'ingredients' => '1,2',
    'ingredient_match' => 'any'
]);

check(
    'Match any uses EXISTS',
    str_contains(
        $query['sql'],
        'EXISTS'
    )
);

check(
    'Match any has no required count',
    !isset(
        $query['parameters']['ingredient_count']
    )
);

/*
|--------------------------------------------------------------------------
| Pagination
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "6. PAGINATION" . PHP_EOL;

$query = $search->buildQuery([
    'page' => '3',
    'limit' => '5'
]);

check(
    'Page size is five',
    $query['parameters']['limit'] === 5
);

check(
    'Third page offset is ten',
    $query['parameters']['offset'] === 10
);

check(
    'LIMIT placeholder present',
    str_contains(
        $query['sql'],
        'LIMIT :limit'
    )
);

check(
    'OFFSET placeholder present',
    str_contains(
        $query['sql'],
        'OFFSET :offset'
    )
);

check(
    'Count query excludes limit',
    !isset(
        $query['count_parameters']['limit']
    )
);

check(
    'Count query excludes offset',
    !isset(
        $query['count_parameters']['offset']
    )
);

/*
|--------------------------------------------------------------------------
| Sorting
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "7. SORTING" . PHP_EOL;

$sortExpectations = [
    'newest' => 'r.created_at DESC',
    'oldest' => 'r.created_at ASC',
    'title_asc' => 'r.title ASC',
    'title_desc' => 'r.title DESC',
    'fastest' =>
        '(r.prep_time + r.cooking_time) ASC',
    'slowest' =>
        '(r.prep_time + r.cooking_time) DESC',
    'prep_time' => 'r.prep_time ASC',
    'cooking_time' => 'r.cooking_time ASC',
    'servings' => 'r.servings DESC'
];

foreach ($sortExpectations as $sort => $expected) {

    $query = $search->buildQuery([
        'sort' => $sort
    ]);

    check(
        "Sorting: {$sort}",
        str_contains(
            $query['sql'],
            $expected
        )
    );
}

/*
|--------------------------------------------------------------------------
| SQL Safety
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "8. SQL SAFETY" . PHP_EOL;

$keyword = "puttu' OR '1'='1";

$query = $search->buildQuery([
    'q' => $keyword
]);

check(
    'Keyword not inserted directly into SQL',
    !str_contains(
        $query['sql'],
        $keyword
    )
);

check(
    'Keyword retained as bound value',
    $query['parameters']['keyword_title'] ===
        '%' . $keyword . '%'
);

$query = $search->buildQuery([
    'q' => '100%_!'
]);

check(
    'LIKE wildcards escaped',
    $query['parameters']['keyword_title'] ===
        '%100!%!_!!%'
);

try {

    $search->buildQuery([
        'sort' => 'invalid_sort'
    ]);

    check('Invalid sort rejected', false);

} catch (InvalidArgumentException $exception) {

    check('Invalid sort rejected', true);
}

try {

    $search->buildQuery([
        'limit' => 999
    ]);

    check('Invalid limit rejected', false);

} catch (InvalidArgumentException $exception) {

    check('Invalid limit rejected', true);
}

/*
|--------------------------------------------------------------------------
| Database Execution
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "9. DATABASE EXECUTION" . PHP_EOL;

$result = $search->search();

check(
    'Search returns records',
    isset($result['records']) &&
    is_array($result['records'])
);

check(
    'Search returns pagination',
    isset($result['pagination'])
);

check(
    'Search returns normalized filters',
    isset($result['filters'])
);

check(
    'Default page contains at most ten recipes',
    count($result['records']) <= 10
);

check(
    'Search count matches actual database count',
    $result['pagination']['total_records'] === $actualRecipeCount
);

check(
    'Total pages match actual database count',
    $result['pagination']['total_pages'] === $expectedTotalPages
);

check(
    'First page has next page',
    $result['pagination']['has_next'] === ($expectedTotalPages > 1)
);

check(
    'First page has no previous page',
    $result['pagination']['has_previous'] === false
);

check(
    'Count method matches actual database count',
    $search->countMatching() === $actualRecipeCount
);

$emptyResult = $search->search([
    'q' => 'nonexistent_recipe_7f8e9d'
]);

check(
    'Unknown keyword returns no recipes',
    $emptyResult['records'] === []
);

check(
    'Unknown keyword total equals zero',
    $emptyResult['pagination']['total_records'] === 0
);

check(
    'Unknown keyword total pages equals zero',
    $emptyResult['pagination']['total_pages'] === 0
);

/*
|--------------------------------------------------------------------------
| Final Results
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "RECIPE SEARCH MODEL RESULTS" . PHP_EOL;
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