<?php

declare(strict_types=1);

require_once __DIR__ .
    '/../config/database.php';

require_once __DIR__ .
    '/../models/RecipeSubmission.php';

require_once __DIR__ .
    '/../middleware/AuthMiddleware.php';

require_once __DIR__ .
    '/../validators/RecipeSubmissionValidator.php';

require_once __DIR__ .
    '/../validators/RecipeValidator.php';

class RecipeApprovalService
{
    private PDO $pdo;

    private RecipeSubmission $submissionModel;

    public function __construct()
    {
        $this->pdo = getDatabaseConnection();

        $this->submissionModel =
            new RecipeSubmission();
    }

    // ==============================
    // ADMINISTRATOR AUTHORISATION
    // ==============================

    private function requireApprover(): array
    {
        $admin = AuthMiddleware::requireAdmin();

        AuthMiddleware::requirePermission(
            'submission.approve'
        );

        return $admin;
    }

    // ==============================
    // VALIDATE SUBMISSION ID
    // ==============================

    private function validateSubmissionId(
        mixed $submissionId
    ): int {

        $error =
            RecipeSubmissionValidator
                ::validateSubmissionId(
                    $submissionId
                );

        if ($error !== null) {

            throw new InvalidArgumentException(
                $error
            );
        }

        return (int) $submissionId;
    }

    // ==============================
    // PREPARE RECIPE DATA
    // ==============================

    private function prepareRecipeData(
        array $submission
    ): array {

        $recipe = [
            'title' => $submission['title'],

            'description' =>
                $submission['description'],

            'instructions' =>
                $submission['instructions'],

            'prep_time' =>
                $submission['prep_time'],

            'cooking_time' =>
                $submission['cooking_time'],

            'servings' =>
                $submission['servings'],

            'difficulty' =>
                $submission['difficulty'] ?? 'Easy',

            'region' =>
                $submission['region'],

            'category' =>
                $submission['category'],

            'dietary_type' =>
                $submission['dietary_type'],

            'image' =>
                $submission['image']
        ];

        $errors = RecipeValidator::validate(
            $recipe
        );

        if (!empty($errors)) {

            throw new InvalidArgumentException(
                implode(' ', $errors)
            );
        }

        return $recipe;
    }

    // ==============================
    // FIND EXISTING INGREDIENT
    // ==============================

    private function findIngredient(
        string $name
    ): ?array {

        $stmt = $this->pdo->prepare(
            "SELECT id, name
             FROM ingredients
             WHERE name = :name
             LIMIT 1"
        );

        $stmt->execute([
            'name' => $name
        ]);

        $ingredient = $stmt->fetch();

        if ($ingredient === false) {
            return null;
        }

        return [
            'id' => (int) $ingredient['id'],

            'name' => $ingredient['name']
        ];
    }

    // ==============================
    // ANALYSE INGREDIENTS
    // ==============================

    private function analyseIngredients(
        array $ingredients
    ): array {

        $error =
            RecipeSubmissionValidator
                ::validateIngredients(
                    $ingredients
                );

        if ($error !== null) {

            throw new InvalidArgumentException(
                $error
            );
        }

        $existing = [];
        $new = [];
        $resolvedIds = [];

        foreach ($ingredients as $ingredient) {

            $name = trim(
                $ingredient['name']
            );

            $quantity = trim(
                $ingredient['quantity']
            );

            $unit = isset($ingredient['unit'])
                ? trim($ingredient['unit'])
                : null;

            if ($unit === '') {
                $unit = null;
            }

            $match = $this->findIngredient(
                $name
            );

            if ($match !== null) {

                if (
                    isset(
                        $resolvedIds[$match['id']]
                    )
                ) {

                    throw new InvalidArgumentException(
                        'Multiple submitted ingredients ' .
                        'resolve to the same ingredient: ' .
                        $match['name']
                    );
                }

                $resolvedIds[$match['id']] = true;

                $existing[] = [
                    'ingredient_id' =>
                        $match['id'],

                    'name' =>
                        $match['name'],

                    'quantity' =>
                        $quantity,

                    'unit' =>
                        $unit
                ];

            } else {

                $new[] = [
                    'name' => $name,

                    'quantity' => $quantity,

                    'unit' => $unit
                ];
            }
        }

        return [
            'existing_ingredients' => $existing,

            'new_ingredients' => $new,

            'existing_count' => count($existing),

            'new_count' => count($new),

            'total_count' =>
                count($existing) + count($new)
        ];
    }

    // ==============================
    // FIND SIMILAR RECIPE TITLES
    // ==============================

    private function findMatchingRecipes(
        string $title
    ): array {

        $stmt = $this->pdo->prepare(
            "SELECT id, title, region, category
             FROM recipes
             WHERE title = :title
             ORDER BY id ASC"
        );

        $stmt->execute([
            'title' => $title
        ]);

        $records = $stmt->fetchAll();

        foreach ($records as &$record) {

            $record['id'] =
                (int) $record['id'];
        }

        unset($record);

        return $records;
    }

    // ==============================
    // PREPARE APPROVAL
    // ==============================

    public function prepareApproval(
        mixed $submissionId
    ): array {

        $admin = $this->requireApprover();

        $submissionId =
            $this->validateSubmissionId(
                $submissionId
            );

        $submission =
            $this->submissionModel->getById(
                $submissionId
            );

        if ($submission === null) {

            throw new RuntimeException(
                'Recipe submission not found.'
            );
        }

        if ($submission['status'] !== 'Pending') {

            throw new RuntimeException(
                'Only pending submissions can be approved.'
            );
        }

        if (
            $submission['published_recipe_id']
                !== null ||
            $submission['reviewed_by']
                !== null ||
            $submission['reviewed_at']
                !== null ||
            $submission['rejection_reason']
                !== null
        ) {

            throw new RuntimeException(
                'Submission contains inconsistent ' .
                'moderation information.'
            );
        }

        $recipeData =
            $this->prepareRecipeData(
                $submission
            );

        $ingredientAnalysis =
            $this->analyseIngredients(
                $submission['ingredients']
            );

        $matchingRecipes =
            $this->findMatchingRecipes(
                $recipeData['title']
            );

        $warnings = [];

        if (!empty($matchingRecipes)) {

            $warnings[] =
                'A published recipe with the same ' .
                'title already exists.';
        }

        if (
            $ingredientAnalysis['new_count'] > 0
        ) {

            $warnings[] =
                'This submission contains new ' .
                'ingredients requiring review.';
        }

        if ($recipeData['dietary_type'] === null) {

            $warnings[] =
                'Dietary classification is missing.';
        }

        if ($recipeData['region'] === null) {

            $warnings[] =
                'Regional classification is missing.';
        }

        if ($recipeData['category'] === null) {

            $warnings[] =
                'Recipe category is missing.';
        }

        return [
            'submission_id' =>
                $submissionId,

            'status' =>
                $submission['status'],

            'contributor_id' =>
                (int) $submission['user_id'],

            'reviewer_id' =>
                (int) $admin['id'],

            'reviewer_name' =>
                $admin['name'],

            'recipe' =>
                $recipeData,

            'ingredients' =>
                $ingredientAnalysis,

            'matching_recipes' =>
                $matchingRecipes,

            'warnings' =>
                $warnings,

            'requires_manual_review' =>
                !empty($warnings),

            'validation_passed' =>
                true,

            'published' =>
                false,

            'message' =>
                'Approval preview prepared successfully.'
        ];
    }
}
