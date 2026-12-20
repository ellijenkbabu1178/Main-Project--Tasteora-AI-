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

function getIngredientId(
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
            "Required ingredient not found: {$name}"
        );
    }

    return (int) $id;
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
    array $ingredientIds,
    string $mode
): array {
    /*
     * Independent SQL reference implementation.
     */

    $ingredientIds = array_values(
        array_unique($ingredientIds)
    );

    if ($ingredientIds === []) {

        return array_map(
            'intval',
            $pdo->query("
                SELECT id
                FROM recipes
                ORDER BY id ASC
            ")->fetchAll(PDO::FETCH_COLUMN)
        );
    }

    $placeholders = implode(
        ', ',
        array_fill(
            0,
            count($ingredientIds),
            '?'
        )
    );

    $sql = "
        SELECT r.id
        FROM recipes r
        INNER JOIN recipe_ingredients ri
            ON ri.recipe_id = r.id
        WHERE ri.ingredient_id IN (
            {$placeholders}
        )
        GROUP BY r.id
    ";

    $parameters = $ingredientIds;

    if ($mode === 'all') {

        $sql .= "
            HAVING COUNT(
                DISTINCT ri.ingredient_id
            ) = ?
        ";

        $parameters[] = count($ingredientIds);
    }

    $sql .= ' ORDER BY r.id ASC';

    $statement = $pdo->prepare($sql);

    foreach ($parameters as $index => $value) {

        $statement->bindValue(
            $index + 1,
            $value,
            PDO::PARAM_INT
        );
    }

    $statement->execute();

    return array_map(
        'intval',
        $statement->fetchAll(PDO::FETCH_COLUMN)
    );
}

function verifyMatch(
    RecipeSearch $search,
    PDO $pdo,
    string $label,
    array $ingredientIds,
    string $mode
): void {
    $expectedIds = getExpectedIds(
        $pdo,
        $ingredientIds,
        $mode
    );

    $filters = [
        'ingredients' => $ingredientIds,
        'ingredient_match' => $mode,
        'limit' => 100
    ];

    $result = $search->search($filters);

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
echo "TASTEORA AI - INGREDIENT MATCHING" . PHP_EOL;
echo "========================================" . PHP_EOL;

$pdo = getDatabaseConnection();

$search = new RecipeSearch();

$initialCount = $search->countMatching();

if ($initialCount > 100) {

    throw new RuntimeException(
        'This test suite requires a maximum of 100 recipes.'
    );
}

$coconutId = getIngredientId(
    $pdo,
    'Coconut'
);

$riceFlourId = getIngredientId(
    $pdo,
    'Rice Flour'
);

$saltId = getIngredientId(
    $pdo,
    'Salt'
);

$waterId = getIngredientId(
    $pdo,
    'Water'
);

echo PHP_EOL;
echo "Coconut ID    : {$coconutId}" . PHP_EOL;
echo "Rice Flour ID : {$riceFlourId}" . PHP_EOL;
echo "Salt ID       : {$saltId}" . PHP_EOL;
echo "Water ID      : {$waterId}" . PHP_EOL;

/*
|--------------------------------------------------------------------------
| 1. Single Ingredient Matching
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "1. SINGLE INGREDIENT MATCHING" . PHP_EOL;

$singleIngredients = [
    'Coconut' => $coconutId,
    'Rice Flour' => $riceFlourId,
    'Salt' => $saltId,
    'Water' => $waterId
];

foreach ($singleIngredients as $name => $id) {

    verifyMatch(
        $search,
        $pdo,
        "Single ingredient: {$name}",
        [$id],
        'all'
    );
}

/*
|--------------------------------------------------------------------------
| 2. Match ALL Ingredients
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "2. MATCH ALL INGREDIENTS" . PHP_EOL;

$ingredientGroups = [

    [$coconutId, $riceFlourId],

    [$coconutId, $saltId],

    [$riceFlourId, $saltId, $waterId],

    [$coconutId, $riceFlourId, $saltId, $waterId]
];

foreach ($ingredientGroups as $index => $ids) {

    verifyMatch(
        $search,
        $pdo,
        'Match ALL group ' . ($index + 1),
        $ids,
        'all'
    );
}

/*
|--------------------------------------------------------------------------
| 3. Match ANY Ingredients
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "3. MATCH ANY INGREDIENTS" . PHP_EOL;

foreach ($ingredientGroups as $index => $ids) {

    verifyMatch(
        $search,
        $pdo,
        'Match ANY group ' . ($index + 1),
        $ids,
        'any'
    );
}

/*
|--------------------------------------------------------------------------
| 4. Compare ALL and ANY
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "4. COMPARE ALL AND ANY" . PHP_EOL;

foreach ($ingredientGroups as $index => $ids) {

    $all = $search->search([
        'ingredients' => $ids,
        'ingredient_match' => 'all',
        'limit' => 100
    ]);

    $any = $search->search([
        'ingredients' => $ids,
        'ingredient_match' => 'any',
        'limit' => 100
    ]);

    check(
        'ALL results are contained in ANY results: ' .
        ($index + 1),

        array_diff(
            getRecipeIds($all),
            getRecipeIds($any)
        ) === []
    );

    check(
        'ANY count is at least ALL count: ' .
        ($index + 1),

        $any['pagination']['total_records'] >=
        $all['pagination']['total_records']
    );
}

/*
|--------------------------------------------------------------------------
| 5. Duplicate Ingredient Handling
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "5. DUPLICATE INGREDIENT HANDLING" . PHP_EOL;

$normal = $search->search([
    'ingredients' => [
        $coconutId,
        $riceFlourId
    ],
    'ingredient_match' => 'all',
    'limit' => 100
]);

$duplicate = $search->search([
    'ingredients' => [
        $coconutId,
        $riceFlourId,
        $coconutId,
        $riceFlourId
    ],
    'ingredient_match' => 'all',
    'limit' => 100
]);

check(
    'Duplicate IDs do not change matching recipes',
    getRecipeIds($normal) ===
    getRecipeIds($duplicate)
);

check(
    'Duplicate IDs removed during normalization',
    count($duplicate['filters']['ingredients']) === 2
);

check(
    'Duplicate IDs do not change total count',
    $normal['pagination']['total_records'] ===
    $duplicate['pagination']['total_records']
);

/*
|--------------------------------------------------------------------------
| 6. CSV and Array Input
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "6. CSV AND ARRAY INPUT" . PHP_EOL;

$csv = $search->search([
    'ingredients' =>
        "{$coconutId}, {$riceFlourId}",
    'limit' => 100
]);

$array = $search->search([
    'ingredients' => [
        $coconutId,
        $riceFlourId
    ],
    'limit' => 100
]);

check(
    'CSV and array return identical recipes',
    getRecipeIds($csv) === getRecipeIds($array)
);

check(
    'CSV and array normalize identically',
    $csv['filters']['ingredients'] ===
    $array['filters']['ingredients']
);

check(
    'Default matching mode is ALL',
    $csv['filters']['ingredient_match'] === 'all'
);

/*
|--------------------------------------------------------------------------
| 7. Nonexistent Ingredient IDs
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "7. NONEXISTENT INGREDIENT IDS" . PHP_EOL;

$missingId = 2147483647;

$statement = $pdo->prepare("
    SELECT COUNT(*)
    FROM ingredients
    WHERE id = :id
");

$statement->execute([
    'id' => $missingId
]);

if ((int) $statement->fetchColumn() !== 0) {

    throw new RuntimeException(
        'The missing-ID test value already exists.'
    );
}

foreach (['all', 'any'] as $mode) {

    verifyMatch(
        $search,
        $pdo,
        "Missing ingredient: {$mode}",
        [$missingId],
        $mode
    );

    verifyMatch(
        $search,
        $pdo,
        "Existing and missing ingredients: {$mode}",
        [$coconutId, $missingId],
        $mode
    );
}

/*
|--------------------------------------------------------------------------
| 8. Empty Ingredient Filters
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "8. EMPTY INGREDIENT FILTERS" . PHP_EOL;

foreach (['all', 'any'] as $mode) {

    foreach (['', []] as $emptyValue) {

        $result = $search->search([
            'ingredients' => $emptyValue,
            'ingredient_match' => $mode
        ]);

        check(
            "Empty ingredients do not restrict {$mode}",
            $result['pagination']['total_records'] ===
            $initialCount
        );

        check(
            "Empty ingredients normalize correctly: {$mode}",
            $result['filters']['ingredients'] === []
        );
    }
}

/*
|--------------------------------------------------------------------------
| 9. Combined Ingredient and Recipe Filters
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "9. COMBINED RECIPE FILTERS" . PHP_EOL;

$combinedFilters = [

    'dietary_type' => 'Vegan',

    'category' => 'Breakfast',

    'region' => 'Kerala',

    'difficulty' => 'Easy',

    'max_total_time' => 40,

    'min_servings' => 4
];

$baseIds = getExpectedIds(
    $pdo,
    [$coconutId],
    'all'
);

foreach ($combinedFilters as $field => $value) {

    $condition = match ($field) {

        'max_total_time' =>
            '(prep_time + cooking_time) <= :value',

        'min_servings' =>
            'servings >= :value',

        default =>
            "{$field} = :value"
    };

    $statement = $pdo->prepare("
        SELECT id
        FROM recipes
        WHERE {$condition}
        ORDER BY id ASC
    ");

    $statement->bindValue(
        ':value',
        $value,
        is_int($value)
            ? PDO::PARAM_INT
            : PDO::PARAM_STR
    );

    $statement->execute();

    $filterIds = array_map(
        'intval',
        $statement->fetchAll(PDO::FETCH_COLUMN)
    );

    $expectedIds = array_values(
        array_intersect(
            $baseIds,
            $filterIds
        )
    );

    sort($expectedIds, SORT_NUMERIC);

    $result = $search->search([
        'ingredients' => [$coconutId],
        'ingredient_match' => 'all',
        $field => $value,
        'limit' => 100
    ]);

    check(
        "Ingredient combined with {$field}: correct IDs",
        getRecipeIds($result) === $expectedIds
    );

    check(
        "Ingredient combined with {$field}: correct count",
        $result['pagination']['total_records'] ===
        count($expectedIds)
    );
}

/*
|--------------------------------------------------------------------------
| 10. Original Puttu Recipe
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "10. ORIGINAL PUTTU RECIPE" . PHP_EOL;

$puttu = $search->search([
    'q' => 'Kerala Puttu',
    'ingredients' => [
        $coconutId,
        $riceFlourId,
        $saltId,
        $waterId
    ],
    'ingredient_match' => 'all',
    'limit' => 100
]);

check(
    'Puttu contains all four expected ingredients',
    in_array(
        'Kerala Puttu',
        array_column($puttu['records'], 'title'),
        true
    )
);

$puttuVegan = $search->search([
    'q' => 'Kerala Puttu',
    'ingredients' => [
        $coconutId,
        $riceFlourId
    ],
    'ingredient_match' => 'all',
    'dietary_type' => 'Vegan',
    'max_total_time' => 35,
    'limit' => 100
]);

check(
    'Puttu matches ingredient, diet and time filters',
    in_array(
        'Kerala Puttu',
        array_column($puttuVegan['records'], 'title'),
        true
    )
);

$puttuWrongDiet = $search->search([
    'q' => 'Kerala Puttu',
    'ingredients' => [$coconutId],
    'dietary_type' => 'Non-Vegetarian',
    'limit' => 100
]);

check(
    'Puttu excluded by incompatible dietary filter',
    !in_array(
        'Kerala Puttu',
        array_column(
            $puttuWrongDiet['records'],
            'title'
        ),
        true
    )
);

/*
|--------------------------------------------------------------------------
| 11. Invalid Ingredient Filters
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "11. INVALID INGREDIENT FILTERS" . PHP_EOL;

$invalidFilters = [

    ['ingredients' => '0'],

    ['ingredients' => '-1'],

    ['ingredients' => '1,abc'],

    ['ingredients' => '1,2.5'],

    ['ingredients' => '1,,2'],

    ['ingredients' => '1,2,'],

    ['ingredients' => true],

    ['ingredients' => null],

    ['ingredients' => [[1], 2]],

    ['ingredients' => ['id' => 1]],

    ['ingredients' => range(1, 21)],

    ['ingredients' => '2147483648'],

    ['ingredients' => '1 OR 1=1'],

    ['ingredient_match' => 'both'],

    ['ingredient_match' => 'ALL'],

    ['ingredient_match' => null]
];

foreach ($invalidFilters as $index => $filters) {

    try {

        $search->search($filters);

        check(
            'Invalid ingredient filter rejected: ' .
            ($index + 1),

            false
        );

    } catch (InvalidArgumentException $exception) {

        check(
            'Invalid ingredient filter rejected: ' .
            ($index + 1),

            true
        );
    }
}

/*
|--------------------------------------------------------------------------
| 12. SQL Parameter Safety
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "12. SQL PARAMETER SAFETY" . PHP_EOL;

$query = $search->buildQuery([
    'ingredients' => [
        $coconutId,
        $riceFlourId
    ],
    'ingredient_match' => 'all'
]);

check(
    'First ingredient placeholder exists',
    str_contains(
        $query['sql'],
        ':ingredient_0'
    )
);

check(
    'Second ingredient placeholder exists',
    str_contains(
        $query['sql'],
        ':ingredient_1'
    )
);

check(
    'Ingredient parameters are integers',
    is_int($query['parameters']['ingredient_0']) &&
    is_int($query['parameters']['ingredient_1'])
);

check(
    'Required ingredient count is two',
    $query['parameters']['ingredient_count'] === 2
);

/*
|--------------------------------------------------------------------------
| 13. Result Integrity
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "13. RESULT INTEGRITY" . PHP_EOL;

$result = $search->search([
    'ingredients' => [
        $coconutId,
        $riceFlourId,
        $saltId
    ],
    'ingredient_match' => 'any',
    'limit' => 100
]);

$ids = getRecipeIds($result);

check(
    'No duplicate recipes in matching results',
    count($ids) === count(array_unique($ids))
);

$statement = $pdo->prepare("
    SELECT COUNT(*)
    FROM recipe_ingredients
    WHERE recipe_id = :id
");

$allCountsCorrect = true;

foreach ($result['records'] as $recipe) {

    $statement->execute([
        'id' => $recipe['id']
    ]);

    $expectedCount =
        (int) $statement->fetchColumn();

    if (
        $recipe['ingredient_count'] !==
        $expectedCount
    ) {

        $allCountsCorrect = false;

        break;
    }
}

check(
    'Ingredient counts match database relationships',
    $result['records'] !== [] &&
    $allCountsCorrect
);

check(
    'Recipe count unchanged after testing',
    $search->countMatching() === $initialCount
);

/*
|--------------------------------------------------------------------------
| Final Results
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "INGREDIENT MATCHING TEST RESULTS" . PHP_EOL;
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