<?php

require_once __DIR__ . '/../../backend/config/database.php';
require_once __DIR__ . '/../../backend/validators/RecipeValidator.php';
require_once __DIR__ . '/../../backend/validators/RecipeIngredientValidator.php';

// ==========================================
// RECIPE AND INGREDIENT RELATIONSHIP SEEDER
// ==========================================

function seedRecipes(): array
{
    $datasetPath = __DIR__ . '/../datasets/recipes.json';

    // ==========================================
    // STEP 1 - CHECK DATASET FILE
    // ==========================================

    if (!is_file($datasetPath)) {
        throw new RuntimeException(
            'Recipe dataset file not found.'
        );
    }

    $json = file_get_contents($datasetPath);

    if ($json === false) {
        throw new RuntimeException(
            'Unable to read recipe dataset.'
        );
    }

    // ==========================================
    // STEP 2 - DECODE JSON
    // ==========================================

    $recipes = json_decode(
        $json,
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (
        !is_array($recipes) ||
        !array_is_list($recipes) ||
        empty($recipes)
    ) {
        throw new RuntimeException(
            'Recipe dataset must contain a non-empty array.'
        );
    }

    echo "===== RECIPE DATABASE SEEDER ====="
        . PHP_EOL;

    echo "Dataset recipes: "
        . count($recipes)
        . PHP_EOL;

    // ==========================================
    // STEP 3 - DATABASE CONNECTION
    // ==========================================

    $pdo = getDatabaseConnection();

    // ==========================================
    // STEP 4 - LOAD INGREDIENTS FROM MYSQL
    // ==========================================

    $ingredientRecords = $pdo->query(
        "SELECT id, name FROM ingredients"
    )->fetchAll();

    $ingredientMap = [];

    foreach ($ingredientRecords as $ingredient) {

        $name = mb_strtolower(
            trim($ingredient['name']),
            'UTF-8'
        );

        if (isset($ingredientMap[$name])) {
            throw new RuntimeException(
                'Ambiguous ingredient name: '
                . $ingredient['name']
            );
        }

        $ingredientMap[$name] =
            (int) $ingredient['id'];
    }

    echo "Available database ingredients: "
        . count($ingredientMap)
        . PHP_EOL;

    // ==========================================
    // STEP 5 - VALIDATE COMPLETE DATASET
    // ==========================================

    $titles = [];
    $expectedRelationships = 0;

    foreach ($recipes as $index => $data) {

        if (!is_array($data)) {
            throw new RuntimeException(
                'Invalid recipe at position '
                . ($index + 1)
            );
        }

        $errors = RecipeValidator::validate($data);

        if (!empty($errors)) {
            throw new InvalidArgumentException(
                'Invalid recipe at position '
                . ($index + 1)
                . ': '
                . implode(' ', $errors)
            );
        }

        $normalisedTitle = mb_strtolower(
            trim($data['title']),
            'UTF-8'
        );

        if (isset($titles[$normalisedTitle])) {
            throw new InvalidArgumentException(
                'Duplicate recipe title: '
                . $data['title']
            );
        }

        $titles[$normalisedTitle] = true;

        // Validate ingredient list

        if (
            !isset($data['ingredients']) ||
            !is_array($data['ingredients']) ||
            !array_is_list($data['ingredients']) ||
            empty($data['ingredients'])
        ) {
            throw new InvalidArgumentException(
                'Invalid ingredient list for: '
                . $data['title']
            );
        }

        $usedIngredients = [];

        foreach ($data['ingredients'] as $ingredient) {

            if (
                !is_array($ingredient) ||
                !isset($ingredient['name']) ||
                !is_string($ingredient['name']) ||
                trim($ingredient['name']) === ''
            ) {
                throw new InvalidArgumentException(
                    'Invalid ingredient in: '
                    . $data['title']
                );
            }

            $ingredientName = mb_strtolower(
                trim($ingredient['name']),
                'UTF-8'
            );

            // Check ingredient exists in MySQL

            if (!isset($ingredientMap[$ingredientName])) {
                throw new RuntimeException(
                    'Ingredient not found: '
                    . $ingredient['name']
                    . ' in '
                    . $data['title']
                );
            }

            $ingredientId =
                $ingredientMap[$ingredientName];

            // Prevent duplicate ingredients per recipe

            if (isset($usedIngredients[$ingredientId])) {
                throw new InvalidArgumentException(
                    'Duplicate ingredient: '
                    . $ingredient['name']
                    . ' in '
                    . $data['title']
                );
            }

            $usedIngredients[$ingredientId] = true;

            // Validate relationship fields.
            // Recipe ID 1 is only a placeholder
            // for format validation.

            $relationshipData = [
                'recipe_id' => 1,
                'ingredient_id' => $ingredientId,
                'quantity' =>
                    $ingredient['quantity'] ?? null,
                'unit' =>
                    $ingredient['unit'] ?? null
            ];

            $relationshipErrors =
                RecipeIngredientValidator::validate(
                    $relationshipData
                );

            if (!empty($relationshipErrors)) {
                throw new InvalidArgumentException(
                    'Invalid ingredient relationship in '
                    . $data['title']
                    . ': '
                    . implode(' ', $relationshipErrors)
                );
            }

            $expectedRelationships++;
        }
    }

    echo "Dataset validation successful."
        . PHP_EOL;

    echo "Expected ingredient relationships: "
        . $expectedRelationships
        . PHP_EOL;

    // ==========================================
    // STEP 6 - INITIALISE COUNTERS
    // ==========================================

    $insertedRecipes = 0;
    $skippedRecipes = 0;

    $insertedRelationships = 0;
    $skippedRelationships = 0;

    // ==========================================
    // STEP 7 - PREPARE RECIPE QUERIES
    // ==========================================

    $findRecipe = $pdo->prepare(
        "SELECT id
         FROM recipes
         WHERE title = :title"
    );

    $insertRecipe = $pdo->prepare(
        "INSERT INTO recipes (
            title,
            description,
            instructions,
            prep_time,
            cooking_time,
            servings,
            difficulty,
            region,
            category,
            dietary_type,
            image
        ) VALUES (
            :title,
            :description,
            :instructions,
            :prep_time,
            :cooking_time,
            :servings,
            :difficulty,
            :region,
            :category,
            :dietary_type,
            :image
        )"
    );

    // ==========================================
    // STEP 8 - PREPARE RELATIONSHIP QUERIES
    // ==========================================

    $findRelationship = $pdo->prepare(
        "SELECT id
         FROM recipe_ingredients
         WHERE recipe_id = :recipe_id
         AND ingredient_id = :ingredient_id"
    );

    $insertRelationship = $pdo->prepare(
        "INSERT INTO recipe_ingredients (
            recipe_id,
            ingredient_id,
            quantity,
            unit
        ) VALUES (
            :recipe_id,
            :ingredient_id,
            :quantity,
            :unit
        )"
    );

    // ==========================================
    // STEP 9 - BEGIN DATABASE TRANSACTION
    // ==========================================

    $pdo->beginTransaction();

    try {

        echo PHP_EOL
            . "===== IMPORTING RECIPES ====="
            . PHP_EOL;

        foreach ($recipes as $data) {

            $title = trim($data['title']);

            // ==================================
            // STEP 10 - FIND EXISTING RECIPE
            // ==================================

            $findRecipe->execute([
                'title' => $title
            ]);

            $existingIds = $findRecipe->fetchAll(
                PDO::FETCH_COLUMN
            );

            if (count($existingIds) > 1) {
                throw new RuntimeException(
                    'Multiple recipes found: '
                    . $title
                );
            }

            if (count($existingIds) === 1) {

                $recipeId = (int) $existingIds[0];

                $skippedRecipes++;

                echo PHP_EOL
                    . "EXISTING RECIPE: "
                    . $title
                    . " (ID: "
                    . $recipeId
                    . ")"
                    . PHP_EOL;

            } else {

                // ==============================
                // STEP 11 - INSERT NEW RECIPE
                // ==============================

                $insertRecipe->execute([

                    'title' => $title,

                    'description' =>
                        $data['description'] ?? null,

                    'instructions' =>
                        $data['instructions'],

                    'prep_time' =>
                        $data['prep_time'] ?? null,

                    'cooking_time' =>
                        $data['cooking_time'] ?? null,

                    'servings' =>
                        $data['servings'] ?? null,

                    'difficulty' =>
                        $data['difficulty'] ?? 'Easy',

                    'region' =>
                        $data['region'] ?? null,

                    'category' =>
                        $data['category'] ?? null,

                    'dietary_type' =>
                        $data['dietary_type'] ?? null,

                    'image' =>
                        $data['image'] ?? null
                ]);

                $recipeId =
                    (int) $pdo->lastInsertId();

                $insertedRecipes++;

                echo PHP_EOL
                    . "INSERTED RECIPE (Pending commit): "
                    . $title
                    . " (ID: "
                    . $recipeId
                    . ")"
                    . PHP_EOL;
            }

            // ==================================
            // STEP 12 - PROCESS INGREDIENTS
            // ==================================

            foreach ($data['ingredients'] as $ingredient) {

                $ingredientName = mb_strtolower(
                    trim($ingredient['name']),
                    'UTF-8'
                );

                $ingredientId =
                    $ingredientMap[$ingredientName];

                // Check existing relationship

                $findRelationship->execute([

                    'recipe_id' => $recipeId,

                    'ingredient_id' => $ingredientId
                ]);

                $existingRelationship =
                    $findRelationship->fetchColumn();

                if ($existingRelationship !== false) {

                    $skippedRelationships++;

                    echo "  SKIPPED INGREDIENT: "
                        . $ingredient['name']
                        . PHP_EOL;

                    continue;
                }

                // Prepare relationship data

                $relationshipData = [

                    'recipe_id' => $recipeId,

                    'ingredient_id' => $ingredientId,

                    'quantity' =>
                        isset($ingredient['quantity'])
                            ? trim($ingredient['quantity'])
                            : null,

                    'unit' =>
                        isset($ingredient['unit'])
                            ? trim($ingredient['unit'])
                            : null
                ];

                // Validate actual database IDs

                $errors =
                    RecipeIngredientValidator::validate(
                        $relationshipData
                    );

                if (!empty($errors)) {
                    throw new InvalidArgumentException(
                        implode(' ', $errors)
                    );
                }

                // Insert relationship

                $insertRelationship->execute(
                    $relationshipData
                );

                $insertedRelationships++;

                echo "  LINKED INGREDIENT (Pending commit): "
                    . $ingredient['name']
                    . PHP_EOL;
            }
        }

        // ==========================================
        // STEP 13 - VERIFY IMPORT COUNTERS
        // ==========================================

        if (
            $insertedRecipes + $skippedRecipes
            !== count($recipes)
        ) {
            throw new RuntimeException(
                'Recipe count mismatch.'
            );
        }

        if (
            $insertedRelationships +
            $skippedRelationships
            !== $expectedRelationships
        ) {
            throw new RuntimeException(
                'Ingredient relationship count mismatch.'
            );
        }

        // ==========================================
        // STEP 14 - GET DATABASE TOTALS
        // ==========================================

        $totalRecipes = (int) $pdo->query(
            "SELECT COUNT(*) FROM recipes"
        )->fetchColumn();

        $totalIngredients = (int) $pdo->query(
            "SELECT COUNT(*) FROM ingredients"
        )->fetchColumn();

        $totalRelationships = (int) $pdo->query(
            "SELECT COUNT(*) FROM recipe_ingredients"
        )->fetchColumn();

        // ==========================================
        // STEP 15 - COMMIT TRANSACTION
        // ==========================================

        $pdo->commit();

        echo PHP_EOL
            . "Transaction committed successfully."
            . PHP_EOL;

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {

            $pdo->rollBack();

            echo PHP_EOL
                . "Transaction rolled back."
                . PHP_EOL;
        }

        throw $e;
    }

    // ==========================================
    // STEP 16 - DISPLAY FINAL SUMMARY
    // ==========================================

    echo PHP_EOL
        . "===== RECIPE SEEDING SUMMARY ====="
        . PHP_EOL;

    echo "Dataset recipes: "
        . count($recipes)
        . PHP_EOL;

    echo "Inserted recipes: "
        . $insertedRecipes
        . PHP_EOL;

    echo "Skipped recipes: "
        . $skippedRecipes
        . PHP_EOL;

    echo "Failed recipes: 0"
        . PHP_EOL;

    echo PHP_EOL
        . "===== RELATIONSHIP SUMMARY ====="
        . PHP_EOL;

    echo "Expected relationships: "
        . $expectedRelationships
        . PHP_EOL;

    echo "Inserted relationships: "
        . $insertedRelationships
        . PHP_EOL;

    echo "Skipped relationships: "
        . $skippedRelationships
        . PHP_EOL;

    echo "Failed relationships: 0"
        . PHP_EOL;

    echo PHP_EOL
        . "===== DATABASE TOTALS ====="
        . PHP_EOL;

    echo "Total recipes: "
        . $totalRecipes
        . PHP_EOL;

    echo "Total ingredients: "
        . $totalIngredients
        . PHP_EOL;

    echo "Total recipe ingredient relationships: "
        . $totalRelationships
        . PHP_EOL;

    echo PHP_EOL
        . "RECIPE SEEDING COMPLETED SUCCESSFULLY!"
        . PHP_EOL;

    return [

        'dataset_records' =>
            count($recipes),

        'inserted' =>
            $insertedRecipes,

        'skipped' =>
            $skippedRecipes,

        'failed' => 0,

        'expected_relationships' =>
            $expectedRelationships,

        'inserted_relationships' =>
            $insertedRelationships,

        'skipped_relationships' =>
            $skippedRelationships,

        'total_recipes' =>
            $totalRecipes,

        'total_ingredients' =>
            $totalIngredients,

        'total_relationships' =>
            $totalRelationships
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

        seedRecipes();

        exit(0);

    } catch (Throwable $e) {

        echo "SEEDING ERROR: "
            . $e->getMessage()
            . PHP_EOL;

        exit(1);
    }
}