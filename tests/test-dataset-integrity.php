<?php

require_once __DIR__ . '/../backend/config/database.php';
require_once __DIR__ . '/../backend/validators/RecipeValidator.php';
require_once __DIR__ . '/../backend/validators/IngredientValidator.php';
require_once __DIR__ . '/../backend/validators/RecipeIngredientValidator.php';

// ==========================================
// DATASET INTEGRITY TESTING
// ==========================================

$passed = 0;
$failed = 0;

// ==========================================
// TEST RESULT FUNCTION
// ==========================================

function checkTest(
    bool $condition,
    string $message
): void {

    global $passed, $failed;

    if ($condition) {

        echo "[PASS] " . $message . PHP_EOL;

        $passed++;

    } else {

        echo "[FAIL] " . $message . PHP_EOL;

        $failed++;
    }
}

// ==========================================
// LOAD JSON DATASET
// ==========================================

function loadDataset(string $path): array
{
    if (!is_file($path)) {

        throw new RuntimeException(
            'Dataset not found: ' . $path
        );
    }

    $json = file_get_contents($path);

    if ($json === false) {

        throw new RuntimeException(
            'Unable to read dataset: ' . $path
        );
    }

    $data = json_decode(
        $json,
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (
        !is_array($data) ||
        !array_is_list($data) ||
        empty($data)
    ) {

        throw new RuntimeException(
            'Invalid dataset structure: ' . $path
        );
    }

    return $data;
}

// ==========================================
// NORMALISE TEXT
// ==========================================

function normaliseText(string $value): string
{
    return mb_strtolower(
        trim($value),
        'UTF-8'
    );
}

// ==========================================
// DATABASE COUNT FUNCTION
// ==========================================

function queryCount(
    PDO $pdo,
    string $sql
): int {

    return (int) $pdo->query($sql)
        ->fetchColumn();
}

// ==========================================
// START TESTING
// ==========================================

try {

    echo PHP_EOL;
    echo "==========================================" . PHP_EOL;
    echo "      TASTEORA AI DATASET INTEGRITY       " . PHP_EOL;
    echo "==========================================" . PHP_EOL;

    // ======================================
    // PHASE 1 - LOAD DATASETS
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 1: DATASET VALIDATION ====="
        . PHP_EOL;

    $ingredients = loadDataset(
        __DIR__ . '/../database/datasets/ingredients.json'
    );

    $recipes = loadDataset(
        __DIR__ . '/../database/datasets/recipes.json'
    );

    checkTest(
        count($ingredients) === 100,
        'Ingredient dataset contains 100 records'
    );

    checkTest(
        count($recipes) === 30,
        'Recipe dataset contains 30 records'
    );

    $expectedRelationships = 0;

    $datasetIngredientNames = [];

    foreach ($ingredients as $ingredient) {

        if (
            !is_array($ingredient) ||
            !empty(IngredientValidator::validate($ingredient))
        ) {

            throw new RuntimeException(
                'Invalid ingredient dataset record.'
            );
        }

        $datasetIngredientNames[] = normaliseText(
            $ingredient['name']
        );
    }

    checkTest(
        count($datasetIngredientNames) ===
        count(array_unique($datasetIngredientNames)),
        'No duplicate ingredient names in JSON'
    );

    checkTest(
        true,
        'All ingredient records passed validation'
    );

    $datasetRecipeTitles = [];

    $allIngredientReferencesValid = true;

    $allRelationshipFieldsValid = true;

    $duplicateDatasetRelationships = 0;

    foreach ($recipes as $recipe) {

        if (
            !is_array($recipe) ||
            !empty(RecipeValidator::validate($recipe))
        ) {

            throw new RuntimeException(
                'Invalid recipe dataset record.'
            );
        }

        $datasetRecipeTitles[] = normaliseText(
            $recipe['title']
        );

        if (
            !isset($recipe['ingredients']) ||
            !is_array($recipe['ingredients']) ||
            !array_is_list($recipe['ingredients']) ||
            empty($recipe['ingredients'])
        ) {

            throw new RuntimeException(
                'Invalid ingredient list for: '
                . $recipe['title']
            );
        }

        $usedIngredients = [];

        foreach ($recipe['ingredients'] as $ingredient) {

            if (
                !is_array($ingredient) ||
                !isset($ingredient['name']) ||
                !is_string($ingredient['name'])
            ) {

                throw new RuntimeException(
                    'Invalid ingredient reference.'
                );
            }

            $expectedRelationships++;

            $name = normaliseText(
                $ingredient['name']
            );

            if (
                !in_array(
                    $name,
                    $datasetIngredientNames,
                    true
                )
            ) {

                $allIngredientReferencesValid = false;

                echo "  Missing dataset ingredient: "
                    . $ingredient['name']
                    . PHP_EOL;
            }

            if (isset($usedIngredients[$name])) {

                $duplicateDatasetRelationships++;
            }

            $usedIngredients[$name] = true;

            // Placeholder IDs are used only
            // to validate the field formats.

            $errors = RecipeIngredientValidator::validate([
                'recipe_id' => 1,
                'ingredient_id' => 1,
                'quantity' =>
                    $ingredient['quantity'] ?? null,
                'unit' =>
                    $ingredient['unit'] ?? null
            ]);

            if (!empty($errors)) {

                $allRelationshipFieldsValid = false;
            }
        }
    }

    checkTest(
        count($datasetRecipeTitles) ===
        count(array_unique($datasetRecipeTitles)),
        'No duplicate recipe titles in JSON'
    );

    checkTest(
        true,
        'All recipe records passed validation'
    );

    checkTest(
        $expectedRelationships === 263,
        'Dataset contains 263 ingredient relationships'
    );

    checkTest(
        $allIngredientReferencesValid,
        'All recipe ingredients exist in ingredient JSON'
    );

    checkTest(
        $allRelationshipFieldsValid,
        'All relationship fields passed validation'
    );

    checkTest(
        $duplicateDatasetRelationships === 0,
        'No duplicate ingredients within recipes'
    );

    // ======================================
    // PHASE 2 - DATABASE CONNECTION
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 2: DATABASE CONNECTION ====="
        . PHP_EOL;

    $pdo = getDatabaseConnection();

    $databaseName = $pdo->query(
        "SELECT DATABASE()"
    )->fetchColumn();

    checkTest(
        $databaseName === 'tasteora_ai',
        'Connected to the correct database'
    );

    if ($databaseName !== 'tasteora_ai') {

        throw new RuntimeException(
            'Incorrect database connection.'
        );
    }

    // ======================================
    // PHASE 3 - DATABASE COUNTS
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 3: DATABASE COUNTS ====="
        . PHP_EOL;

    $totalIngredients = queryCount(
        $pdo,
        "SELECT COUNT(*) FROM ingredients"
    );

    $totalRecipes = queryCount(
        $pdo,
        "SELECT COUNT(*) FROM recipes"
    );

    $totalRelationships = queryCount(
        $pdo,
        "SELECT COUNT(*) FROM recipe_ingredients"
    );

    checkTest(
        $totalIngredients === count($ingredients),
        'Database contains exactly 100 ingredients'
    );

    checkTest(
        $totalRecipes === count($recipes),
        'Database contains exactly 30 recipes'
    );

    checkTest(
        $totalRelationships === $expectedRelationships,
        'Database contains exactly 263 relationships'
    );

    // ======================================
    // PHASE 4 - DUPLICATE CHECKS
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 4: DUPLICATE CHECKS ====="
        . PHP_EOL;

    $duplicateIngredients = queryCount(
        $pdo,
        "SELECT COUNT(*) FROM (
            SELECT name
            FROM ingredients
            GROUP BY name
            HAVING COUNT(*) > 1
        ) AS duplicates"
    );

    checkTest(
        $duplicateIngredients === 0,
        'No duplicate ingredient names in MySQL'
    );

    $duplicateRecipes = queryCount(
        $pdo,
        "SELECT COUNT(*) FROM (
            SELECT title
            FROM recipes
            GROUP BY title
            HAVING COUNT(*) > 1
        ) AS duplicates"
    );

    checkTest(
        $duplicateRecipes === 0,
        'No duplicate recipe titles in MySQL'
    );

    $duplicateRelationships = queryCount(
        $pdo,
        "SELECT COUNT(*) FROM (
            SELECT recipe_id, ingredient_id
            FROM recipe_ingredients
            GROUP BY recipe_id, ingredient_id
            HAVING COUNT(*) > 1
        ) AS duplicates"
    );

    checkTest(
        $duplicateRelationships === 0,
        'No duplicate ingredient relationships'
    );

    // ======================================
    // PHASE 5 - RELATIONSHIP INTEGRITY
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 5: RELATIONSHIP INTEGRITY ====="
        . PHP_EOL;

    $orphanedRelationships = queryCount(
        $pdo,
        "SELECT COUNT(*)
         FROM recipe_ingredients ri
         LEFT JOIN recipes r
             ON ri.recipe_id = r.id
         LEFT JOIN ingredients i
             ON ri.ingredient_id = i.id
         WHERE r.id IS NULL
            OR i.id IS NULL"
    );

    checkTest(
        $orphanedRelationships === 0,
        'No orphaned ingredient relationships'
    );

    $recipesWithoutIngredients = queryCount(
        $pdo,
        "SELECT COUNT(*)
         FROM recipes r
         WHERE NOT EXISTS (
             SELECT 1
             FROM recipe_ingredients ri
             WHERE ri.recipe_id = r.id
         )"
    );

    checkTest(
        $recipesWithoutIngredients === 0,
        'Every recipe has ingredients'
    );

    // ======================================
    // PHASE 6 - INGREDIENT CONSISTENCY
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 6: INGREDIENT CONSISTENCY ====="
        . PHP_EOL;

    $databaseIngredients = $pdo->query(
        "SELECT * FROM ingredients"
    )->fetchAll();

    $ingredientMap = [];

    foreach ($databaseIngredients as $ingredient) {

        $name = normaliseText(
            $ingredient['name']
        );

        $ingredientMap[$name] = $ingredient;
    }

    $missingIngredients = 0;

    $ingredientMetadataMismatches = 0;

    foreach ($ingredients as $ingredient) {

        $name = normaliseText(
            $ingredient['name']
        );

        if (!isset($ingredientMap[$name])) {

            $missingIngredients++;

            echo "  Missing ingredient: "
                . $ingredient['name']
                . PHP_EOL;

            continue;
        }

        $actual = $ingredientMap[$name];

        foreach (
            ['malayalam_name', 'category'] as $field
        ) {

            if (
                ($actual[$field] ?? null) !==
                ($ingredient[$field] ?? null)
            ) {

                $ingredientMetadataMismatches++;

                echo "  Metadata mismatch: "
                    . $ingredient['name']
                    . " - "
                    . $field
                    . PHP_EOL;
            }
        }
    }

    checkTest(
        $missingIngredients === 0,
        'All JSON ingredients exist in MySQL'
    );

    checkTest(
        $ingredientMetadataMismatches === 0,
        'Ingredient Malayalam names and categories match JSON'
    );

    $missingMalayalamNames = queryCount(
        $pdo,
        "SELECT COUNT(*)
         FROM ingredients
         WHERE malayalam_name IS NULL
            OR TRIM(malayalam_name) = ''"
    );

    checkTest(
        $missingMalayalamNames === 0,
        'All ingredients have Malayalam names'
    );

    // ======================================
    // PHASE 7 - RECIPE CONSISTENCY
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 7: RECIPE CONSISTENCY ====="
        . PHP_EOL;

    $databaseRecipes = $pdo->query(
        "SELECT * FROM recipes"
    )->fetchAll();

    $recipeMap = [];

    foreach ($databaseRecipes as $recipe) {

        $title = normaliseText(
            $recipe['title']
        );

        $recipeMap[$title] = $recipe;
    }

    $missingRecipes = 0;

    $recipeMetadataMismatches = 0;

    foreach ($recipes as $recipe) {

        $title = normaliseText(
            $recipe['title']
        );

        if (!isset($recipeMap[$title])) {

            $missingRecipes++;

            echo "  Missing recipe: "
                . $recipe['title']
                . PHP_EOL;

            continue;
        }

        $actual = $recipeMap[$title];

        $fields = [
            'category',
            'dietary_type',
            'difficulty',
            'region',
            'prep_time',
            'cooking_time',
            'servings'
        ];

        foreach ($fields as $field) {

            $expectedValue =
                $recipe[$field] ?? null;

            $actualValue =
                $actual[$field] ?? null;

            if ($expectedValue === null) {

                $matches = $actualValue === null;

            } else {

                $matches =
                    $actualValue !== null &&
                    (string) $actualValue ===
                    (string) $expectedValue;
            }

            if (!$matches) {

                $recipeMetadataMismatches++;

                echo "  Recipe metadata mismatch: "
                    . $recipe['title']
                    . " - "
                    . $field
                    . PHP_EOL;
            }
        }
    }

    checkTest(
        $missingRecipes === 0,
        'All JSON recipes exist in MySQL'
    );

    checkTest(
        $recipeMetadataMismatches === 0,
        'Recipe metadata matches JSON'
    );

    // ======================================
    // PHASE 8 - INGREDIENT MAPPING
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 8: INGREDIENT MAPPING ====="
        . PHP_EOL;

    $databaseRelationships = $pdo->query(
        "SELECT
            r.title AS recipe_title,
            i.name AS ingredient_name,
            ri.quantity,
            ri.unit
         FROM recipe_ingredients ri
         INNER JOIN recipes r
             ON ri.recipe_id = r.id
         INNER JOIN ingredients i
             ON ri.ingredient_id = i.id"
    )->fetchAll();

    $relationshipMap = [];

    foreach ($databaseRelationships as $row) {

        $recipeTitle = normaliseText(
            $row['recipe_title']
        );

        $ingredientName = normaliseText(
            $row['ingredient_name']
        );

        $relationshipMap[$recipeTitle][$ingredientName] = [
            'quantity' => $row['quantity'],
            'unit' => $row['unit']
        ];
    }

    $missingRelationships = 0;

    $quantityMismatches = 0;

    $unitMismatches = 0;

    $ingredientCountMismatches = 0;

    foreach ($recipes as $recipe) {

        $title = normaliseText(
            $recipe['title']
        );

        $actualIngredients =
            $relationshipMap[$title] ?? [];

        if (
            count($actualIngredients) !==
            count($recipe['ingredients'])
        ) {

            $ingredientCountMismatches++;

            echo "  Ingredient count mismatch: "
                . $recipe['title']
                . PHP_EOL;
        }

        foreach ($recipe['ingredients'] as $ingredient) {

            $name = normaliseText(
                $ingredient['name']
            );

            if (!isset($actualIngredients[$name])) {

                $missingRelationships++;

                echo "  Missing relationship: "
                    . $recipe['title']
                    . " -> "
                    . $ingredient['name']
                    . PHP_EOL;

                continue;
            }

            $actual = $actualIngredients[$name];

            $expectedQuantity =
                isset($ingredient['quantity'])
                    ? trim($ingredient['quantity'])
                    : null;

            $expectedUnit =
                isset($ingredient['unit'])
                    ? trim($ingredient['unit'])
                    : null;

            if (
                $actual['quantity'] !==
                $expectedQuantity
            ) {

                $quantityMismatches++;

                echo "  Quantity mismatch: "
                    . $recipe['title']
                    . " -> "
                    . $ingredient['name']
                    . PHP_EOL;
            }

            if (
                $actual['unit'] !==
                $expectedUnit
            ) {

                $unitMismatches++;

                echo "  Unit mismatch: "
                    . $recipe['title']
                    . " -> "
                    . $ingredient['name']
                    . PHP_EOL;
            }
        }
    }

    checkTest(
        $missingRelationships === 0,
        'All expected ingredient relationships exist'
    );

    checkTest(
        $quantityMismatches === 0,
        'All ingredient quantities match JSON'
    );

    checkTest(
        $unitMismatches === 0,
        'All ingredient units match JSON'
    );

    checkTest(
        $ingredientCountMismatches === 0,
        'Every recipe has the correct ingredient count'
    );

    // ======================================
    // PHASE 9 - CATEGORY DISTRIBUTION
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 9: CATEGORY DISTRIBUTION ====="
        . PHP_EOL;

    $expectedCategories = [
        'Breakfast' => 6,
        'Main Course' => 8,
        'Side Dish' => 6,
        'Snack' => 5,
        'Dessert' => 3,
        'Beverage' => 2
    ];

    $categoryStatement = $pdo->prepare(
        "SELECT COUNT(*)
         FROM recipes
         WHERE category = :category"
    );

    foreach ($expectedCategories as $category => $expected) {

        $categoryStatement->execute([
            'category' => $category
        ]);

        $actual = (int)
            $categoryStatement->fetchColumn();

        checkTest(
            $actual === $expected,
            $category . ': ' . $expected . ' recipes'
        );
    }

    // ======================================
    // PHASE 10 - DIETARY CLASSIFICATION
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 10: DIETARY CLASSIFICATION ====="
        . PHP_EOL;

    $expectedDietaryTypes = [
        'Vegan' => 18,
        'Vegetarian' => 7,
        'Non-Vegetarian' => 5
    ];

    $dietaryStatement = $pdo->prepare(
        "SELECT COUNT(*)
         FROM recipes
         WHERE dietary_type = :dietary_type"
    );

    foreach ($expectedDietaryTypes as $type => $expected) {

        $dietaryStatement->execute([
            'dietary_type' => $type
        ]);

        $actual = (int)
            $dietaryStatement->fetchColumn();

        checkTest(
            $actual === $expected,
            $type . ': ' . $expected . ' recipes'
        );
    }

    // ======================================
    // PHASE 11 - ORIGINAL RECORD PROTECTION
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 11: ORIGINAL RECORD ====="
        . PHP_EOL;

    $puttu = $recipeMap['kerala puttu'] ?? null;

    checkTest(
        $puttu !== null &&
        (int) $puttu['id'] === 1,
        'Original Kerala Puttu ID is preserved'
    );

    checkTest(
        $puttu !== null &&
        (int) $puttu['servings'] === 4,
        'Original Kerala Puttu servings are preserved'
    );

    checkTest(
        $puttu !== null &&
        (int) $puttu['prep_time'] === 15,
        'Original Kerala Puttu preparation time is preserved'
    );

    checkTest(
        $puttu !== null &&
        (int) $puttu['cooking_time'] === 20,
        'Original Kerala Puttu cooking time is preserved'
    );

    $puttuIngredients =
        $relationshipMap['kerala puttu'] ?? [];

    checkTest(
        count($puttuIngredients) === 4,
        'Kerala Puttu contains four ingredients'
    );

    checkTest(
        isset($puttuIngredients['coconut']) &&
        isset($puttuIngredients['rice flour']) &&
        isset($puttuIngredients['salt']) &&
        isset($puttuIngredients['water']),
        'Kerala Puttu has all required ingredient mappings'
    );

} catch (Throwable $e) {

    $failed++;

    echo PHP_EOL;
    echo "[ERROR] "
        . $e->getMessage()
        . PHP_EOL;
}

// ==========================================
// FINAL TEST SUMMARY
// ==========================================

echo PHP_EOL;
echo "==========================================" . PHP_EOL;
echo "              TEST SUMMARY               " . PHP_EOL;
echo "==========================================" . PHP_EOL;

echo "Total tests: "
    . ($passed + $failed)
    . PHP_EOL;

echo "Passed: "
    . $passed
    . PHP_EOL;

echo "Failed: "
    . $failed
    . PHP_EOL;

if ($failed === 0) {

    echo PHP_EOL;
    echo "ALL DATASET INTEGRITY TESTS PASSED!"
        . PHP_EOL;

    exit(0);

} else {

    echo PHP_EOL;
    echo "DATASET INTEGRITY TESTS FAILED."
        . PHP_EOL;

    exit(1);
}