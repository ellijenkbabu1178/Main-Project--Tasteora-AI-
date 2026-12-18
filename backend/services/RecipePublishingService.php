<?php

declare(strict_types=1);

require_once __DIR__ .
    '/../config/database.php';

require_once __DIR__ .
    '/../middleware/AuthMiddleware.php';

require_once __DIR__ .
    '/../validators/RecipeSubmissionValidator.php';

require_once __DIR__ .
    '/../validators/RecipeValidator.php';

class RecipePublishingService
{
    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = getDatabaseConnection();
    }

    // ADMINISTRATOR AUTHORISATION

    private function requirePublisher(): array
    {
        $admin = AuthMiddleware::requireAdmin();

        AuthMiddleware::requirePermission(
            'submission.approve'
        );

        return $admin;
    }

    // VALIDATE SUBMISSION ID

    private function validateSubmissionId(
        mixed $submissionId
    ): int {

        $error = RecipeSubmissionValidator
            ::validateSubmissionId($submissionId);

        if ($error !== null) {
            throw new InvalidArgumentException(
                $error
            );
        }

        return (int) $submissionId;
    }

    // LOCK ADMINISTRATOR

    private function lockAdministrator(
        int $adminId
    ): array {

        $stmt = $this->pdo->prepare(
            "SELECT id, name, role
             FROM users
             WHERE id = :id
             FOR SHARE"
        );

        $stmt->execute([
            'id' => $adminId
        ]);

        $admin = $stmt->fetch();

        if (
            $admin === false ||
            $admin['role'] !== 'admin'
        ) {

            throw new AuthorizationException(
                'Administrator permission required.'
            );
        }

        return $admin;
    }

    // LOCK SUBMISSION

    private function lockSubmission(
        int $submissionId
    ): array {

        $stmt = $this->pdo->prepare(
            "SELECT *
             FROM recipe_submissions
             WHERE id = :id
             FOR UPDATE"
        );

        $stmt->execute([
            'id' => $submissionId
        ]);

        $submission = $stmt->fetch();

        if ($submission === false) {

            throw new RuntimeException(
                'Recipe submission not found.'
            );
        }

        if ($submission['status'] !== 'Pending') {

            throw new RuntimeException(
                'Only pending submissions can be published.'
            );
        }

        if (
            $submission['published_recipe_id'] !== null ||
            $submission['reviewed_by'] !== null ||
            $submission['reviewed_at'] !== null ||
            $submission['rejection_reason'] !== null
        ) {

            throw new RuntimeException(
                'Inconsistent moderation information.'
            );
        }

        return $submission;
    }

    // VALIDATE RECIPE DATA

    private function prepareRecipe(
        array $submission
    ): array {

        $recipe = [
            'title' => $submission['title'],
            'description' => $submission['description'],
            'instructions' => $submission['instructions'],
            'prep_time' => $submission['prep_time'],
            'cooking_time' => $submission['cooking_time'],
            'servings' => $submission['servings'],
            'difficulty' =>
                $submission['difficulty'] ?? 'Easy',
            'region' => $submission['region'],
            'category' => $submission['category'],
            'dietary_type' => $submission['dietary_type'],
            'image' => $submission['image']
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

    // DECODE SUBMITTED INGREDIENTS

    private function prepareIngredients(
        string $json
    ): array {

        try {

            $ingredients = json_decode(
                $json,
                true,
                512,
                JSON_THROW_ON_ERROR
            );

        } catch (JsonException $e) {

            throw new RuntimeException(
                'Stored ingredient JSON is invalid.',
                0,
                $e
            );
        }

        $error = RecipeSubmissionValidator
            ::validateIngredients($ingredients);

        if ($error !== null) {

            throw new InvalidArgumentException(
                $error
            );
        }

        return $ingredients;
    }

    // CHECK EXISTING RECIPE TITLE

    private function recipeTitleExists(
        string $title
    ): bool {

        $stmt = $this->pdo->prepare(
            "SELECT id
             FROM recipes
             WHERE title = :title
             LIMIT 1
             FOR UPDATE"
        );

        $stmt->execute([
            'title' => $title
        ]);

        return $stmt->fetch() !== false;
    }

    // FIND EXISTING INGREDIENT

    private function findIngredient(
        string $name
    ): ?int {

        $stmt = $this->pdo->prepare(
            "SELECT id
             FROM ingredients
             WHERE name = :name
             LIMIT 1
             FOR UPDATE"
        );

        $stmt->execute([
            'name' => $name
        ]);

        $record = $stmt->fetch();

        return $record === false
            ? null
            : (int) $record['id'];
    }

    // RESOLVE OR CREATE INGREDIENT

    private function resolveIngredient(
        string $name,
        bool $allowNewIngredients
    ): array {

        $existingId = $this->findIngredient(
            $name
        );

        if ($existingId !== null) {

            return [
                'id' => $existingId,
                'created' => false
            ];
        }

        if (!$allowNewIngredients) {

            throw new RuntimeException(
                'New ingredient requires approval: ' .
                $name
            );
        }

        try {

            $stmt = $this->pdo->prepare(
                "INSERT INTO ingredients (name)
                 VALUES (:name)"
            );

            $stmt->execute([
                'name' => $name
            ]);

            return [
                'id' => (int) $this->pdo->lastInsertId(),
                'created' => true
            ];

        } catch (PDOException $e) {

            $mysqlError = $e->errorInfo[1] ?? null;

            if ($mysqlError !== 1062) {
                throw $e;
            }

            // Another transaction may have
            // created the same ingredient.

            $existingId = $this->findIngredient(
                $name
            );

            if ($existingId === null) {
                throw $e;
            }

            return [
                'id' => $existingId,
                'created' => false
            ];
        }
    }

    // INSERT PUBLIC RECIPE

    private function insertRecipe(
        array $recipe,
        int $contributorId
    ): int {

        $stmt = $this->pdo->prepare(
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
                image,
                created_by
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
                :image,
                :created_by
             )"
        );

        $recipe['created_by'] = $contributorId;

        foreach ($recipe as $key => $value) {

            $type = match (true) {
                $value === null => PDO::PARAM_NULL,
                is_int($value) => PDO::PARAM_INT,
                default => PDO::PARAM_STR
            };

            $stmt->bindValue(
                ':' . $key,
                $value,
                $type
            );
        }

        $stmt->execute();

        return (int) $this->pdo->lastInsertId();
    }

    // INSERT INGREDIENT RELATIONSHIP

    private function insertRelationship(
        int $recipeId,
        int $ingredientId,
        string $quantity,
        ?string $unit
    ): void {

        $stmt = $this->pdo->prepare(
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

        $stmt->bindValue(
            ':recipe_id',
            $recipeId,
            PDO::PARAM_INT
        );

        $stmt->bindValue(
            ':ingredient_id',
            $ingredientId,
            PDO::PARAM_INT
        );

        $stmt->bindValue(
            ':quantity',
            $quantity,
            PDO::PARAM_STR
        );

        $stmt->bindValue(
            ':unit',
            $unit,
            $unit === null
                ? PDO::PARAM_NULL
                : PDO::PARAM_STR
        );

        $stmt->execute();
    }

    // RECORD FINAL APPROVAL

    private function recordApproval(
        int $submissionId,
        int $adminId,
        int $recipeId
    ): void {

        $stmt = $this->pdo->prepare(
            "UPDATE recipe_submissions
             SET status = 'Approved',
                 reviewed_by = :reviewed_by,
                 reviewed_at = NOW(),
                 rejection_reason = NULL,
                 published_recipe_id = :recipe_id
             WHERE id = :id
             AND status = 'Pending'"
        );

        $stmt->execute([
            'reviewed_by' => $adminId,
            'recipe_id' => $recipeId,
            'id' => $submissionId
        ]);

        if ($stmt->rowCount() !== 1) {

            throw new RuntimeException(
                'Unable to record recipe approval.'
            );
        }
    }

    // MAIN PUBLISHING FUNCTION

    public function publishSubmission(
        mixed $submissionId,
        bool $allowNewIngredients = false,
        bool $allowDuplicateTitle = false
    ): array {

        $admin = $this->requirePublisher();

        $adminId = (int) $admin['id'];

        $submissionId =
            $this->validateSubmissionId(
                $submissionId
            );

        $this->pdo->beginTransaction();

        try {

            $reviewer =
                $this->lockAdministrator($adminId);

            $submission =
                $this->lockSubmission($submissionId);

            $recipe =
                $this->prepareRecipe($submission);

            $ingredients =
                $this->prepareIngredients(
                    $submission['ingredients']
                );

            // Check duplicate recipe titles.

            if (
                !$allowDuplicateTitle &&
                $this->recipeTitleExists(
                    $recipe['title']
                )
            ) {

                throw new RuntimeException(
                    'A recipe with this title already exists.'
                );
            }

            // Insert public recipe.

            $recipeId = $this->insertRecipe(
                $recipe,
                (int) $submission['user_id']
            );

            $resolvedIds = [];
            $createdIngredients = [];
            $existingCount = 0;

            // Resolve and link ingredients.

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

                $resolved = $this->resolveIngredient(
                    $name,
                    $allowNewIngredients
                );

                $ingredientId = $resolved['id'];

                // Detect duplicate resolved IDs.

                if (isset($resolvedIds[$ingredientId])) {

                    throw new RuntimeException(
                        'Duplicate resolved ingredient: ' .
                        $name
                    );
                }

                $resolvedIds[$ingredientId] = true;

                if ($resolved['created']) {

                    $createdIngredients[] = [
                        'id' => $ingredientId,
                        'name' => $name
                    ];

                } else {

                    $existingCount++;
                }

                $this->insertRelationship(
                    $recipeId,
                    $ingredientId,
                    $quantity,
                    $unit
                );
            }

            // Record final approval.

            $this->recordApproval(
                $submissionId,
                $adminId,
                $recipeId
            );

            $stmt = $this->pdo->prepare(
                "SELECT reviewed_at
                 FROM recipe_submissions
                 WHERE id = :id"
            );

            $stmt->execute([
                'id' => $submissionId
            ]);

            $reviewedAt = $stmt->fetchColumn();

            $response = [
                'action' => 'published',
                'submission_id' => $submissionId,
                'recipe_id' => $recipeId,
                'title' => $recipe['title'],
                'status' => 'Approved',

                'contributor_id' =>
                    (int) $submission['user_id'],

                'reviewer_id' => $adminId,

                'reviewer_name' =>
                    $reviewer['name'],

                'reviewed_at' => $reviewedAt,

                'total_ingredients' =>
                    count($resolvedIds),

                'existing_ingredients' =>
                    $existingCount,

                'new_ingredients' =>
                    count($createdIngredients),

                'created_ingredients' =>
                    $createdIngredients,

                'published' => true,

                'message' =>
                    'Recipe approved and published successfully.'
            ];

            $this->pdo->commit();

            return $response;

        } catch (Throwable $e) {

            if ($this->pdo->inTransaction()) {

                $this->pdo->rollBack();
            }

            throw $e;
        }
    }
}
