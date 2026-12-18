<?php

require_once __DIR__ . '/../../backend/models/Ingredient.php';
require_once __DIR__ . '/../../backend/validators/IngredientValidator.php';

// ==========================================
// INGREDIENT DATABASE SEEDER
// ==========================================

function seedIngredients(): array
{
    $datasetPath = __DIR__ . '/../datasets/ingredients.json';

    // ==========================================
    // STEP 1 - CHECK DATASET FILE
    // ==========================================

    if (!is_file($datasetPath)) {

        throw new RuntimeException(
            'Ingredient dataset file not found.'
        );
    }

    // ==========================================
    // STEP 2 - READ JSON FILE
    // ==========================================

    $json = file_get_contents($datasetPath);

    if ($json === false) {

        throw new RuntimeException(
            'Unable to read ingredient dataset.'
        );
    }

    // ==========================================
    // STEP 3 - DECODE JSON
    // ==========================================

    $ingredients = json_decode(
        $json,
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (
        !is_array($ingredients) ||
        !array_is_list($ingredients) ||
        empty($ingredients)
    ) {

        throw new RuntimeException(
            'Ingredient dataset must contain a non-empty array.'
        );
    }

    echo "===== INGREDIENT DATABASE SEEDER ====="
        . PHP_EOL;

    echo "Dataset records: "
        . count($ingredients) . PHP_EOL;

    // ==========================================
    // STEP 4 - VALIDATE COMPLETE DATASET
    // ==========================================

    $names = [];

    foreach ($ingredients as $index => $data) {

        if (!is_array($data)) {

            throw new RuntimeException(
                'Invalid record at position ' . ($index + 1)
            );
        }

        $errors = IngredientValidator::validate($data);

        if (!empty($errors)) {

            throw new InvalidArgumentException(
                'Invalid ingredient at position '
                . ($index + 1)
                . ': '
                . implode(' ', $errors)
            );
        }

        $normalisedName = mb_strtolower(
            trim($data['name']),
            'UTF-8'
        );

        if (isset($names[$normalisedName])) {

            throw new InvalidArgumentException(
                'Duplicate ingredient in dataset: '
                . $data['name']
            );
        }

        $names[$normalisedName] = true;
    }

    echo "Dataset validation successful."
        . PHP_EOL;

    // ==========================================
    // STEP 5 - INITIALISE INGREDIENT MODEL
    // ==========================================

    $ingredientModel = new Ingredient();

    $inserted = 0;
    $skipped = 0;
    $failed = 0;

    echo PHP_EOL . "===== IMPORTING INGREDIENTS ====="
        . PHP_EOL;

    // ==========================================
    // STEP 6 - IMPORT INGREDIENTS
    // ==========================================

    foreach ($ingredients as $data) {

        $name = trim($data['name']);

        try {

            // Check whether ingredient already exists
            $existing = $ingredientModel->getByName(
                $name
            );

            if ($existing !== null) {

                echo "SKIPPED: " . $name
                    . " (Already exists)"
                    . PHP_EOL;

                $skipped++;

                continue;
            }

            // Create new ingredient
            $id = $ingredientModel->create($data);

            echo "INSERTED: " . $name
                . " (ID: " . $id . ")"
                . PHP_EOL;

            $inserted++;

        } catch (Throwable $e) {

            echo "FAILED: " . $name
                . " - " . $e->getMessage()
                . PHP_EOL;

            $failed++;
        }
    }

    // ==========================================
    // STEP 7 - VERIFY DATABASE TOTAL
    // ==========================================

    $totalIngredients = count(
        $ingredientModel->getAll()
    );

    // ==========================================
    // STEP 8 - DISPLAY SUMMARY
    // ==========================================

    echo PHP_EOL . "===== SEEDING SUMMARY ====="
        . PHP_EOL;

    echo "Dataset records: "
        . count($ingredients) . PHP_EOL;

    echo "Inserted: " . $inserted . PHP_EOL;

    echo "Skipped: " . $skipped . PHP_EOL;

    echo "Failed: " . $failed . PHP_EOL;

    echo "Total database ingredients: "
        . $totalIngredients . PHP_EOL;

    if ($failed === 0) {

        echo "INGREDIENT SEEDING COMPLETED SUCCESSFULLY!"
            . PHP_EOL;

    } else {

        echo "SEEDING COMPLETED WITH ERRORS."
            . PHP_EOL;
    }

    return [
        'dataset_records' => count($ingredients),
        'inserted' => $inserted,
        'skipped' => $skipped,
        'failed' => $failed,
        'total_ingredients' => $totalIngredients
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

        $result = seedIngredients();

        exit($result['failed'] === 0 ? 0 : 1);

    } catch (Throwable $e) {

        echo "SEEDING ERROR: "
            . $e->getMessage()
            . PHP_EOL;

        exit(1);
    }
}