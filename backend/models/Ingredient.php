<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../validators/IngredientValidator.php';

class Ingredient
{
    private PDO $pdo;

    // Initialise database connection
    public function __construct()
    {
        $this->pdo = getDatabaseConnection();
    }

    // ==========================================
    // CREATE - Add a new ingredient
    // ==========================================

    public function create(array $data): int
    {
        $errors = IngredientValidator::validate($data);

        if (!empty($errors)) {
            throw new InvalidArgumentException(
                implode(' ', $errors)
            );
        }

        $name = trim($data['name']);

        if ($this->getByName($name) !== null) {
            throw new InvalidArgumentException(
                'Ingredient already exists.'
            );
        }

        $sql = "INSERT INTO ingredients (
                    name,
                    malayalam_name,
                    category,
                    description
                ) VALUES (
                    :name,
                    :malayalam_name,
                    :category,
                    :description
                )";

        $stmt = $this->pdo->prepare($sql);

        try {

            $stmt->execute([
                'name' => $name,
                'malayalam_name' => $data['malayalam_name'] ?? null,
                'category' => $data['category'] ?? null,
                'description' => $data['description'] ?? null
            ]);

        } catch (PDOException $e) {

            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw new InvalidArgumentException(
                    'Ingredient already exists.'
                );
            }

            throw $e;
        }

        return (int) $this->pdo->lastInsertId();
    }

    // ==========================================
    // READ - Retrieve all ingredients
    // ==========================================

    public function getAll(): array
    {
        $sql = "SELECT * FROM ingredients
                ORDER BY name ASC";

        $stmt = $this->pdo->query($sql);

        return $stmt->fetchAll();
    }

    // ==========================================
    // READ - Retrieve ingredient by ID
    // ==========================================

    public function getById(int $id): ?array
    {
        $sql = "SELECT * FROM ingredients
                WHERE id = :id";

        $stmt = $this->pdo->prepare($sql);

        $stmt->execute([
            'id' => $id
        ]);

        $ingredient = $stmt->fetch();

        return $ingredient ?: null;
    }

    // ==========================================
    // READ - Retrieve ingredient by name
    // ==========================================

    public function getByName(string $name): ?array
    {
        $sql = "SELECT * FROM ingredients
                WHERE name = :name";

        $stmt = $this->pdo->prepare($sql);

        $stmt->execute([
            'name' => trim($name)
        ]);

        $ingredient = $stmt->fetch();

        return $ingredient ?: null;
    }

    // ==========================================
    // SEARCH - Search ingredients
    // ==========================================

    public function search(string $keyword): array
    {
        $keyword = trim($keyword);

        // Return all ingredients for an empty search
        if ($keyword === '') {
            return $this->getAll();
        }

        // Validate search keyword length
        if (mb_strlen($keyword, 'UTF-8') > 150) {
            throw new InvalidArgumentException(
                'Search keyword cannot exceed 150 characters.'
            );
        }

        // Escape special SQL LIKE characters
        $keyword = strtr($keyword, [
            '!' => '!!',
            '%' => '!%',
            '_' => '!_'
        ]);

        $searchTerm = '%' . $keyword . '%';

        $sql = "SELECT * FROM ingredients
                WHERE name LIKE :name ESCAPE '!'
                OR malayalam_name LIKE :malayalam ESCAPE '!'
                OR category LIKE :category ESCAPE '!'
                ORDER BY name ASC";

        $stmt = $this->pdo->prepare($sql);

        $stmt->execute([
            'name' => $searchTerm,
            'malayalam' => $searchTerm,
            'category' => $searchTerm
        ]);

        return $stmt->fetchAll();
    }

    // ==========================================
    // READ - Retrieve ingredients by category
    // ==========================================

    public function getByCategory(string $category): array
    {
        $sql = "SELECT * FROM ingredients
                WHERE category = :category
                ORDER BY name ASC";

        $stmt = $this->pdo->prepare($sql);

        $stmt->execute([
            'category' => trim($category)
        ]);

        return $stmt->fetchAll();
    }

    // ==========================================
    // READ - Retrieve available categories
    // ==========================================

    public function getCategories(): array
    {
        $sql = "SELECT DISTINCT category
                FROM ingredients
                WHERE category IS NOT NULL
                AND TRIM(category) <> ''
                ORDER BY category ASC";

        $stmt = $this->pdo->query($sql);

        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    // ==========================================
    // UPDATE - Modify an existing ingredient
    // ==========================================

    public function update(int $id, array $data): bool
    {
        $existingIngredient = $this->getById($id);

        if ($existingIngredient === null) {
            return false;
        }

        $data = array_replace($existingIngredient, $data);

        $errors = IngredientValidator::validate($data);

        if (!empty($errors)) {
            throw new InvalidArgumentException(
                implode(' ', $errors)
            );
        }

        $name = trim($data['name']);

        $duplicate = $this->getByName($name);

        if (
            $duplicate !== null &&
            (int) $duplicate['id'] !== $id
        ) {
            throw new InvalidArgumentException(
                'Another ingredient already uses this name.'
            );
        }

        $sql = "UPDATE ingredients SET
                    name = :name,
                    malayalam_name = :malayalam_name,
                    category = :category,
                    description = :description
                WHERE id = :id";

        $stmt = $this->pdo->prepare($sql);

        try {

            return $stmt->execute([
                'id' => $id,
                'name' => $name,
                'malayalam_name' => $data['malayalam_name'],
                'category' => $data['category'],
                'description' => $data['description']
            ]);

        } catch (PDOException $e) {

            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw new InvalidArgumentException(
                    'Another ingredient already uses this name.'
                );
            }

            throw $e;
        }
    }

    // ==========================================
    // COUNT - Check ingredient usage
    // ==========================================

    public function getUsageCount(int $id): int
    {
        $sql = "SELECT COUNT(*)
                FROM recipe_ingredients
                WHERE ingredient_id = :id";

        $stmt = $this->pdo->prepare($sql);

        $stmt->execute([
            'id' => $id
        ]);

        return (int) $stmt->fetchColumn();
    }

    // ==========================================
    // DELETE - Safely remove unused ingredient
    // ==========================================

    public function delete(int $id): bool
    {
        $this->pdo->beginTransaction();

        try {

            $sql = "SELECT id FROM ingredients
                    WHERE id = :id
                    FOR UPDATE";

            $stmt = $this->pdo->prepare($sql);

            $stmt->execute([
                'id' => $id
            ]);

            $ingredient = $stmt->fetch();

            if ($ingredient === false) {

                $this->pdo->rollBack();

                return false;
            }

            $usageCount = $this->getUsageCount($id);

            if ($usageCount > 0) {

                throw new RuntimeException(
                    "Cannot delete ingredient. It is used in "
                    . $usageCount . " recipe(s)."
                );
            }

            $sql = "DELETE FROM ingredients
                    WHERE id = :id";

            $stmt = $this->pdo->prepare($sql);

            $stmt->execute([
                'id' => $id
            ]);

            $deleted = $stmt->rowCount() > 0;

            $this->pdo->commit();

            return $deleted;

        } catch (Throwable $e) {

            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }
}