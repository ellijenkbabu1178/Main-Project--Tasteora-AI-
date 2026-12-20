<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit('CLI execution only.');
}

require_once __DIR__ .
    '/../../backend/config/database.php';

if (!extension_loaded('curl')) {
    exit("PHP cURL extension is required.\n");
}

$baseUrl = 'http://tasteora.local/api/v1';

$pdo = getDatabaseConnection();

$passed = 0;
$failed = 0;
$requestCount = 0;

/*
|--------------------------------------------------------------------------
| Assertion helper
|--------------------------------------------------------------------------
*/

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

/*
|--------------------------------------------------------------------------
| HTTP request helper
|--------------------------------------------------------------------------
*/

function request(
    string $path,
    array $query = [],
    string $method = 'GET'
): array {

    global $baseUrl, $requestCount;

    $requestCount++;

    $url = $baseUrl . $path;

    if ($query !== []) {

        $url .= '?' . http_build_query(
            $query,
            '',
            '&',
            PHP_QUERY_RFC3986
        );
    }

    $curl = curl_init($url);

    curl_setopt_array($curl, [

        CURLOPT_RETURNTRANSFER => true,

        CURLOPT_CUSTOMREQUEST => $method,

        CURLOPT_CONNECTTIMEOUT => 5,

        CURLOPT_TIMEOUT => 15,

        CURLOPT_FOLLOWLOCATION => false,

        CURLOPT_HTTPHEADER => [
            'Accept: application/json'
        ],

        CURLOPT_HEADER => true
    ]);

    $response = curl_exec($curl);

    if ($response === false) {

        $error = curl_error($curl);

        unset($curl);

        throw new RuntimeException(
            "HTTP request failed: {$error}"
        );
    }

    $status = (int) curl_getinfo(
        $curl,
        CURLINFO_HTTP_CODE
    );

    $headerSize = (int) curl_getinfo(
        $curl,
        CURLINFO_HEADER_SIZE
    );

    $headers = substr(
        $response,
        0,
        $headerSize
    );

    $body = substr(
        $response,
        $headerSize
    );

    unset($curl);

    $json = json_decode(
        $body,
        true
    );

    return [

        'status' => $status,

        'headers' => $headers,

        'body' => $body,

        'json' => $json
    ];
}

/*
|--------------------------------------------------------------------------
| Successful response verification
|--------------------------------------------------------------------------
*/

function isSuccessful(array $response): bool
{
    return

        $response['status'] === 200 &&

        is_array($response['json']) &&

        ($response['json']['success'] ?? false)
            === true &&

        array_key_exists(
            'data',
            $response['json']
        );
}

/*
|--------------------------------------------------------------------------
| Search result helpers
|--------------------------------------------------------------------------
*/

function getRecords(array $response): array
{
    return
        $response['json']['data']['records']
        ?? [];
}

function getIds(array $records): array
{
    return array_map(
        'intval',
        array_column($records, 'id')
    );
}

function sortedIds(array $ids): array
{
    sort($ids, SORT_NUMERIC);

    return $ids;
}

/*
|--------------------------------------------------------------------------
| Database preservation snapshot
|--------------------------------------------------------------------------
*/

function getDatabaseCounts(PDO $pdo): array
{
    $tables = [

        'users',

        'recipes',

        'ingredients',

        'recipe_ingredients',

        'favourites',

        'ratings_reviews',

        'recipe_submissions'
    ];

    $counts = [];

    foreach ($tables as $table) {

        $counts[$table] = (int) $pdo
            ->query(
                "SELECT COUNT(*) FROM {$table}"
            )
            ->fetchColumn();
    }

    return $counts;
}

$initialCounts = getDatabaseCounts($pdo);

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "TASTEORA AI - SEARCH API INTEGRATION" . PHP_EOL;
echo "========================================" . PHP_EOL;

/*
|--------------------------------------------------------------------------
| 1. Public endpoint availability
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "PUBLIC ENDPOINTS" . PHP_EOL;

$publicEndpoints = [

    '/health',

    '/recipes',

    '/recipes/search',

    '/recipes/filters',

    '/recipes/categories',

    '/recipes/regions',

    '/recipes/suggestions'
];

foreach ($publicEndpoints as $path) {

    $response = request($path);

    check(
        "Guest access: {$path}",
        isSuccessful($response)
    );

    check(
        "JSON content type: {$path}",
        stripos(
            $response['headers'],
            'Content-Type: application/json'
        ) !== false
    );
}

/*
|--------------------------------------------------------------------------
| 2. Keyword search
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "KEYWORD SEARCH" . PHP_EOL;

$response = request(
    '/recipes/search',
    [
        'q' => 'Puttu',
        'limit' => 100
    ]
);

$records = getRecords($response);

check(
    'Keyword search successful',
    isSuccessful($response)
);

check(
    'Keyword search returns recipes',
    count($records) > 0
);

check(
    'Kerala Puttu is included',
    in_array(
        'Kerala Puttu',
        array_column($records, 'title'),
        true
    )
);

$unknown = request(
    '/recipes/search',
    [
        'q' => 'zzzz_nonexistent_987654321'
    ]
);

check(
    'Unknown keyword returns HTTP 200',
    isSuccessful($unknown)
);

check(
    'Unknown keyword returns no recipes',
    getRecords($unknown) === []
);

/*
|--------------------------------------------------------------------------
| 3. Combined filtering accuracy
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "COMBINED FILTERS" . PHP_EOL;

$filters = [

    'category' => 'Breakfast',

    'dietary_type' => 'Vegan',

    'difficulty' => 'Easy',

    'max_total_time' => 45,

    'limit' => 100
];

$response = request(
    '/recipes/search',
    $filters
);

$records = getRecords($response);

check(
    'Combined filter request successful',
    isSuccessful($response)
);

$statement = $pdo->prepare("
    SELECT id
    FROM recipes
    WHERE category = :category
    AND dietary_type = :dietary_type
    AND difficulty = :difficulty
    AND prep_time + cooking_time <= :total_time
");

$statement->execute([

    'category' => 'Breakfast',

    'dietary_type' => 'Vegan',

    'difficulty' => 'Easy',

    'total_time' => 45
]);

$expectedIds = array_map(
    'intval',
    $statement->fetchAll(PDO::FETCH_COLUMN)
);

$actualIds = getIds($records);

check(
    'Combined filter count matches database',
    (
        $response['json']['data']['pagination']
            ['total_records'] ?? -1
    ) === count($expectedIds)
);

check(
    'Combined filter returns correct number of page records',
    count($actualIds) ===
    min(100, count($expectedIds))
);

if (count($expectedIds) <= 100) {

    check(
        'Combined filter IDs match database',
        sortedIds($actualIds) ===
        sortedIds($expectedIds)
    );

} else {

    check(
        'Returned IDs belong to expected result set',
        array_diff(
            $actualIds,
            $expectedIds
        ) === []
    );
}

$valid = true;

foreach ($records as $recipe) {

    if (

        strcasecmp(
            $recipe['category'] ?? '',
            'Breakfast'
        ) !== 0 ||

        ($recipe['dietary_type'] ?? null)
            !== 'Vegan' ||

        ($recipe['difficulty'] ?? null)
            !== 'Easy' ||

        ($recipe['total_time'] ?? null)
            === null ||

        $recipe['total_time'] > 45

    ) {

        $valid = false;
    }
}

check(
    'Every returned recipe satisfies all filters',
    $valid
);

/*
|--------------------------------------------------------------------------
| 4. Ingredient matching
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "INGREDIENT MATCHING" . PHP_EOL;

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

check(
    'Required test ingredients exist',
    count($ingredientIds) === 2
);

if (count($ingredientIds) === 2) {

    $matchingTotals = [];

    foreach (['all', 'any'] as $mode) {

        $response = request(
            '/recipes/search',
            [
                'ingredients' =>
                    implode(',', $ingredientIds),

                'ingredient_match' => $mode,

                'limit' => 100
            ]
        );

        check(
            "{$mode}: HTTP request successful",
            isSuccessful($response)
        );

        $requiredCount =
            $mode === 'all' ? 2 : 1;

        $statement = $pdo->prepare("
            SELECT recipe_id
            FROM recipe_ingredients
            WHERE ingredient_id IN (?, ?)
            GROUP BY recipe_id
            HAVING COUNT(
                DISTINCT ingredient_id
            ) >= ?
        ");

        $statement->bindValue(
            1,
            $ingredientIds[0],
            PDO::PARAM_INT
        );

        $statement->bindValue(
            2,
            $ingredientIds[1],
            PDO::PARAM_INT
        );

        $statement->bindValue(
            3,
            $requiredCount,
            PDO::PARAM_INT
        );

        $statement->execute();

        $expectedIds = array_map(
            'intval',
            $statement->fetchAll(
                PDO::FETCH_COLUMN
            )
        );

        $actualIds = getIds(
            getRecords($response)
        );

        $total =
            $response['json']['data']['pagination']
                ['total_records'] ?? -1;

        $matchingTotals[$mode] = $total;

        check(
            "{$mode}: correct total matches",
            $total === count($expectedIds)
        );

        check(
            "{$mode}: correct page size",
            count($actualIds) ===
            min(100, count($expectedIds))
        );

        check(
            "{$mode}: valid recipe IDs",
            array_diff(
                $actualIds,
                $expectedIds
            ) === []
        );

        check(
            "{$mode}: no duplicate recipes",
            count($actualIds) ===
            count(array_unique($actualIds))
        );
    }

    check(
        'ANY matching includes at least as many recipes as ALL',
        $matchingTotals['any'] >=
        $matchingTotals['all']
    );
}

/*
|--------------------------------------------------------------------------
| 5. Sorting and pagination
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "SORTING AND PAGINATION" . PHP_EOL;

$firstPage = request(
    '/recipes/search',
    [
        'sort' => 'title_asc',
        'page' => 1,
        'limit' => 5
    ]
);

$secondPage = request(
    '/recipes/search',
    [
        'sort' => 'title_asc',
        'page' => 2,
        'limit' => 5
    ]
);

check(
    'First page successful',
    isSuccessful($firstPage)
);

check(
    'Second page successful',
    isSuccessful($secondPage)
);

$firstIds = getIds(
    getRecords($firstPage)
);

$secondIds = getIds(
    getRecords($secondPage)
);

check(
    'First page respects result limit',
    count($firstIds) ===
    min(5, $initialCounts['recipes'])
);

check(
    'Second page respects result limit',
    count($secondIds) ===
    min(
        5,
        max(0, $initialCounts['recipes'] - 5)
    )
);

check(
    'No overlap between pages',
    array_intersect(
        $firstIds,
        $secondIds
    ) === []
);

$expectedIds = array_map(
    'intval',
    $pdo->query("
        SELECT id
        FROM recipes
        ORDER BY title ASC, id ASC
        LIMIT 10
    ")->fetchAll(PDO::FETCH_COLUMN)
);

check(
    'Alphabetical ordering matches database',
    array_merge(
        $firstIds,
        $secondIds
    ) === $expectedIds
);

check(
    'Correct total recipe count',
    (
        $firstPage['json']['data']['pagination']
            ['total_records'] ?? -1
    ) === $initialCounts['recipes']
);

check(
    'Correct total page count',
    (
        $firstPage['json']['data']['pagination']
            ['total_pages'] ?? -1
    ) === (int) ceil(
        $initialCounts['recipes'] / 5
    )
);

/*
|--------------------------------------------------------------------------
| 6. Dynamic metadata
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "DYNAMIC METADATA" . PHP_EOL;

$response = request('/recipes/filters');

$metadata = $response['json']['data'] ?? [];

check(
    'Metadata request successful',
    isSuccessful($response)
);

foreach (
    [
        'summary',
        'categories',
        'regions',
        'dietary_types',
        'difficulties',
        'time_ranges',
        'serving_range',
        'ingredients',
        'sort_options',
        'ingredient_match_modes',
        'pagination',
        'validation_limits'
    ] as $key
) {

    check(
        "Metadata includes {$key}",
        array_key_exists(
            $key,
            $metadata
        )
    );
}

check(
    'Metadata recipe count is accurate',
    ($metadata['summary']['total_recipes'] ?? -1)
        === $initialCounts['recipes']
);

check(
    'Metadata ingredient count is accurate',
    ($metadata['summary']['total_ingredients'] ?? -1)
        === $initialCounts['ingredients']
);

$categories = request('/recipes/categories');

check(
    'Category endpoint matches metadata',
    isSuccessful($categories) &&
    (
        $categories['json']['data']['categories']
        ?? null
    ) === ($metadata['categories'] ?? [])
);

$regions = request('/recipes/regions');

check(
    'Region endpoint matches metadata',
    isSuccessful($regions) &&
    (
        $regions['json']['data']['regions']
        ?? null
    ) === ($metadata['regions'] ?? [])
);

/*
|--------------------------------------------------------------------------
| 7. Autocomplete
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "AUTOCOMPLETE" . PHP_EOL;

foreach (
    ['Coconut', 'തേങ്ങ'] as $keyword
) {

    $response = request(
        '/recipes/suggestions',
        [
            'q' => $keyword,
            'type' => 'ingredient',
            'limit' => 5
        ]
    );

    $data = $response['json']['data'] ?? [];

    $suggestions = $data['suggestions'] ?? [];

    check(
        "Autocomplete successful: {$keyword}",
        isSuccessful($response)
    );

    check(
        "Coconut found: {$keyword}",
        in_array(
            'Coconut',
            array_column($suggestions, 'label'),
            true
        )
    );

    check(
        "Autocomplete limit respected: {$keyword}",
        count($suggestions) <= 5
    );

    check(
        "Correct suggestion type: {$keyword}",
        $suggestions !== [] &&
        array_diff(
            array_column($suggestions, 'type'),
            ['ingredient']
        ) === []
    );

    $scores = array_column(
        $suggestions,
        'score'
    );

    $sortedScores = $scores;

    rsort($sortedScores, SORT_NUMERIC);

    check(
        "Suggestions ranked correctly: {$keyword}",
        $scores === $sortedScores
    );
}

$response = request(
    '/recipes/suggestions',
    ['q' => 'a']
);

check(
    'Short autocomplete keyword accepted',
    isSuccessful($response)
);

check(
    'Short keyword returns empty suggestions',
    (
        $response['json']['data']['suggestions']
        ?? null
    ) === []
);

/*
|--------------------------------------------------------------------------
| 8. Search validation
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "SEARCH INPUT VALIDATION" . PHP_EOL;

$invalidSearches = [

    'Invalid page zero' =>
        ['page' => 0],

    'Negative page' =>
        ['page' => -1],

    'Excessive page' =>
        ['page' => 100001],

    'Invalid limit zero' =>
        ['limit' => 0],

    'Excessive limit' =>
        ['limit' => 101],

    'Non-numeric limit' =>
        ['limit' => 'abc'],

    'Decimal limit' =>
        ['limit' => '2.5'],

    'Invalid dietary type' =>
        ['dietary_type' => 'Invalid'],

    'Invalid difficulty' =>
        ['difficulty' => 'Extreme'],

    'Invalid sorting' =>
        ['sort' => 'unknown'],

    'Invalid matching mode' =>
        ['ingredient_match' => 'invalid'],

    'Negative preparation time' =>
        ['max_prep_time' => -1],

    'Excessive cooking time' =>
        ['max_cooking_time' => 1441],

    'Excessive total time' =>
        ['max_total_time' => 2881],

    'Invalid servings' =>
        ['min_servings' => 0],

    'Invalid ingredient ID' =>
        ['ingredients' => '0'],

    'Negative ingredient ID' =>
        ['ingredients' => '-1'],

    'Non-numeric ingredient ID' =>
        ['ingredients' => 'abc'],

    'Too many ingredients' =>
        ['ingredients' => implode(',', range(1, 21))],

    'Excessive keyword length' =>
        ['q' => str_repeat('a', 151)],

    'Array instead of keyword' =>
        ['q' => ['Coconut']],

    'Array instead of limit' =>
        ['limit' => [10]],

    'Unknown query parameter' =>
        ['unsupported' => 'value']
];

foreach ($invalidSearches as $label => $query) {

    $response = request(
        '/recipes/search',
        $query
    );

    check(
        "{$label}: HTTP 422",
        $response['status'] === 422
    );

    check(
        "{$label}: error response",
        (
            $response['json']['success']
            ?? true
        ) === false
    );
}

/*
|--------------------------------------------------------------------------
| 9. Autocomplete validation
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "AUTOCOMPLETE VALIDATION" . PHP_EOL;

$invalidSuggestions = [

    'Invalid suggestion type' =>
        ['q' => 'Coco', 'type' => 'invalid'],

    'Excessive suggestion limit' =>
        ['q' => 'Coco', 'limit' => 21],

    'Zero suggestion limit' =>
        ['q' => 'Coco', 'limit' => 0],

    'Negative suggestion limit' =>
        ['q' => 'Coco', 'limit' => -1],

    'Excessive suggestion keyword' =>
        ['q' => str_repeat('a', 101)],

    'Array suggestion keyword' =>
        ['q' => ['Coco']],

    'Array suggestion type' =>
        ['q' => 'Coco', 'type' => ['recipe']],

    'Unknown suggestion parameter' =>
        ['q' => 'Coco', 'unknown' => 'value']
];

foreach (
    $invalidSuggestions as $label => $query
) {

    $response = request(
        '/recipes/suggestions',
        $query
    );

    check(
        "{$label}: HTTP 422",
        $response['status'] === 422
    );

    check(
        "{$label}: error response",
        (
            $response['json']['success']
            ?? true
        ) === false
    );
}

/*
|--------------------------------------------------------------------------
| 10. Metadata parameter validation
|--------------------------------------------------------------------------
*/

foreach (
    [
        '/recipes/filters',
        '/recipes/categories',
        '/recipes/regions'
    ] as $path
) {

    $response = request(
        $path,
        ['unknown' => 'value']
    );

    check(
        "Unknown parameter rejected: {$path}",
        $response['status'] === 422
    );
}

/*
|--------------------------------------------------------------------------
| 11. SQL injection and wildcard protection
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "SQL INPUT SAFETY" . PHP_EOL;

$payloads = [

    "' OR 1=1 --",

    "' UNION SELECT NULL --",

    "%%",

    "__",

    "!!"
];

foreach ($payloads as $payload) {

    $response = request(
        '/recipes/search',
        ['q' => $payload]
    );

    check(
        "Search safely handles: {$payload}",
        isSuccessful($response)
    );

    $escaped = strtr($payload, [

        '!' => '!!',

        '%' => '!%',

        '_' => '!_'
    ]);

    $pattern = '%' . $escaped . '%';

    $statement = $pdo->prepare("
        SELECT COUNT(*)
        FROM recipes r
        WHERE r.title LIKE ? ESCAPE '!'
        OR r.description LIKE ? ESCAPE '!'
        OR EXISTS (
            SELECT 1
            FROM recipe_ingredients ri
            INNER JOIN ingredients i
                ON i.id = ri.ingredient_id
            WHERE ri.recipe_id = r.id
            AND (
                i.name LIKE ? ESCAPE '!'
                OR i.malayalam_name LIKE ? ESCAPE '!'
            )
        )
    ");

    $statement->execute([
        $pattern,
        $pattern,
        $pattern,
        $pattern
    ]);

    $expected = (int) $statement->fetchColumn();

    check(
        "Literal search count correct: {$payload}",
        (
            $response['json']['data']['pagination']
                ['total_records'] ?? -1
        ) === $expected
    );

    $suggestionResponse = request(
        '/recipes/suggestions',
        ['q' => $payload]
    );

    check(
        "Autocomplete safely handles: {$payload}",
        isSuccessful($suggestionResponse)
    );
}

$response = request(
    '/recipes/search',
    [
        'sort' => 'title DESC; SELECT 1'
    ]
);

check(
    'Unsupported SQL sorting expression rejected',
    $response['status'] === 422
);

/*
|--------------------------------------------------------------------------
| 12. HTTP method protection
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "HTTP METHOD PROTECTION" . PHP_EOL;

foreach (
    [
        '/recipes/search',
        '/recipes/filters',
        '/recipes/categories',
        '/recipes/regions',
        '/recipes/suggestions'
    ] as $path
) {

    // OPTIONS is not registered by our current router.
    // It cannot invoke recipe mutation handlers.

    $response = request(
        $path,
        [],
        'OPTIONS'
    );

    check(
        "Unsupported OPTIONS rejected: {$path}",
        $response['status'] === 405
    );

    check(
        "Allow header present: {$path}",
        stripos(
            $response['headers'],
            'Allow:'
        ) !== false
    );
}

/*
|--------------------------------------------------------------------------
| 13. Security headers and data privacy
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "SECURITY AND DATA PRIVACY" . PHP_EOL;

$response = request(
    '/recipes/search',
    ['limit' => 10]
);

check(
    'Content-Type protection present',
    stripos(
        $response['headers'],
        'X-Content-Type-Options: nosniff'
    ) !== false
);

check(
    'Cache protection present',
    stripos(
        $response['headers'],
        'no-store'
    ) !== false
);

check(
    'Frame protection present',
    stripos(
        $response['headers'],
        'X-Frame-Options: DENY'
    ) !== false
);

function containsSensitiveFields(
    array $data
): bool {

    $forbidden = [

        'password',

        'password_hash',

        'email',

        'csrf_token',

        'session_id',

        'database_password'
    ];

    foreach ($data as $key => $value) {

        if (
            is_string($key) &&
            in_array(
                strtolower($key),
                $forbidden,
                true
            )
        ) {

            return true;
        }

        if (
            is_array($value) &&
            containsSensitiveFields($value)
        ) {

            return true;
        }
    }

    return false;
}

foreach (
    [
        '/recipes/search',
        '/recipes/filters',
        '/recipes/categories',
        '/recipes/regions',
        '/recipes/suggestions'
    ] as $path
) {

    $response = request(
        $path,
        $path === '/recipes/suggestions'
            ? ['q' => 'Coco']
            : []
    );

    check(
        "No sensitive fields exposed: {$path}",
        isSuccessful($response) &&
        !containsSensitiveFields(
            $response['json']
        )
    );
}

/*
|--------------------------------------------------------------------------
| 14. Error response information leakage
|--------------------------------------------------------------------------
*/

$response = request(
    '/recipes/search',
    ['limit' => 'invalid']
);

check(
    'Validation error contains no SQL exception',
    stripos(
        $response['body'],
        'SQLSTATE'
    ) === false
);

check(
    'Validation error contains no stack trace',
    stripos(
        $response['body'],
        'Stack trace'
    ) === false
);

check(
    'Validation error contains no local WAMP path',
    stripos(
        $response['body'],
        'wamp64'
    ) === false
);

/*
|--------------------------------------------------------------------------
| 15. Database preservation
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "DATABASE PRESERVATION" . PHP_EOL;

$finalCounts = getDatabaseCounts($pdo);

foreach ($initialCounts as $table => $count) {

    check(
        "{$table}: record count unchanged",
        $finalCounts[$table] === $count
    );
}

/*
|--------------------------------------------------------------------------
| Final report
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "SEARCH API INTEGRATION RESULTS" . PHP_EOL;
echo "========================================" . PHP_EOL;

echo "HTTP requests : {$requestCount}" . PHP_EOL;

echo "Total tests   : " .
    ($passed + $failed) . PHP_EOL;

echo "Passed        : {$passed}" . PHP_EOL;

echo "Failed        : {$failed}" . PHP_EOL;

echo "Status        : " .
    ($failed === 0 ? 'PASSED' : 'FAILED') .
    PHP_EOL;

echo "========================================" . PHP_EOL;

exit($failed === 0 ? 0 : 1);
