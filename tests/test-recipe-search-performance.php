<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit('CLI execution only.');
}

require_once __DIR__ .
    '/../backend/models/RecipeSearch.php';

require_once __DIR__ .
    '/../backend/models/RecipeSearchMetadata.php';

require_once __DIR__ .
    '/../backend/models/RecipeSearchSuggestion.php';

$pdo = getDatabaseConnection();

$search = new RecipeSearch();

$metadata = new RecipeSearchMetadata();

$suggestions = new RecipeSearchSuggestion();

$iterations = 20;

$failed = 0;

/*
|--------------------------------------------------------------------------
| Database baseline
|--------------------------------------------------------------------------
*/

function getDatabaseCounts(PDO $pdo): array
{
    $tables = [
        'recipes',
        'ingredients',
        'recipe_ingredients'
    ];

    $counts = [];

    foreach ($tables as $table) {

        $counts[$table] = (int) $pdo
            ->query("SELECT COUNT(*) FROM {$table}")
            ->fetchColumn();
    }

    return $counts;
}

$initialCounts = getDatabaseCounts($pdo);

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "TASTEORA AI - PERFORMANCE BENCHMARK" . PHP_EOL;
echo "========================================" . PHP_EOL;

foreach ($initialCounts as $table => $count) {

    echo "{$table}: {$count}" . PHP_EOL;
}

echo "Iterations per scenario: {$iterations}" .
    PHP_EOL;

/*
|--------------------------------------------------------------------------
| Benchmark helper
|--------------------------------------------------------------------------
*/

function benchmark(
    string $name,
    callable $operation,
    int $iterations
): array {

    $times = [];

    // Warm-up execution.

    $operation();

    for ($i = 0; $i < $iterations; $i++) {

        $start = hrtime(true);

        $operation();

        $end = hrtime(true);

        $times[] =
            ($end - $start) / 1000000;
    }

    sort($times, SORT_NUMERIC);

    $average =
        array_sum($times) / count($times);

    $p95Index = max(
        0,
        (int) ceil(count($times) * 0.95) - 1
    );

    return [

        'scenario' => $name,

        'iterations' => $iterations,

        'minimum_ms' => round(min($times), 3),

        'average_ms' => round($average, 3),

        'p95_ms' => round(
            $times[$p95Index],
            3
        ),

        'maximum_ms' => round(max($times), 3)
    ];
}

/*
|--------------------------------------------------------------------------
| Search benchmark scenarios
|--------------------------------------------------------------------------
*/

$scenarios = [

    'Default search' =>

        fn() => $search->search(),

    'Keyword search' =>

        fn() => $search->search([
            'q' => 'Coconut'
        ]),

    'Category filter' =>

        fn() => $search->search([
            'category' => 'Breakfast'
        ]),

    'Regional filter' =>

        fn() => $search->search([
            'region' => 'Kerala'
        ]),

    'Dietary filter' =>

        fn() => $search->search([
            'dietary_type' => 'Vegan'
        ]),

    'Difficulty filter' =>

        fn() => $search->search([
            'difficulty' => 'Easy'
        ]),

    'Combined filters' =>

        fn() => $search->search([
            'dietary_type' => 'Vegan',
            'difficulty' => 'Easy',
            'category' => 'Breakfast'
        ]),

    'Preparation time' =>

        fn() => $search->search([
            'max_prep_time' => 20
        ]),

    'Cooking time' =>

        fn() => $search->search([
            'max_cooking_time' => 30
        ]),

    'Total time' =>

        fn() => $search->search([
            'max_total_time' => 45
        ]),

    'Alphabetical sorting' =>

        fn() => $search->search([
            'sort' => 'title_asc'
        ]),

    'Fastest recipe sorting' =>

        fn() => $search->search([
            'sort' => 'fastest'
        ]),

    'Second page' =>

        fn() => $search->search([
            'page' => 2,
            'limit' => 10
        ]),

    'Maximum page size' =>

        fn() => $search->search([
            'limit' => 100
        ]),

    'Complete metadata' =>

        fn() => $metadata->getMetadata(),

    'Category metadata' =>

        fn() => $metadata->getCategories(),

    'Ingredient metadata' =>

        fn() => $metadata->getIngredientOptions(),

    'Recipe autocomplete' =>

        fn() => $suggestions->suggest(
            'Kerala',
            'recipe'
        ),

    'Ingredient autocomplete' =>

        fn() => $suggestions->suggest(
            'Coco',
            'ingredient'
        ),

    'Malayalam autocomplete' =>

        fn() => $suggestions->suggest(
            'തേങ്ങ',
            'ingredient'
        ),

    'All autocomplete types' =>

        fn() => $suggestions->suggest(
            'Coco',
            'all'
        ),

    'Unknown keyword' =>

        fn() => $search->search([
            'q' => 'zzzz_nonexistent_987654321'
        ])
];

/*
|--------------------------------------------------------------------------
| Dynamic ingredient IDs
|--------------------------------------------------------------------------
*/

$statement = $pdo->prepare("
    SELECT id
    FROM ingredients
    WHERE name = :name
");

$ingredientIds = [];

foreach (['Coconut', 'Rice Flour'] as $name) {

    $statement->execute([
        'name' => $name
    ]);

    $id = $statement->fetchColumn();

    if ($id !== false) {

        $ingredientIds[] = (int) $id;
    }
}

if (count($ingredientIds) === 2) {

    $scenarios['Single ingredient matching'] =

        fn() => $search->search([
            'ingredients' => [
                $ingredientIds[0]
            ]
        ]);

    $scenarios['ALL ingredient matching'] =

        fn() => $search->search([
            'ingredients' => $ingredientIds,
            'ingredient_match' => 'all'
        ]);

    $scenarios['ANY ingredient matching'] =

        fn() => $search->search([
            'ingredients' => $ingredientIds,
            'ingredient_match' => 'any'
        ]);

} else {

    echo "[WARNING] Ingredient benchmarks skipped." .
        PHP_EOL;

    $failed++;
}

/*
|--------------------------------------------------------------------------
| Execute benchmark scenarios
|--------------------------------------------------------------------------
*/

$results = [];

echo PHP_EOL;

printf(
    "%-30s %10s %10s %10s %10s\n",
    'Scenario',
    'Min ms',
    'Avg ms',
    'P95 ms',
    'Max ms'
);

echo str_repeat('-', 76) . PHP_EOL;

foreach ($scenarios as $name => $operation) {

    try {

        $result = benchmark(
            $name,
            $operation,
            $iterations
        );

        $results[] = $result;

        printf(
            "%-30s %10.3f %10.3f %10.3f %10.3f\n",

            $result['scenario'],

            $result['minimum_ms'],

            $result['average_ms'],

            $result['p95_ms'],

            $result['maximum_ms']
        );

    } catch (Throwable $exception) {

        echo "[FAIL] {$name}: " .
            $exception->getMessage() .
            PHP_EOL;

        $failed++;
    }
}

/*
|--------------------------------------------------------------------------
| Performance summary
|--------------------------------------------------------------------------
*/

if ($results !== []) {

    $averageTime = array_sum(
        array_column(
            $results,
            'average_ms'
        )
    ) / count($results);

    $ranked = $results;

    usort(
        $ranked,

        static fn(
            array $first,
            array $second
        ): int =>

            $second['average_ms']
            <=>
            $first['average_ms']
    );

    $slowest = $ranked[0];

    echo PHP_EOL;

    echo "Average scenario time: " .
        round($averageTime, 3) .
        " ms" . PHP_EOL;

    echo "Slowest scenario: " .
        $slowest['scenario'] .
        PHP_EOL;

    echo "Slowest average: " .
        $slowest['average_ms'] .
        " ms" . PHP_EOL;
}

/*
|--------------------------------------------------------------------------
| Database preservation
|--------------------------------------------------------------------------
*/

$finalCounts = getDatabaseCounts($pdo);

$databaseUnchanged =
    $initialCounts === $finalCounts;

if (!$databaseUnchanged) {

    $failed++;
}

/*
|--------------------------------------------------------------------------
| Final report
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "PERFORMANCE BENCHMARK RESULTS" . PHP_EOL;
echo "========================================" . PHP_EOL;

echo "Planned scenarios   : 25" . PHP_EOL;

echo "Completed scenarios : " .
    count($results) . PHP_EOL;

echo "Timed executions    : " .
    (count($results) * $iterations) .
    PHP_EOL;

echo "Failed checks       : {$failed}" .
    PHP_EOL;

echo "Database unchanged  : " .
    ($databaseUnchanged ? 'YES' : 'NO') .
    PHP_EOL;

echo "Status              : " .
    ($failed === 0 ? 'PASSED' : 'FAILED') .
    PHP_EOL;

echo "========================================" . PHP_EOL;

exit($failed === 0 ? 0 : 1);
