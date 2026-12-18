<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../validators/RecipeIngredientValidator.php';

class RecipeIngredient
{
    private PDO $pdo;

    // Initialise database connection
    public function __construct()
    {
        $this->pdo = getDatabaseConnection();
    }

    // ==========================================
    // CREATE - Connect ingredient to recipe
    // ==========================================

    public function create(array $data): int
    {
        $errors = RecipeIngredientValidator::validate($data);

        if (!empty($errors)) {
            throw new InvalidArgumentException(
                implode(' ', $errors)
            );
        }

        $recipeId = (int) $data['recipe_id'];
        $ingredientId = (int) $data['ingredient_id'];

        if (!$this->recipeExists($recipeId)) {
            throw new InvalidArgumentException(
                'Recipe does not exist.'
            );
        }

        if (!$this->ingredientExists($ingredientId)) {
            throw new InvalidArgumentException(
                'Ingredient does not exist.'
            );
        }

        if (
            $this->getByRecipeAndIngredient(
                $recipeId,
                $ingredientId
            ) !== null
        ) {
            throw new InvalidArgumentException(
                'Ingredient is already linked to this recipe.'
            );
        }

        $sql = "INSERT INTO recipe_ingredients (
                    recipe_id,
                    ingredient_id,
                    quantity,
                    unit
                ) VALUES (
                    :recipe_id,
                    :ingredient_id,
                    :quantity,
                    :unit
                )";

        $stmt = $this->pdo->prepare($sql);

        try {

            $stmt->execute([
                'recipe_id' => $recipeId,
                'ingredient_id' => $ingredientId,
                'quantity' => isset($data['quantity'])
                    ? trim($data['quantity'])
                    : null,
                'unit' => isset($data['unit'])
                    ? trim($data['unit'])
                    : null
            ]);

        } catch (PDOException $e) {

            $errorCode = (int) ($e->errorInfo[1] ?? 0);

            if ($errorCode === 1062) {
                throw new InvalidArgumentException(
                    'Ingredient is already linked to this recipe.'
                );
            }

            if ($errorCode === 1452) {
                throw new InvalidArgumentException(
                    'Recipe or ingredient does not exist.'
                );
            }

            throw $e;
        }

        return (int) $this->pdo->lastInsertId();
    }

    // ==========================================
    // READ - Retrieve all recipe ingredients
    // ==========================================

    public function getAll(): array
    {
        $sql = "SELECT
                    ri.id,
                    ri.recipe_id,
                    r.title AS recipe_name,
                    ri.ingredient_id,
                    i.name AS ingredient_name,
                    i.malayalam_name,
                    ri.quantity,
                    ri.unit
                FROM recipe_ingredients ri
                INNER JOIN recipes r
                    ON ri.recipe_id = r.id
                INNER JOIN ingredients i
                    ON ri.ingredient_id = i.id
                ORDER BY r.title ASC, i.name ASC";

        $stmt = $this->pdo->query($sql);

        return $stmt->fetchAll();
    }

    // ==========================================
    // READ - Retrieve ingredients for a recipe
    // ==========================================

    public function getByRecipeId(int $recipeId): array
    {
        $sql = "SELECT
                    ri.id,
                    ri.recipe_id,
                    ri.ingredient_id,
                    i.name AS ingredient_name,
                    i.malayalam_name,
                    i.category,
                    ri.quantity,
                    ri.unit
                FROM recipe_ingredients ri
                INNER JOIN ingredients i
                    ON ri.ingredient_id = i.id
                WHERE ri.recipe_id = :recipe_id
                ORDER BY i.name ASC";

        $stmt = $this->pdo->prepare($sql);

        $stmt->execute([
            'recipe_id' => $recipeId
        ]);

        return $stmt->fetchAll();
    }

    // ==========================================
    // READ - Retrieve recipes using an ingredient
    // ==========================================

    public function getByIngredientId(
        int $ingredientId
    ): array
    {
        $sql = "SELECT
                    ri.id,
                    ri.recipe_id,
                    ri.ingredient_id,
                    r.title AS recipe_name,
                    r.description,
                    r.difficulty,
                    r.category,
                    r.dietary_type,
                    ri.quantity,
                    ri.unit
                FROM recipe_ingredients ri
                INNER JOIN recipes r
                    ON ri.recipe_id = r.id
                WHERE ri.ingredient_id = :ingredient_id
                ORDER BY r.title ASC";

        $stmt = $this->pdo->prepare($sql);

        $stmt->execute([
            'ingredient_id' => $ingredientId
        ]);

        return $stmt->fetchAll();
    }

    // ==========================================
    // READ - Retrieve a specific relationship
    // ==========================================

    public function getById(int $id): ?array
    {
        $sql = "SELECT *
                FROM recipe_ingredients
                WHERE id = :id";

        $stmt = $this->pdo->prepare($sql);

        $stmt->execute([
            'id' => $id
        ]);

        $result = $stmt->fetch();

        return $result ?: null;
    }

    // ==========================================
    // CHECK - Find an existing relationship
    // ==========================================

    public function getByRecipeAndIngredient(
        int $recipeId,
        int $ingredientId
    ): ?array
    {
        $sql = "SELECT *
                FROM recipe_ingredients
                WHERE recipe_id = :recipe_id
                AND ingredient_id = :ingredient_id";

        $stmt = $this->pdo->prepare($sql);

        $stmt->execute([
            'recipe_id' => $recipeId,
            'ingredient_id' => $ingredientId
        ]);

        $result = $stmt->fetch();

        return $result ?: null;
    }

    // ==========================================
    // UPDATE - Modify quantity and unit
    // ==========================================

    public function update(int $id, array $data): bool
    {
        $existing = $this->getById($id);

        if ($existing === null) {
            return false;
        }

        $allowedFields = [
            'quantity',
            'unit'
        ];

        foreach ($data as $field => $value) {

            if (!in_array($field, $allowedFields, true)) {

                throw new InvalidArgumentException(
                    'Field cannot be updated: ' . $field
                );
            }
        }

        if (empty($data)) {

            throw new InvalidArgumentException(
                'No fields provided for update.'
            );
        }

        $updatedData = array_replace(
            $existing,
            $data
        );

        $errors = RecipeIngredientValidator::validate(
            $updatedData
        );

        if (!empty($errors)) {

            throw new InvalidArgumentException(
                implode(' ', $errors)
            );
        }

        $fields = [];
        $parameters = ['id' => $id];

        foreach ($data as $field => $value) {

            $fields[] = $field . ' = :' . $field;

            $parameters[$field] = $value !== null
                ? trim($value)
                : null;
        }

        $sql = "UPDATE recipe_ingredients SET "
             . implode(', ', $fields)
             . " WHERE id = :id";

        $stmt = $this->pdo->prepare($sql);

        $stmt->execute($parameters);

        return $stmt->rowCount() > 0
            || $this->getById($id) !== null;
    }

    // ==========================================
    // DELETE - Remove a specific relationship
    // ==========================================

    public function delete(int $id): bool
    {
        $sql = "DELETE FROM recipe_ingredients
                WHERE id = :id";

        $stmt = $this->pdo->prepare($sql);

        $stmt->execute([
            'id' => $id
        ]);

        return $stmt->rowCount() > 0;
    }

    // ==========================================
    // DELETE - Remove relationship using both IDs
    // ==========================================

    public function deleteByRecipeAndIngredient(
        int $recipeId,
        int $ingredientId
    ): bool
    {
        $sql = "DELETE FROM recipe_ingredients
                WHERE recipe_id = :recipe_id
                AND ingredient_id = :ingredient_id";

        $stmt = $this->pdo->prepare($sql);

        $stmt->execute([
            'recipe_id' => $recipeId,
            'ingredient_id' => $ingredientId
        ]);

        return $stmt->rowCount() > 0;
    }

    // ==========================================
    // CHECK - Verify recipe exists
    // ==========================================

    private function recipeExists(int $recipeId): bool
    {
        $sql = "SELECT 1
                FROM recipes
                WHERE id = :id";

        $stmt = $this->pdo->prepare($sql);

        $stmt->execute([
            'id' => $recipeId
        ]);

        return $stmt->fetchColumn() !== false;
    }

    // ==========================================
    // CHECK - Verify ingredient exists
    // ==========================================

    private function ingredientExists(
        int $ingredientId
    ): bool
    {
        $sql = "SELECT 1
                FROM ingredients
                WHERE id = :id";

        $stmt = $this->pdo->prepare($sql);

        $stmt->execute([
            'id' => $ingredientId
        ]);

        return $stmt->fetchColumn() !== false;
    }
}