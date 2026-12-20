<?php

declare(strict_types=1);

require_once __DIR__ .
    '/../backend/validators/RecipeSearchValidator.php';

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

function expectValid(
    string $label,
    array $data
): void {
    check(
        $label,
        RecipeSearchValidator::validate($data) === []
    );
}

function expectInvalid(
    string $label,
    array $data,
    string $field
): void {
    $errors = RecipeSearchValidator::validate($data);

    check(
        $label,
        array_key_exists($field, $errors)
    );
}

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "TASTEORA AI - RECIPE SEARCH VALIDATOR" . PHP_EOL;
echo "========================================" . PHP_EOL;

/*
|--------------------------------------------------------------------------
| Valid Search Parameters
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "1. VALID SEARCH PARAMETERS" . PHP_EOL;

expectValid('Empty search', []);

expectValid('English keyword', [
    'q' => 'Puttu'
]);

expectValid('Malayalam keyword', [
    'q' => 'പുട്ട്'
]);

expectValid('Category filter', [
    'category' => 'Breakfast'
]);

expectValid('Region filter', [
    'region' => 'Kerala'
]);

expectValid('Vegan filter', [
    'dietary_type' => 'Vegan'
]);

expectValid('Vegetarian filter', [
    'dietary_type' => 'Vegetarian'
]);

expectValid('Non-vegetarian filter', [
    'dietary_type' => 'Non-Vegetarian'
]);

expectValid('Easy difficulty', [
    'difficulty' => 'Easy'
]);

expectValid('Medium difficulty', [
    'difficulty' => 'Medium'
]);

expectValid('Hard difficulty', [
    'difficulty' => 'Hard'
]);

expectValid('Preparation time', [
    'max_prep_time' => '15'
]);

expectValid('Cooking time', [
    'max_cooking_time' => '30'
]);

expectValid('Total time', [
    'max_total_time' => '45'
]);

expectValid('Zero preparation time', [
    'max_prep_time' => 0
]);

expectValid('Maximum total time', [
    'max_total_time' => 2880
]);

expectValid('Minimum servings', [
    'min_servings' => '2'
]);

expectValid('Maximum page', [
    'page' => 100000
]);

expectValid('Maximum page size', [
    'limit' => 100
]);

expectValid('Combined search filters', [
    'q' => 'Coconut',
    'category' => 'Breakfast',
    'region' => 'Kerala',
    'dietary_type' => 'Vegan',
    'difficulty' => 'Easy',
    'max_prep_time' => '15',
    'max_cooking_time' => '20',
    'max_total_time' => '40',
    'ingredients' => '1,2',
    'ingredient_match' => 'all',
    'min_servings' => '2',
    'sort' => 'fastest',
    'page' => '1',
    'limit' => '10'
]);

/*
|--------------------------------------------------------------------------
| Invalid Text Parameters
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "2. INVALID TEXT PARAMETERS" . PHP_EOL;

expectInvalid('Numeric keyword', [
    'q' => 123
], 'q');

expectInvalid('Array keyword', [
    'q' => ['puttu']
], 'q');

expectInvalid('Excessive keyword length', [
    'q' => str_repeat('a', 151)
], 'q');

expectInvalid('Excessive category length', [
    'category' => str_repeat('a', 101)
], 'category');

expectInvalid('Excessive region length', [
    'region' => str_repeat('a', 101)
], 'region');

expectInvalid('Boolean region', [
    'region' => true
], 'region');

expectInvalid('Keyword control character', [
    'q' => "puttu\0"
], 'q');

expectInvalid('Invalid UTF-8 keyword', [
    'q' => "\xFF"
], 'q');

/*
|--------------------------------------------------------------------------
| Invalid Enumerated Parameters
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "3. INVALID ENUM PARAMETERS" . PHP_EOL;

expectInvalid('Unsupported dietary type', [
    'dietary_type' => 'Unknown'
], 'dietary_type');

expectInvalid('Unsupported difficulty', [
    'difficulty' => 'Expert'
], 'difficulty');

expectInvalid('Unsupported matching mode', [
    'ingredient_match' => 'both'
], 'ingredient_match');

expectInvalid('Unsupported sorting option', [
    'sort' => 'random'
], 'sort');

expectInvalid('SQL expression as sort', [
    'sort' => 'title DESC; DROP TABLE recipes'
], 'sort');

expectInvalid('Array difficulty', [
    'difficulty' => ['Easy']
], 'difficulty');

expectInvalid('Null sorting option', [
    'sort' => null
], 'sort');

/*
|--------------------------------------------------------------------------
| Invalid Integer Parameters
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "4. INVALID INTEGER PARAMETERS" . PHP_EOL;

expectInvalid('Negative preparation time', [
    'max_prep_time' => -1
], 'max_prep_time');

expectInvalid('Excessive preparation time', [
    'max_prep_time' => 1441
], 'max_prep_time');

expectInvalid('Decimal cooking time', [
    'max_cooking_time' => '1.5'
], 'max_cooking_time');

expectInvalid('Excessive cooking time', [
    'max_cooking_time' => 1441
], 'max_cooking_time');

expectInvalid('Excessive total time', [
    'max_total_time' => 2881
], 'max_total_time');

expectInvalid('Boolean total time', [
    'max_total_time' => true
], 'max_total_time');

expectInvalid('Zero servings', [
    'min_servings' => 0
], 'min_servings');

expectInvalid('Excessive servings', [
    'min_servings' => 101
], 'min_servings');

expectInvalid('Zero page', [
    'page' => 0
], 'page');

expectInvalid('Negative page', [
    'page' => -1
], 'page');

expectInvalid('Excessive page', [
    'page' => 100001
], 'page');

expectInvalid('Alphabetic page', [
    'page' => 'abc'
], 'page');

expectInvalid('Zero limit', [
    'limit' => 0
], 'limit');

expectInvalid('Excessive limit', [
    'limit' => 101
], 'limit');

expectInvalid('Decimal limit', [
    'limit' => '10.5'
], 'limit');

expectInvalid('Null page', [
    'page' => null
], 'page');

expectInvalid('Integer overflow', [
    'page' => str_repeat('9', 30)
], 'page');

expectInvalid('Leading zero page', [
    'page' => '01'
], 'page');

/*
|--------------------------------------------------------------------------
| Ingredient Validation
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "5. INGREDIENT VALIDATION" . PHP_EOL;

expectValid('Single ingredient ID', [
    'ingredients' => '1'
]);

expectValid('Comma-separated IDs', [
    'ingredients' => '1,2,3'
]);

expectValid('Ingredient array', [
    'ingredients' => [1, 2, 3]
]);

expectValid('Duplicate ingredient IDs', [
    'ingredients' => '1,2,1,2'
]);

expectValid('Ingredient whitespace', [
    'ingredients' => '1, 2, 3'
]);

expectValid('Empty ingredient string', [
    'ingredients' => ''
]);

expectValid('Empty ingredient array', [
    'ingredients' => []
]);

expectValid('Maximum 20 ingredient IDs', [
    'ingredients' => range(1, 20)
]);

expectValid('Match all ingredients', [
    'ingredient_match' => 'all'
]);

expectValid('Match any ingredient', [
    'ingredient_match' => 'any'
]);

expectInvalid('Zero ingredient ID', [
    'ingredients' => '0'
], 'ingredients');

expectInvalid('Negative ingredient ID', [
    'ingredients' => '1,-2'
], 'ingredients');

expectInvalid('Alphabetic ingredient ID', [
    'ingredients' => '1,abc'
], 'ingredients');

expectInvalid('Decimal ingredient ID', [
    'ingredients' => '1,2.5'
], 'ingredients');

expectInvalid('Empty ingredient item', [
    'ingredients' => '1,,2'
], 'ingredients');

expectInvalid('Trailing comma', [
    'ingredients' => '1,2,'
], 'ingredients');

expectInvalid('Too many ingredient IDs', [
    'ingredients' => range(1, 21)
], 'ingredients');

expectInvalid('Ingredient ID overflow', [
    'ingredients' => '2147483648'
], 'ingredients');

expectInvalid('Nested ingredient array', [
    'ingredients' => [[1], 2]
], 'ingredients');

expectInvalid('Associative ingredient array', [
    'ingredients' => ['id' => 1]
], 'ingredients');

expectInvalid('Boolean ingredient value', [
    'ingredients' => true
], 'ingredients');

expectInvalid('Null ingredient value', [
    'ingredients' => null
], 'ingredients');

/*
|--------------------------------------------------------------------------
| Sorting Options
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "6. SORTING OPTIONS" . PHP_EOL;

foreach (
    RecipeSearchValidator::getSortOptions() as $sort
) {
    expectValid("Sorting: {$sort}", [
        'sort' => $sort
    ]);
}

/*
|--------------------------------------------------------------------------
| Unsupported Fields
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "7. UNSUPPORTED FIELDS" . PHP_EOL;

expectInvalid('Unknown search field', [
    'unknown' => 'value'
], 'fields');

expectInvalid('Protected user ID', [
    'user_id' => 1
], 'fields');

expectInvalid('Protected role', [
    'role' => 'admin'
], 'fields');

expectInvalid('Raw SQL parameter', [
    'sql' => 'SELECT * FROM users'
], 'fields');

expectInvalid('Raw ordering parameter', [
    'order_by' => 'id DESC'
], 'fields');

/*
|--------------------------------------------------------------------------
| Normalization Tests
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "8. NORMALIZATION TESTS" . PHP_EOL;

$defaults = RecipeSearchValidator::normalise([]);

check(
    'All 14 default parameters returned',
    count($defaults) === 14
);

check(
    'Default page is 1',
    $defaults['page'] === 1
);

check(
    'Default limit is 10',
    $defaults['limit'] === 10
);

check(
    'Default sort is newest',
    $defaults['sort'] === 'newest'
);

check(
    'Default ingredient matching is all',
    $defaults['ingredient_match'] === 'all'
);

check(
    'Default ingredients are empty',
    $defaults['ingredients'] === []
);

$normalised = RecipeSearchValidator::normalise([
    'q' => '  Kerala Puttu  ',
    'category' => ' Breakfast ',
    'region' => '   ',
    'ingredients' => '3,1,2,1,3',
    'page' => '2',
    'limit' => '20',
    'max_total_time' => '40',
    'min_servings' => '4',
    'difficulty' => ' Easy '
]);

check(
    'Keyword whitespace removed',
    $normalised['q'] === 'Kerala Puttu'
);

check(
    'Category whitespace removed',
    $normalised['category'] === 'Breakfast'
);

check(
    'Empty region converted to null',
    $normalised['region'] === null
);

check(
    'Ingredient IDs deduplicated and sorted',
    $normalised['ingredients'] === [1, 2, 3]
);

check(
    'Page converted to integer',
    $normalised['page'] === 2
);

check(
    'Limit converted to integer',
    $normalised['limit'] === 20
);

check(
    'Total time converted to integer',
    $normalised['max_total_time'] === 40
);

check(
    'Servings converted to integer',
    $normalised['min_servings'] === 4
);

check(
    'Difficulty whitespace removed',
    $normalised['difficulty'] === 'Easy'
);

try {

    RecipeSearchValidator::normalise([
        'limit' => 999
    ]);

    check('Invalid normalization rejected', false);

} catch (InvalidArgumentException $exception) {

    check('Invalid normalization rejected', true);
}

/*
|--------------------------------------------------------------------------
| Search Metadata
|--------------------------------------------------------------------------
*/

echo PHP_EOL . "9. SEARCH METADATA" . PHP_EOL;

check(
    '14 allowed search parameters',
    count(RecipeSearchValidator::getAllowedFields()) === 14
);

check(
    'Three dietary types',
    count(RecipeSearchValidator::getDietaryTypes()) === 3
);

check(
    'Three difficulty levels',
    count(RecipeSearchValidator::getDifficulties()) === 3
);

check(
    'Two ingredient matching modes',
    count(RecipeSearchValidator::getMatchModes()) === 2
);

check(
    'Nine sorting options',
    count(RecipeSearchValidator::getSortOptions()) === 9
);

$limits = RecipeSearchValidator::getLimits();

check(
    'Maximum ingredient limit is 20',
    $limits['max_ingredients'] === 20
);

check(
    'Maximum page size is 100',
    $limits['max_limit'] === 100
);

check(
    'Maximum keyword length is 150',
    $limits['keyword_length'] === 150
);

/*
|--------------------------------------------------------------------------
| Final Results
|--------------------------------------------------------------------------
*/

echo PHP_EOL;
echo "========================================" . PHP_EOL;
echo "RECIPE SEARCH VALIDATOR RESULTS" . PHP_EOL;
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