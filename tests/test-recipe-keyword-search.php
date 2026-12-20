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
    $ids = array_column($result['records'], 'id');

    sort($ids, SORT_NUMERIC);

    return $ids;
}

function showResults(string $keyword, array $result): void
{
    echo PHP_EOL;

    echo "Keyword: {$keyword}" . PHP_EOL;

    echo "Matching recipes: " .
        $result['pagination']['total_records'] .
        PHP_EOL;

    foreach ($result['records'] as $recipe) {

        echo " - " . $recipe['title'] . PHP_EOL;
    }
}

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "TASTEORA AI - KEYWORD SEARCH TESTS" . PHP_EOL;
echo "========================================" . PHP_EOL;

$search = new RecipeSearch();

$pdo = getDatabaseConnection();

$initialRecipeCount = $search->countMatching();

/*
|--------------------------------------------------------------------------
| 1. Recipe Title Search
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "1. RECIPE TITLE SEARCH" . PHP_EOL;

$fullTitle = $search->search([
    'q' => 'Kerala Puttu',
    'limit' => 100
]);

check(
    'Full title returns matching recipes',
    $fullTitle['pagination']['total_records'] > 0
);

check(
    'Kerala Puttu appears in full title results',
    in_array(
        'Kerala Puttu',
        array_column($fullTitle['records'], 'title'),
        true
    )
);

$partialTitle = $search->search([
    'q' => 'puttu',
    'limit' => 100
]);

check(
    'Partial title returns matching recipes',
    $partialTitle['pagination']['total_records'] > 0
);

check(
    'Kerala Puttu appears in partial results',
    in_array(
        'Kerala Puttu',
        array_column($partialTitle['records'], 'title'),
        true
    )
);

showResults('puttu', $partialTitle);

/*
|--------------------------------------------------------------------------
| 2. Case-Insensitive Search
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "2. CASE-INSENSITIVE SEARCH" . PHP_EOL;

$lowercase = $search->search([
    'q' => 'puttu',
    'limit' => 100
]);

$uppercase = $search->search([
    'q' => 'PUTTU',
    'limit' => 100
]);

$mixedCase = $search->search([
    'q' => 'PuTtU',
    'limit' => 100
]);

check(
    'Lowercase and uppercase results match',
    getRecipeIds($lowercase) ===
    getRecipeIds($uppercase)
);

check(
    'Lowercase and mixed-case results match',
    getRecipeIds($lowercase) ===
    getRecipeIds($mixedCase)
);

check(
    'Case-insensitive result totals match',
    $lowercase['pagination']['total_records'] ===
    $uppercase['pagination']['total_records']
);

/*
|--------------------------------------------------------------------------
| 3. Whitespace Normalization
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "3. WHITESPACE NORMALIZATION" . PHP_EOL;

$whitespace = $search->search([
    'q' => '   puttu   ',
    'limit' => 100
]);

check(
    'Whitespace does not change results',
    getRecipeIds($whitespace) ===
    getRecipeIds($lowercase)
);

check(
    'Keyword normalized to puttu',
    $whitespace['filters']['q'] === 'puttu'
);

/*
|--------------------------------------------------------------------------
| 4. Recipe Description Search
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "4. DESCRIPTION SEARCH" . PHP_EOL;

$description = $search->search([
    'q' => 'steamed rice flour',
    'limit' => 100
]);

check(
    'Description keyword returns results',
    $description['pagination']['total_records'] > 0
);

check(
    'Puttu found through description',
    in_array(
        'Kerala Puttu',
        array_column($description['records'], 'title'),
        true
    )
);

/*
|--------------------------------------------------------------------------
| 5. English Ingredient Search
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "5. ENGLISH INGREDIENT SEARCH" . PHP_EOL;

$coconut = $search->search([
    'q' => 'Coconut',
    'limit' => 100
]);

check(
    'Coconut keyword returns recipes',
    $coconut['pagination']['total_records'] > 0
);

check(
    'Puttu appears in coconut search',
    in_array(
        'Kerala Puttu',
        array_column($coconut['records'], 'title'),
        true
    )
);

$statement = $pdo->prepare("
    SELECT DISTINCT ri.recipe_id
    FROM recipe_ingredients ri
    INNER JOIN ingredients i
        ON i.id = ri.ingredient_id
    WHERE i.name = :name
");

$statement->execute([
    'name' => 'Coconut'
]);

$expectedCoconutIds = array_map(
    'intval',
    $statement->fetchAll(PDO::FETCH_COLUMN)
);

$actualCoconutIds = getRecipeIds($coconut);

check(
    'Coconut relationships exist in database',
    $expectedCoconutIds !== []
);

check(
    'All coconut-linked recipes appear in results',
    array_diff(
        $expectedCoconutIds,
        $actualCoconutIds
    ) === []
);

showResults('Coconut', $coconut);

/*
|--------------------------------------------------------------------------
| 6. Malayalam Ingredient Search
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "6. MALAYALAM INGREDIENT SEARCH" . PHP_EOL;

$malayalam = $search->search([
    'q' => 'തേങ്ങ',
    'limit' => 100
]);

check(
    'Malayalam keyword returns recipes',
    $malayalam['pagination']['total_records'] > 0
);

check(
    'Puttu found using Malayalam ingredient name',
    in_array(
        'Kerala Puttu',
        array_column($malayalam['records'], 'title'),
        true
    )
);

check(
    'Malayalam keyword preserved correctly',
    $malayalam['filters']['q'] === 'തേങ്ങ'
);

check(
    'All coconut-linked recipes found in Malayalam search',
    array_diff(
        $expectedCoconutIds,
        getRecipeIds($malayalam)
    ) === []
);

showResults('തേങ്ങ', $malayalam);

/*
|--------------------------------------------------------------------------
| 7. Empty Keyword Search
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "7. EMPTY KEYWORD SEARCH" . PHP_EOL;

$empty = $search->search([
    'q' => '',
    'limit' => 100
]);

$blank = $search->search([
    'q' => '   ',
    'limit' => 100
]);

check(
    'Empty keyword returns all recipes',
    $empty['pagination']['total_records'] ===
    $initialRecipeCount
);

check(
    'Blank keyword returns all recipes',
    $blank['pagination']['total_records'] ===
    $initialRecipeCount
);

check(
    'Empty keyword normalized to null',
    $empty['filters']['q'] === null
);

check(
    'Blank keyword normalized to null',
    $blank['filters']['q'] === null
);

/*
|--------------------------------------------------------------------------
| 8. Unknown Keyword
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "8. UNKNOWN KEYWORD" . PHP_EOL;

$unknown = $search->search([
    'q' => 'unknown_recipe_8f7d9c2a'
]);

check(
    'Unknown keyword returns empty records',
    $unknown['records'] === []
);

check(
    'Unknown keyword total is zero',
    $unknown['pagination']['total_records'] === 0
);

check(
    'Unknown keyword total pages is zero',
    $unknown['pagination']['total_pages'] === 0
);

check(
    'Unknown keyword has no next page',
    $unknown['pagination']['has_next'] === false
);

/*
|--------------------------------------------------------------------------
| 9. SQL Wildcard Protection
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "9. SQL WILDCARD PROTECTION" . PHP_EOL;

$wildcards = [
    '%' => '%!%%',
    '_' => '%!_%',
    '!' => '%!!%',
    '100%_!' => '%100!%!_!!%'
];

foreach ($wildcards as $keyword => $expected) {

    $query = $search->buildQuery([
        'q' => $keyword
    ]);

    check(
        "Correct wildcard escaping: {$keyword}",
        $query['parameters']['keyword_title'] ===
        $expected
    );
}

$percentSearch = $search->search([
    'q' => '%'
]);

check(
    'Percent character does not match every recipe',
    $initialRecipeCount > 0 &&
    $percentSearch['pagination']['total_records'] <
    $initialRecipeCount
);

$underscoreSearch = $search->search([
    'q' => '_'
]);

check(
    'Underscore does not match every recipe',
    $initialRecipeCount > 0 &&
    $underscoreSearch['pagination']['total_records'] <
    $initialRecipeCount
);

/*
|--------------------------------------------------------------------------
| 10. Prepared Statement Safety
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "10. PREPARED STATEMENT SAFETY" . PHP_EOL;

$specialKeywords = [
    "puttu' OR '1'='1",
    "' OR 1=1 --",
    "test'; SELECT 1; --"
];

foreach ($specialKeywords as $index => $keyword) {

    $query = $search->buildQuery([
        'q' => $keyword
    ]);

    check(
        'Special keyword remains outside SQL: ' .
        ($index + 1),

        !str_contains($query['sql'], $keyword)
    );

    $result = $search->search([
        'q' => $keyword
    ]);

    check(
        'Special keyword returns no unexpected records: ' .
        ($index + 1),

        $result['pagination']['total_records'] === 0
    );
}

/*
|--------------------------------------------------------------------------
| 11. Duplicate Result Prevention
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "11. DUPLICATE RESULT PREVENTION" . PHP_EOL;

$ids = array_column(
    $coconut['records'],
    'id'
);

check(
    'Search results contain unique recipe IDs',
    count($ids) === count(array_unique($ids))
);

check(
    'Keyword count agrees with search total',
    $search->countMatching([
        'q' => 'Coconut'
    ]) === $coconut['pagination']['total_records']
);

/*
|--------------------------------------------------------------------------
| 12. Invalid Keyword Validation
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "12. INVALID KEYWORD VALIDATION" . PHP_EOL;

$invalidKeywords = [
    str_repeat('a', 151),
    ['puttu'],
    true,
    123,
    "puttu\0",
    "\xFF"
];

foreach ($invalidKeywords as $index => $keyword) {

    try {

        $search->search([
            'q' => $keyword
        ]);

        check(
            'Invalid keyword rejected: ' . ($index + 1),
            false
        );

    } catch (InvalidArgumentException $exception) {

        check(
            'Invalid keyword rejected: ' . ($index + 1),
            true
        );
    }
}

/*
|--------------------------------------------------------------------------
| 13. Database Preservation
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "13. DATABASE PRESERVATION" . PHP_EOL;

check(
    'Recipe count unchanged after keyword tests',
    $search->countMatching() === $initialRecipeCount
);

check(
    'Original Puttu recipe remains available',
    in_array(
        'Kerala Puttu',
        array_column(
            $search->search([
                'q' => 'Kerala Puttu',
                'limit' => 100
            ])['records'],
            'title'
        ),
        true
    )
);

/*
|--------------------------------------------------------------------------
| Final Results
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "KEYWORD SEARCH TEST RESULTS" . PHP_EOL;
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
