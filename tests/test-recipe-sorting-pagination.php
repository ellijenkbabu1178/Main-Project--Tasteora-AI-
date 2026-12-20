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

function recipeIds(array $records): array
{
    return array_map(
        'intval',
        array_column($records, 'id')
    );
}

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "TASTEORA AI - SORTING AND PAGINATION" . PHP_EOL;
echo "========================================" . PHP_EOL;

$pdo = getDatabaseConnection();

$search = new RecipeSearch();

$initialCount = (int) $pdo->query("
    SELECT COUNT(*)
    FROM recipes
")->fetchColumn();

echo "Database recipes: {$initialCount}" . PHP_EOL;

/*
|--------------------------------------------------------------------------
| 1. Verify all sorting methods
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "1. SORTING METHODS" . PHP_EOL;

$sortOptions = [

    'newest' =>
        'created_at DESC, id DESC',

    'oldest' =>
        'created_at ASC, id ASC',

    'title_asc' =>
        'title ASC, id ASC',

    'title_desc' =>
        'title DESC, id ASC',

    'fastest' =>
        '(prep_time + cooking_time) IS NULL ASC,
         (prep_time + cooking_time) ASC,
         id ASC',

    'slowest' =>
        '(prep_time + cooking_time) IS NULL ASC,
         (prep_time + cooking_time) DESC,
         id ASC',

    'prep_time' =>
        'prep_time IS NULL ASC,
         prep_time ASC,
         id ASC',

    'cooking_time' =>
        'cooking_time IS NULL ASC,
         cooking_time ASC,
         id ASC',

    'servings' =>
        'servings IS NULL ASC,
         servings DESC,
         id ASC'
];

foreach ($sortOptions as $sort => $orderBy) {

    $expectedIds = array_map(
        'intval',
        $pdo->query("
            SELECT id
            FROM recipes
            ORDER BY {$orderBy}
        ")->fetchAll(PDO::FETCH_COLUMN)
    );

    $result = $search->search([
        'sort' => $sort,
        'page' => 1,
        'limit' => 100
    ]);

    $actualIds = recipeIds($result['records']);

    $totalPages =
        $result['pagination']['total_pages'];

    for ($page = 2; $page <= $totalPages; $page++) {

        $next = $search->search([
            'sort' => $sort,
            'page' => $page,
            'limit' => 100
        ]);

        $actualIds = array_merge(
            $actualIds,
            recipeIds($next['records'])
        );
    }

    check(
        "{$sort}: correct recipe order",
        $actualIds === $expectedIds
    );

    check(
        "{$sort}: correct total records",
        $result['pagination']['total_records'] ===
        $initialCount
    );

    check(
        "{$sort}: normalized sorting option",
        $result['filters']['sort'] === $sort
    );

    check(
        "{$sort}: no duplicate recipes",
        count($actualIds) ===
        count(array_unique($actualIds))
    );
}

/*
|--------------------------------------------------------------------------
| 2. Default sorting and pagination
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "2. DEFAULT SETTINGS" . PHP_EOL;

$default = $search->search();

check(
    'Default sorting is newest',
    $default['filters']['sort'] === 'newest'
);

check(
    'Default page is one',
    $default['pagination']['page'] === 1
);

check(
    'Default limit is ten',
    $default['pagination']['limit'] === 10
);

check(
    'Default total records match database',
    $default['pagination']['total_records'] ===
    $initialCount
);

check(
    'Default total pages calculated correctly',
    $default['pagination']['total_pages'] ===
    (int) ceil($initialCount / 10)
);

/*
|--------------------------------------------------------------------------
| 3. Verify different page sizes
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "3. PAGE SIZE VALIDATION" . PHP_EOL;

$pageSizes = [1, 2, 5, 10, 20, 50, 100];

foreach ($pageSizes as $limit) {

    $result = $search->search([
        'page' => 1,
        'limit' => $limit
    ]);

    check(
        "Limit {$limit}: correct record count",
        count($result['records']) ===
        min($limit, $initialCount)
    );

    check(
        "Limit {$limit}: correct page count",
        $result['pagination']['total_pages'] ===
        (int) ceil($initialCount / $limit)
    );

    check(
        "Limit {$limit}: correct next-page flag",
        $result['pagination']['has_next'] ===
        ($initialCount > $limit)
    );

    check(
        "Limit {$limit}: no previous page",
        $result['pagination']['has_previous'] ===
        false
    );
}

/*
|--------------------------------------------------------------------------
| 4. Traverse the complete dataset
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "4. COMPLETE PAGINATION TRAVERSAL" . PHP_EOL;

$limit = 10;

$totalPages = (int) ceil(
    $initialCount / $limit
);

$collectedIds = [];

for ($page = 1; $page <= $totalPages; $page++) {

    $result = $search->search([
        'page' => $page,
        'limit' => $limit,
        'sort' => 'title_asc'
    ]);

    $expectedSize = min(
        $limit,
        $initialCount - (($page - 1) * $limit)
    );

    check(
        "Page {$page}: correct record count",
        count($result['records']) ===
        $expectedSize
    );

    check(
        "Page {$page}: correct page number",
        $result['pagination']['page'] === $page
    );

    check(
        "Page {$page}: correct next-page flag",
        $result['pagination']['has_next'] ===
        ($page < $totalPages)
    );

    check(
        "Page {$page}: correct previous-page flag",
        $result['pagination']['has_previous'] ===
        ($page > 1)
    );

    $collectedIds = array_merge(
        $collectedIds,
        recipeIds($result['records'])
    );
}

$expectedIds = array_map(
    'intval',
    $pdo->query("
        SELECT id
        FROM recipes
        ORDER BY title ASC, id ASC
    ")->fetchAll(PDO::FETCH_COLUMN)
);

check(
    'All pages contain the complete dataset',
    count($collectedIds) === $initialCount
);

check(
    'No duplicates across all pages',
    count($collectedIds) ===
    count(array_unique($collectedIds))
);

check(
    'All pages preserve alphabetical ordering',
    $collectedIds === $expectedIds
);

/*
|--------------------------------------------------------------------------
| 5. Out-of-range pages
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "5. OUT-OF-RANGE PAGES" . PHP_EOL;

$outOfRange = $search->search([
    'page' => $totalPages + 1,
    'limit' => 10
]);

check(
    'Out-of-range page returns empty records',
    $outOfRange['records'] === []
);

check(
    'Out-of-range page preserves total records',
    $outOfRange['pagination']['total_records'] ===
    $initialCount
);

check(
    'Out-of-range page has no next page',
    $outOfRange['pagination']['has_next'] === false
);

/*
|--------------------------------------------------------------------------
| 6. Empty search results
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "6. EMPTY SEARCH RESULTS" . PHP_EOL;

$empty = $search->search([
    'q' => 'zzzz_nonexistent_recipe_987654321',
    'page' => 1,
    'limit' => 10
]);

check(
    'Empty search returns no records',
    $empty['records'] === []
);

check(
    'Empty search reports zero records',
    $empty['pagination']['total_records'] === 0
);

check(
    'Empty search reports zero pages',
    $empty['pagination']['total_pages'] === 0
);

check(
    'Empty search has no next page',
    $empty['pagination']['has_next'] === false
);

check(
    'Empty search has no previous page',
    $empty['pagination']['has_previous'] === false
);

/*
|--------------------------------------------------------------------------
| 7. Filtered sorting and pagination
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "7. FILTERED SORTING AND PAGINATION" . PHP_EOL;

$expectedVeganIds = array_map(
    'intval',
    $pdo->query("
        SELECT id
        FROM recipes
        WHERE dietary_type = 'Vegan'
        ORDER BY title ASC, id ASC
    ")->fetchAll(PDO::FETCH_COLUMN)
);

$veganCount = count($expectedVeganIds);

$filtered = $search->search([
    'dietary_type' => 'Vegan',
    'sort' => 'title_asc',
    'page' => 1,
    'limit' => 5
]);

check(
    'Filtered total matches database',
    $filtered['pagination']['total_records'] ===
    $veganCount
);

check(
    'Filtered first page is correctly sorted',
    recipeIds($filtered['records']) ===
    array_slice($expectedVeganIds, 0, 5)
);

check(
    'Filtered pagination count is correct',
    $filtered['pagination']['total_pages'] ===
    (int) ceil($veganCount / 5)
);

$secondPage = $search->search([
    'dietary_type' => 'Vegan',
    'sort' => 'title_asc',
    'page' => 2,
    'limit' => 5
]);

check(
    'Filtered second page uses correct offset',
    recipeIds($secondPage['records']) ===
    array_slice($expectedVeganIds, 5, 5)
);

/*
|--------------------------------------------------------------------------
| 8. Invalid pagination and sorting
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "8. INVALID PARAMETERS" . PHP_EOL;

$invalidCases = [

    ['page' => 0],

    ['page' => -1],

    ['page' => 100001],

    ['page' => 'abc'],

    ['page' => 1.5],

    ['page' => null],

    ['limit' => 0],

    ['limit' => -1],

    ['limit' => 101],

    ['limit' => 'invalid'],

    ['limit' => true],

    ['limit' => null],

    ['sort' => 'random'],

    ['sort' => 'NEWEST'],

    ['sort' => null],

    ['sort' => 'id DESC; DROP TABLE recipes']
];

foreach ($invalidCases as $index => $filters) {

    try {

        $search->search($filters);

        check(
            'Invalid parameter rejected: ' .
            ($index + 1),
            false
        );

    } catch (InvalidArgumentException $exception) {

        check(
            'Invalid parameter rejected: ' .
            ($index + 1),
            true
        );
    }
}

/*
|--------------------------------------------------------------------------
| 9. Numeric string normalization
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "9. NUMERIC STRING NORMALIZATION" . PHP_EOL;

$normalized = $search->search([
    'page' => '2',
    'limit' => '5'
]);

check(
    'Page string converted to integer',
    $normalized['filters']['page'] === 2
);

check(
    'Limit string converted to integer',
    $normalized['filters']['limit'] === 5
);

/*
|--------------------------------------------------------------------------
| 10. Database preservation
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "10. DATABASE PRESERVATION" . PHP_EOL;

$finalCount = (int) $pdo->query("
    SELECT COUNT(*)
    FROM recipes
")->fetchColumn();

check(
    'Recipe count unchanged',
    $finalCount === $initialCount
);

check(
    'Search count matches database',
    $search->countMatching() === $finalCount
);

/*
|--------------------------------------------------------------------------
| Final report
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "SORTING AND PAGINATION TEST RESULTS" . PHP_EOL;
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