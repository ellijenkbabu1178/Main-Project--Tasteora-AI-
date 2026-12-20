<?php

declare(strict_types=1);

require_once __DIR__ .
    '/../backend/models/RecipeSearchSuggestion.php';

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

$model = new RecipeSearchSuggestion();

$initialCount = (int) $pdo->query("
    SELECT COUNT(*) FROM recipes
")->fetchColumn();

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "TASTEORA AI - AUTOCOMPLETE TESTS" . PHP_EOL;
echo "========================================" . PHP_EOL;

/*
|--------------------------------------------------------------------------
| 1. Basic recipe suggestions
|--------------------------------------------------------------------------
*/

$result = $model->suggest(
    'Puttu',
    'recipe',
    20
);

check(
    'Recipe suggestions returned',
    $result['returned'] > 0
);

check(
    'Kerala Puttu appears in suggestions',
    in_array(
        'Kerala Puttu',
        array_column(
            $result['suggestions'],
            'label'
        ),
        true
    )
);

check(
    'Recipe suggestion type is correct',
    array_diff(
        array_column(
            $result['suggestions'],
            'type'
        ),
        ['recipe']
    ) === []
);

/*
|--------------------------------------------------------------------------
| 2. Ingredient suggestions
|--------------------------------------------------------------------------
*/

$result = $model->suggest(
    'Coconut',
    'ingredient',
    20
);

check(
    'Ingredient suggestions returned',
    $result['returned'] > 0
);

check(
    'Coconut appears in suggestions',
    in_array(
        'Coconut',
        array_column(
            $result['suggestions'],
            'label'
        ),
        true
    )
);

check(
    'Exact ingredient match ranked first',
    ($result['suggestions'][0]['label'] ?? null)
    === 'Coconut'
);

check(
    'Exact match score equals 100',
    ($result['suggestions'][0]['score'] ?? null)
    === 100
);

/*
|--------------------------------------------------------------------------
| 3. Malayalam ingredient search
|--------------------------------------------------------------------------
*/

$result = $model->suggest(
    'തേങ്ങ',
    'ingredient',
    20
);

check(
    'Malayalam search returns suggestions',
    $result['returned'] > 0
);

check(
    'Malayalam search finds Coconut',
    in_array(
        'Coconut',
        array_column(
            $result['suggestions'],
            'label'
        ),
        true
    )
);

check(
    'Malayalam ingredient name preserved',
    in_array(
        'തേങ്ങ',
        array_column(
            $result['suggestions'],
            'malayalam_name'
        ),
        true
    )
);

/*
|--------------------------------------------------------------------------
| 4. Category and regional suggestions
|--------------------------------------------------------------------------
*/

$categories = $model->suggest(
    'Break',
    'category'
);

check(
    'Breakfast category found',
    in_array(
        'Breakfast',
        array_column(
            $categories['suggestions'],
            'label'
        ),
        true
    )
);

check(
    'Category type is correct',
    ($categories['suggestions'][0]['type'] ?? null)
    === 'category'
);

$regions = $model->suggest(
    'Kerala',
    'region'
);

check(
    'Kerala region found',
    in_array(
        'Kerala',
        array_column(
            $regions['suggestions'],
            'label'
        ),
        true
    )
);

check(
    'Region type is correct',
    ($regions['suggestions'][0]['type'] ?? null)
    === 'region'
);

/*
|--------------------------------------------------------------------------
| 5. Case and whitespace normalization
|--------------------------------------------------------------------------
*/

$lowercase = $model->suggest(
    'coconut',
    'ingredient'
);

$uppercase = $model->suggest(
    'COCONUT',
    'ingredient'
);

$whitespace = $model->suggest(
    '  coconut  ',
    'ingredient'
);

check(
    'Search is case insensitive',
    $lowercase['suggestions'] ===
    $uppercase['suggestions']
);

check(
    'Whitespace does not change results',
    $lowercase['suggestions'] ===
    $whitespace['suggestions']
);

check(
    'Keyword whitespace is removed',
    $whitespace['query'] === 'coconut'
);

/*
|--------------------------------------------------------------------------
| 6. Relevance ranking
|--------------------------------------------------------------------------
*/

$result = $model->suggest(
    'coco',
    'all',
    20
);

$scores = array_column(
    $result['suggestions'],
    'score'
);

$sortedScores = $scores;

rsort($sortedScores, SORT_NUMERIC);

check(
    'Suggestions ranked by descending score',
    $scores === $sortedScores
);

check(
    'Ranking scores use supported values',
    array_diff(
        $scores,
        [50, 80, 100]
    ) === []
);

check(
    'Prefix matches receive score 80',
    in_array(80, $scores, true)
);

/*
|--------------------------------------------------------------------------
| 7. Result limits
|--------------------------------------------------------------------------
*/

foreach ([1, 5, 10, 20] as $limit) {

    $result = $model->suggest(
        'co',
        'all',
        $limit
    );

    check(
        "Result limit {$limit} respected",
        count($result['suggestions']) <= $limit
    );

    check(
        "Returned count correct for limit {$limit}",
        $result['returned'] ===
        count($result['suggestions'])
    );

    check(
        "Total match count correct for limit {$limit}",
        $result['returned'] === min(
            $limit,
            $result['total_matches']
        )
    );
}

/*
|--------------------------------------------------------------------------
| 8. Empty and short keywords
|--------------------------------------------------------------------------
*/

foreach (['', ' ', 'a'] as $query) {

    $result = $model->suggest($query);

    check(
        'Short keyword returns empty suggestions: ' .
        json_encode($query),

        $result['suggestions'] === []
    );

    check(
        'Short keyword returns zero matches',
        $result['total_matches'] === 0
    );
}

$result = $model->suggest(
    'zzzz_nonexistent_987654321'
);

check(
    'Unknown keyword returns no suggestions',
    $result['suggestions'] === []
);

/*
|--------------------------------------------------------------------------
| 9. Invalid input validation
|--------------------------------------------------------------------------
*/

$invalidCases = [

    [str_repeat('a', 101), 'all', 10],

    ['Coconut', 'invalid', 10],

    ['Coconut', 'ALL', 10],

    ['Coconut', 'all', 0],

    ['Coconut', 'all', -1],

    ['Coconut', 'all', 21],

    ["Coco\x00nut", 'all', 10],

    ["Coco\nnut", 'all', 10],

    ["\xFF\xFE", 'all', 10]
];

foreach ($invalidCases as $index => $case) {

    try {

        $model->suggest(
            $case[0],
            $case[1],
            $case[2]
        );

        check(
            'Invalid input rejected: ' .
            ($index + 1),
            false
        );

    } catch (InvalidArgumentException $exception) {

        check(
            'Invalid input rejected: ' .
            ($index + 1),
            true
        );
    }
}

/*
|--------------------------------------------------------------------------
| 10. SQL wildcard and injection safety
|--------------------------------------------------------------------------
*/

foreach (
    ['%%', '__', '!!', "' OR 1=1 --"]
    as $query
) {

    $result = $model->suggest(
        $query,
        'all',
        20
    );

    $valid = true;

    foreach ($result['suggestions'] as $item) {

        $values = [
            $item['label'],
            $item['malayalam_name'] ?? ''
        ];

        $literalMatch = false;

        foreach ($values as $value) {

            if (
                mb_stripos(
                    $value,
                    $query,
                    0,
                    'UTF-8'
                ) !== false
            ) {

                $literalMatch = true;
            }
        }

        if (!$literalMatch) {
            $valid = false;
        }
    }

    check(
        "Literal keyword safely handled: {$query}",
        $valid
    );
}

/*
|--------------------------------------------------------------------------
| 11. Result structure
|--------------------------------------------------------------------------
*/

$result = $model->suggest(
    'Kerala',
    'all',
    20
);

foreach (
    [
        'query',
        'type',
        'limit',
        'total_matches',
        'returned',
        'suggestions'
    ] as $key
) {

    check(
        "Response contains {$key}",
        array_key_exists($key, $result)
    );
}

$validStructure = true;

foreach ($result['suggestions'] as $item) {

    foreach (
        ['type', 'id', 'label', 'value', 'score']
        as $key
    ) {

        if (!array_key_exists($key, $item)) {

            $validStructure = false;
        }
    }
}

check(
    'Suggestion records have valid structure',
    $result['suggestions'] !== [] &&
    $validStructure
);

$uniqueKeys = [];

foreach ($result['suggestions'] as $item) {

    $uniqueKeys[] =
        $item['type'] . ':' .
        ($item['id'] ?? $item['value']);
}

check(
    'No duplicate suggestion identities',
    count($uniqueKeys) ===
    count(array_unique($uniqueKeys))
);

/*
|--------------------------------------------------------------------------
| 12. Configuration and JSON compatibility
|--------------------------------------------------------------------------
*/

check(
    'Five supported suggestion types',
    $model->getTypes() === [
        'all',
        'recipe',
        'ingredient',
        'category',
        'region'
    ]
);

check(
    'Minimum query length is two',
    $model->getLimits()['minimum_query_length']
    === 2
);

check(
    'Maximum result limit is twenty',
    $model->getLimits()['maximum_limit']
    === 20
);

$json = json_encode(
    $result,
    JSON_UNESCAPED_UNICODE |
    JSON_THROW_ON_ERROR
);

check(
    'Suggestions survive JSON round trip',
    json_decode(
        $json,
        true,
        512,
        JSON_THROW_ON_ERROR
    ) === $result
);

/*
|--------------------------------------------------------------------------
| 13. Database preservation
|--------------------------------------------------------------------------
*/

$finalCount = (int) $pdo->query("
    SELECT COUNT(*) FROM recipes
")->fetchColumn();

check(
    'Database recipe count unchanged',
    $initialCount === $finalCount
);

/*
|--------------------------------------------------------------------------
| Final report
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "AUTOCOMPLETE TEST RESULTS" . PHP_EOL;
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