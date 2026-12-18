<?php

require_once __DIR__ . '/seed-ingredients.php';
require_once __DIR__ . '/seed-recipes.php';
require_once __DIR__ . '/../../backend/config/database.php';

// ==========================================
// MASTER DATABASE SEEDER
// ==========================================

function seedAll(): array
{
    $startTime = microtime(true);

    echo PHP_EOL;
    echo "==========================================" . PHP_EOL;
    echo "       TASTEORA AI DATABASE SEEDER        " . PHP_EOL;
    echo "==========================================" . PHP_EOL;

    echo "Started at: "
        . date('Y-m-d H:i:s')
        . PHP_EOL;

    // ==========================================
    // STEP 1 - SEED INGREDIENTS
    // ==========================================

    echo PHP_EOL;
    echo "===== PHASE 1: INGREDIENT SEEDING ====="
        . PHP_EOL;

    $ingredientResult = seedIngredients();

    if ($ingredientResult['failed'] !== 0) {

        throw new RuntimeException(
            'Ingredient seeding failed. '
            . 'Recipe seeding has been cancelled.'
        );
    }

    echo PHP_EOL;
    echo "PHASE 1 COMPLETED SUCCESSFULLY."
        . PHP_EOL;

    // ==========================================
    // STEP 2 - SEED RECIPES AND RELATIONSHIPS
    // ==========================================

    echo PHP_EOL;
    echo "===== PHASE 2: RECIPE SEEDING ====="
        . PHP_EOL;

    $recipeResult = seedRecipes();

    if ($recipeResult['failed'] !== 0) {

        throw new RuntimeException(
            'Recipe seeding failed.'
        );
    }

    echo PHP_EOL;
    echo "PHASE 2 COMPLETED SUCCESSFULLY."
        . PHP_EOL;

    // ==========================================
    // STEP 3 - CONNECT TO DATABASE
    // ==========================================

    $pdo = getDatabaseConnection();

    // ==========================================
    // STEP 4 - VERIFY DATABASE TOTALS
    // ==========================================

    echo PHP_EOL;
    echo "===== PHASE 3: DATABASE VERIFICATION ====="
        . PHP_EOL;

    $totalIngredients = (int) $pdo->query(
        "SELECT COUNT(*) FROM ingredients"
    )->fetchColumn();

    $totalRecipes = (int) $pdo->query(
        "SELECT COUNT(*) FROM recipes"
    )->fetchColumn();

    $totalRelationships = (int) $pdo->query(
        "SELECT COUNT(*) FROM recipe_ingredients"
    )->fetchColumn();

    // ==========================================
    // STEP 5 - VERIFY MINIMUM EXPECTED RECORDS
    // ==========================================

    if (
        $totalIngredients <
        $ingredientResult['dataset_records']
    ) {

        throw new RuntimeException(
            'Ingredient count verification failed.'
        );
    }

    if (
        $totalRecipes <
        $recipeResult['dataset_records']
    ) {

        throw new RuntimeException(
            'Recipe count verification failed.'
        );
    }

    if (
        $totalRelationships <
        $recipeResult['expected_relationships']
    ) {

        throw new RuntimeException(
            'Relationship count verification failed.'
        );
    }

    // ==========================================
    // STEP 6 - CHECK RECIPES WITHOUT INGREDIENTS
    // ==========================================

    $recipesWithoutIngredients = (int) $pdo->query(
        "SELECT COUNT(*)
         FROM recipes r
         WHERE NOT EXISTS (
             SELECT 1
             FROM recipe_ingredients ri
             WHERE ri.recipe_id = r.id
         )"
    )->fetchColumn();

    if ($recipesWithoutIngredients > 0) {

        throw new RuntimeException(
            'Found '
            . $recipesWithoutIngredients
            . ' recipe(s) without ingredients.'
        );
    }

    // ==========================================
    // STEP 7 - CHECK DUPLICATE RELATIONSHIPS
    // ==========================================

    $duplicateRelationships = (int) $pdo->query(
        "SELECT COUNT(*)
         FROM (
             SELECT recipe_id, ingredient_id
             FROM recipe_ingredients
             GROUP BY recipe_id, ingredient_id
             HAVING COUNT(*) > 1
         ) AS duplicates"
    )->fetchColumn();

    if ($duplicateRelationships > 0) {

        throw new RuntimeException(
            'Duplicate ingredient relationships detected.'
        );
    }

    echo "Database verification successful."
        . PHP_EOL;

    // ==========================================
    // STEP 8 - CALCULATE EXECUTION TIME
    // ==========================================

    $executionTime = round(
        microtime(true) - $startTime,
        4
    );

    // ==========================================
    // STEP 9 - DISPLAY INGREDIENT SUMMARY
    // ==========================================

    echo PHP_EOL;
    echo "==========================================" . PHP_EOL;
    echo "          MASTER SEEDING SUMMARY          " . PHP_EOL;
    echo "==========================================" . PHP_EOL;

    echo PHP_EOL;
    echo "INGREDIENTS" . PHP_EOL;

    echo "Dataset records: "
        . $ingredientResult['dataset_records']
        . PHP_EOL;

    echo "Inserted: "
        . $ingredientResult['inserted']
        . PHP_EOL;

    echo "Skipped: "
        . $ingredientResult['skipped']
        . PHP_EOL;

    echo "Failed: "
        . $ingredientResult['failed']
        . PHP_EOL;

    // ==========================================
    // STEP 10 - DISPLAY RECIPE SUMMARY
    // ==========================================

    echo PHP_EOL;
    echo "RECIPES" . PHP_EOL;

    echo "Dataset records: "
        . $recipeResult['dataset_records']
        . PHP_EOL;

    echo "Inserted: "
        . $recipeResult['inserted']
        . PHP_EOL;

    echo "Skipped: "
        . $recipeResult['skipped']
        . PHP_EOL;

    echo "Failed: "
        . $recipeResult['failed']
        . PHP_EOL;

    // ==========================================
    // STEP 11 - DISPLAY RELATIONSHIP SUMMARY
    // ==========================================

    echo PHP_EOL;
    echo "RECIPE INGREDIENT RELATIONSHIPS"
        . PHP_EOL;

    echo "Expected relationships: "
        . $recipeResult['expected_relationships']
        . PHP_EOL;

    echo "Inserted: "
        . $recipeResult['inserted_relationships']
        . PHP_EOL;

    echo "Skipped: "
        . $recipeResult['skipped_relationships']
        . PHP_EOL;

    // ==========================================
    // STEP 12 - DISPLAY FINAL DATABASE TOTALS
    // ==========================================

    echo PHP_EOL;
    echo "FINAL DATABASE TOTALS" . PHP_EOL;

    echo "Total ingredients: "
        . $totalIngredients
        . PHP_EOL;

    echo "Total recipes: "
        . $totalRecipes
        . PHP_EOL;

    echo "Total relationships: "
        . $totalRelationships
        . PHP_EOL;

    echo "Recipes without ingredients: "
        . $recipesWithoutIngredients
        . PHP_EOL;

    echo "Duplicate relationships: "
        . $duplicateRelationships
        . PHP_EOL;

    echo PHP_EOL;

    echo "Execution time: "
        . $executionTime
        . " seconds"
        . PHP_EOL;

    echo "Completed at: "
        . date('Y-m-d H:i:s')
        . PHP_EOL;

    echo PHP_EOL;
    echo "==========================================" . PHP_EOL;
    echo "    DATABASE SEEDING COMPLETED SUCCESSFULLY" . PHP_EOL;
    echo "==========================================" . PHP_EOL;

    // ==========================================
    // STEP 13 - RETURN RESULTS
    // ==========================================

    return [

        'success' => true,

        'ingredients' => $ingredientResult,

        'recipes' => $recipeResult,

        'database_totals' => [

            'ingredients' => $totalIngredients,

            'recipes' => $totalRecipes,

            'relationships' => $totalRelationships
        ],

        'verification' => [

            'recipes_without_ingredients' =>
                $recipesWithoutIngredients,

            'duplicate_relationships' =>
                $duplicateRelationships
        ],

        'execution_time' => $executionTime
    ];
}

// ==========================================
// RUN ONLY WHEN EXECUTED DIRECTLY VIA CLI
// ==========================================

if (
    PHP_SAPI === 'cli' &&
    realpath($_SERVER['SCRIPT_FILENAME'] ?? '') ===
    realpath(__FILE__)
) {

    try {

        seedAll();

        exit(0);

    } catch (Throwable $e) {

        echo PHP_EOL;
        echo "==========================================" . PHP_EOL;
        echo "          DATABASE SEEDING FAILED          " . PHP_EOL;
        echo "==========================================" . PHP_EOL;

        echo "Error: "
            . $e->getMessage()
            . PHP_EOL;

        echo "Previously committed changes may remain."
            . PHP_EOL;

        exit(1);
    }
}