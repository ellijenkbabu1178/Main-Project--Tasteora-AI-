<?php

declare(strict_types=1);

require_once __DIR__ .
    '/../backend/models/RecipeSearchMetadata.php';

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

$pdo = getDatabaseConnection();

$model = new RecipeSearchMetadata();

$initialCount = (int) $pdo->query("
    SELECT COUNT(*)
    FROM recipes
")->fetchColumn();

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "TASTEORA AI - SEARCH METADATA TESTS" . PHP_EOL;
echo "========================================" . PHP_EOL;

/*
|--------------------------------------------------------------------------
| 1. Grouped filter options
|--------------------------------------------------------------------------
*/

$groups = [

    'category' => $model->getCategories(),

    'region' => $model->getRegions(),

    'dietary_type' => $model->getDietaryTypes(),

    'difficulty' => $model->getDifficulties()
];

foreach ($groups as $column => $options) {

    echo PHP_EOL;
    echo strtoupper($column) . PHP_EOL;

    $expected = $pdo->query("
        SELECT COUNT(DISTINCT {$column})
        FROM recipes
        WHERE {$column} IS NOT NULL
        AND TRIM({$column}) <> ''
    ")->fetchColumn();

    check(
        "{$column}: correct number of options",
        count($options) === (int) $expected
    );

    $validStructure = true;
    $validCounts = true;

    foreach ($options as $option) {

        if (
            !isset(
                $option['value'],
                $option['label'],
                $option['recipe_count']
            ) ||
            !is_int($option['recipe_count']) ||
            $option['recipe_count'] < 1
        ) {

            $validStructure = false;
            continue;
        }

        $statement = $pdo->prepare("
            SELECT COUNT(*)
            FROM recipes
            WHERE {$column} = :value
        ");

        $statement->execute([
            'value' => $option['value']
        ]);

        if (
            $option['recipe_count'] !==
            (int) $statement->fetchColumn()
        ) {

            $validCounts = false;
        }
    }

    check(
        "{$column}: valid option structure",
        $validStructure
    );

    check(
        "{$column}: correct recipe counts",
        $validCounts
    );

    $values = array_column(
        $options,
        'value'
    );

    check(
        "{$column}: no duplicate options",
        count($values) ===
        count(array_unique($values))
    );

    $expectedTotal = (int) $pdo->query("
        SELECT COUNT(*)
        FROM recipes
        WHERE {$column} IS NOT NULL
        AND TRIM({$column}) <> ''
    ")->fetchColumn();

    check(
        "{$column}: correct aggregate count",
        array_sum(
            array_column($options, 'recipe_count')
        ) === $expectedTotal
    );
}

/*
|--------------------------------------------------------------------------
| 2. Time ranges
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "TIME RANGES" . PHP_EOL;

$ranges = $model->getTimeRanges();

$expressions = [

    'prep_time' => 'prep_time',

    'cooking_time' => 'cooking_time',

    'total_time' => '(prep_time + cooking_time)'
];

foreach ($expressions as $key => $expression) {

    $expected = $pdo->query("
        SELECT
            MIN({$expression}) AS minimum,
            MAX({$expression}) AS maximum
        FROM recipes
    ")->fetch(PDO::FETCH_ASSOC);

    $minimum = $expected['minimum'] === null
        ? null
        : (int) $expected['minimum'];

    $maximum = $expected['maximum'] === null
        ? null
        : (int) $expected['maximum'];

    check(
        "{$key}: correct minimum",
        $ranges[$key]['min'] === $minimum
    );

    check(
        "{$key}: correct maximum",
        $ranges[$key]['max'] === $maximum
    );

    check(
        "{$key}: correct unit",
        $ranges[$key]['unit'] === 'minutes'
    );

    check(
        "{$key}: valid range",
        (
            $minimum === null &&
            $maximum === null
        ) ||
        (
            $minimum !== null &&
            $maximum !== null &&
            $minimum <= $maximum
        )
    );
}

/*
|--------------------------------------------------------------------------
| 3. Serving size range
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "SERVING RANGE" . PHP_EOL;

$servings = $model->getServingRange();

$expectedServings = $pdo->query("
    SELECT
        MIN(servings) AS minimum,
        MAX(servings) AS maximum
    FROM recipes
")->fetch(PDO::FETCH_ASSOC);

check(
    'Correct minimum servings',
    $servings['min'] === (
        $expectedServings['minimum'] === null
            ? null
            : (int) $expectedServings['minimum']
    )
);

check(
    'Correct maximum servings',
    $servings['max'] === (
        $expectedServings['maximum'] === null
            ? null
            : (int) $expectedServings['maximum']
    )
);

check(
    'Correct serving unit',
    $servings['unit'] === 'servings'
);

/*
|--------------------------------------------------------------------------
| 4. Ingredient metadata
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "INGREDIENT OPTIONS" . PHP_EOL;

$totalIngredients = (int) $pdo->query("
    SELECT COUNT(*)
    FROM ingredients
")->fetchColumn();

foreach ([1, 5, 10, 50, 100] as $limit) {

    $ingredients = $model->getIngredientOptions(
        $limit
    );

    check(
        "Ingredient limit {$limit} respected",
        count($ingredients) ===
        min($limit, $totalIngredients)
    );

    $ids = array_column($ingredients, 'id');

    check(
        "Ingredient limit {$limit}: no duplicates",
        count($ids) === count(array_unique($ids))
    );
}

$ingredients = $model->getIngredientOptions();

$validCounts = true;
$validOrder = true;
$previousCount = PHP_INT_MAX;

$statement = $pdo->prepare("
    SELECT COUNT(DISTINCT recipe_id)
    FROM recipe_ingredients
    WHERE ingredient_id = :id
");

foreach ($ingredients as $ingredient) {

    $statement->execute([
        'id' => $ingredient['id']
    ]);

    $expectedCount =
        (int) $statement->fetchColumn();

    if (
        $ingredient['recipe_count'] !==
        $expectedCount
    ) {

        $validCounts = false;
    }

    if (
        $ingredient['recipe_count'] >
        $previousCount
    ) {

        $validOrder = false;
    }

    $previousCount =
        $ingredient['recipe_count'];
}

check(
    'Ingredient usage counts match database',
    $validCounts
);

check(
    'Ingredients ordered by usage count',
    $validOrder
);

foreach ([0, -1, 101] as $invalidLimit) {

    try {

        $model->getIngredientOptions(
            $invalidLimit
        );

        check(
            "Invalid ingredient limit {$invalidLimit}",
            false
        );

    } catch (InvalidArgumentException $exception) {

        check(
            "Invalid ingredient limit {$invalidLimit}",
            true
        );
    }
}

/*
|--------------------------------------------------------------------------
| 5. Sorting and matching options
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "SORTING AND MATCHING OPTIONS" . PHP_EOL;

$sortOptions = $model->getSortOptions();

check(
    'All supported sorting options included',
    array_column($sortOptions, 'value') ===
    RecipeSearchValidator::getSortOptions()
);

check(
    'Nine sorting options available',
    count($sortOptions) === 9
);

check(
    'Ingredient matching modes available',
    array_column(
        $model->getIngredientMatchModes(),
        'value'
    ) === ['all', 'any']
);

/*
|--------------------------------------------------------------------------
| 6. Database summary
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "DATABASE SUMMARY" . PHP_EOL;

$summary = $model->getSummary();

check(
    'Correct total recipes',
    $summary['total_recipes'] ===
    $initialCount
);

check(
    'Correct total ingredients',
    $summary['total_ingredients'] ===
    $totalIngredients
);

$relationshipCount = (int) $pdo->query("
    SELECT COUNT(*)
    FROM recipe_ingredients
")->fetchColumn();

check(
    'Correct total relationships',
    $summary['total_relationships'] ===
    $relationshipCount
);

check(
    'Correct category count',
    $summary['total_categories'] ===
    count($model->getCategories())
);

check(
    'Correct region count',
    $summary['total_regions'] ===
    count($model->getRegions())
);

check(
    'Correct dietary type count',
    $summary['total_dietary_types'] ===
    count($model->getDietaryTypes())
);

check(
    'Correct difficulty count',
    $summary['total_difficulties'] ===
    count($model->getDifficulties())
);

$linkedRecipes = (int) $pdo->query("
    SELECT COUNT(DISTINCT recipe_id)
    FROM recipe_ingredients
")->fetchColumn();

check(
    'Correct recipes with ingredients',
    $summary['recipes_with_ingredients'] ===
    $linkedRecipes
);

check(
    'Correct recipes without ingredients',
    $summary['recipes_without_ingredients'] ===
    ($initialCount - $linkedRecipes)
);

/*
|--------------------------------------------------------------------------
| 7. Complete metadata structure
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "COMPLETE METADATA" . PHP_EOL;

$metadata = $model->getMetadata();

$requiredKeys = [

    'summary',

    'categories',

    'regions',

    'dietary_types',

    'difficulties',

    'time_ranges',

    'serving_range',

    'ingredients',

    'ingredient_match_modes',

    'sort_options',

    'pagination',

    'validation_limits'
];

foreach ($requiredKeys as $key) {

    check(
        "Metadata contains {$key}",
        array_key_exists($key, $metadata)
    );
}

check(
    'Default page is one',
    $metadata['pagination']['default_page'] === 1
);

check(
    'Default limit is ten',
    $metadata['pagination']['default_limit'] === 10
);

check(
    'Maximum limit is one hundred',
    $metadata['pagination']['maximum_limit'] === 100
);

check(
    'Maximum page is one hundred thousand',
    $metadata['pagination']['maximum_page'] === 100000
);

$json = json_encode(
    $metadata,
    JSON_UNESCAPED_UNICODE |
    JSON_THROW_ON_ERROR
);

check(
    'Metadata supports JSON encoding',
    is_string($json) && $json !== ''
);

check(
    'Metadata survives JSON round trip',
    json_decode(
        $json,
        true,
        512,
        JSON_THROW_ON_ERROR
    ) === $metadata
);

/*
|--------------------------------------------------------------------------
| 8. Database preservation
|--------------------------------------------------------------------------
*/

$finalCount = (int) $pdo->query("
    SELECT COUNT(*)
    FROM recipes
")->fetchColumn();

check(
    'Recipe count unchanged',
    $initialCount === $finalCount
);

/*
|--------------------------------------------------------------------------
| Final report
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "SEARCH METADATA TEST RESULTS" . PHP_EOL;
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