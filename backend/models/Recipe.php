<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../validators/RecipeValidator.php';

class Recipe
{
    private PDO $pdo;

    // Initialise database connection
    public function __construct()
    {
        $this->pdo = getDatabaseConnection();
    }

    // ==========================================
    // CREATE - Add a new recipe
    // ==========================================

    public function create(array $data): int
    {
        // Validate recipe data
        $errors = RecipeValidator::validate($data);

        if (!empty($errors)) {
            throw new InvalidArgumentException(
                implode(' ', $errors)
            );
        }

        $sql = "INSERT INTO recipes (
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
                )";

        $stmt = $this->pdo->prepare($sql);

        $stmt->execute([
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'instructions' => $data['instructions'],
            'prep_time' => $data['prep_time'] ?? null,
            'cooking_time' => $data['cooking_time'] ?? null,
            'servings' => $data['servings'] ?? null,
            'difficulty' => $data['difficulty'] ?? 'Easy',
            'region' => $data['region'] ?? null,
            'category' => $data['category'] ?? null,
            'dietary_type' => $data['dietary_type'] ?? null,
            'image' => $data['image'] ?? null
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    // ==========================================
    // READ - Retrieve all recipes
    // ==========================================

    public function getAll(): array
    {
        $sql = "SELECT * FROM recipes ORDER BY id DESC";

        $stmt = $this->pdo->query($sql);

        return $stmt->fetchAll();
    }

    // ==========================================
    // READ - Retrieve a single recipe by ID
    // ==========================================

    public function getById(int $id): ?array
    {
        $sql = "SELECT * FROM recipes WHERE id = :id";

        $stmt = $this->pdo->prepare($sql);

        $stmt->execute([
            'id' => $id
        ]);

        $recipe = $stmt->fetch();

        return $recipe ?: null;
    }

    // ==========================================
    // UPDATE - Modify an existing recipe
    // ==========================================

    public function update(int $id, array $data): bool
    {
        // Check whether the recipe exists
        $existingRecipe = $this->getById($id);

        if ($existingRecipe === null) {
            return false;
        }

        // Merge existing data with new values
        $data = array_replace($existingRecipe, $data);

        // Validate merged recipe data
        $errors = RecipeValidator::validate($data);

        if (!empty($errors)) {
            throw new InvalidArgumentException(
                implode(' ', $errors)
            );
        }

        $sql = "UPDATE recipes SET
                    title = :title,
                    description = :description,
                    instructions = :instructions,
                    prep_time = :prep_time,
                    cooking_time = :cooking_time,
                    servings = :servings,
                    difficulty = :difficulty,
                    region = :region,
                    category = :category,
                    dietary_type = :dietary_type,
                    image = :image,
                    updated_at = NOW()
                WHERE id = :id";

        $stmt = $this->pdo->prepare($sql);

        return $stmt->execute([
            'id' => $id,
            'title' => $data['title'],
            'description' => $data['description'],
            'instructions' => $data['instructions'],
            'prep_time' => $data['prep_time'],
            'cooking_time' => $data['cooking_time'],
            'servings' => $data['servings'],
            'difficulty' => $data['difficulty'],
            'region' => $data['region'],
            'category' => $data['category'],
            'dietary_type' => $data['dietary_type'],
            'image' => $data['image']
        ]);
    }

    // ==========================================
    // DELETE - Remove an existing recipe
    // ==========================================

    public function delete(int $id): bool
    {
        $sql = "DELETE FROM recipes WHERE id = :id";

        $stmt = $this->pdo->prepare($sql);

        $stmt->execute([
            'id' => $id
        ]);

        return $stmt->rowCount() > 0;
    }
}