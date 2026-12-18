<?php

require_once __DIR__ . '/../config/database.php';

require_once __DIR__ .
    '/../validators/FavouriteValidator.php';

// ==========================================
// TASTEORA AI FAVOURITE MODEL
// ==========================================

class Favourite
{
    private PDO $pdo;

    // ======================================
    // DATABASE CONNECTION
    // ======================================

    public function __construct()
    {
        $this->pdo = getDatabaseConnection();
    }

    // ======================================
    // CREATE FAVOURITE
    // ======================================

    public function create(array $data): int
    {
        $errors = FavouriteValidator::validate($data);

        if (!empty($errors)) {
            throw new InvalidArgumentException(
                implode(' ', $errors)
            );
        }

        $userId = (int) $data['user_id'];
        $recipeId = (int) $data['recipe_id'];

        if (!$this->userExists($userId)) {
            throw new InvalidArgumentException(
                'User does not exist.'
            );
        }

        if (!$this->recipeExists($recipeId)) {
            throw new InvalidArgumentException(
                'Recipe does not exist.'
            );
        }

        if ($this->exists($userId, $recipeId)) {
            throw new InvalidArgumentException(
                'Recipe is already in favourites.'
            );
        }

        $sql = "
            INSERT INTO favourites (
                user_id,
                recipe_id
            )
            VALUES (
                :user_id,
                :recipe_id
            )
        ";

        try {

            $statement = $this->pdo->prepare($sql);

            $statement->execute([
                'user_id' => $userId,
                'recipe_id' => $recipeId
            ]);

            return (int) $this->pdo->lastInsertId();

        } catch (PDOException $e) {

            $errorCode = (int)
                ($e->errorInfo[1] ?? 0);

            if ($errorCode === 1062) {
                throw new InvalidArgumentException(
                    'Recipe is already in favourites.',
                    0,
                    $e
                );
            }

            if ($errorCode === 1452) {
                throw new InvalidArgumentException(
                    'User or recipe no longer exists.',
                    0,
                    $e
                );
            }

            throw $e;
        }
    }

    // ======================================
    // CHECK WHETHER USER EXISTS
    // ======================================

    public function userExists(
        mixed $userId
    ): bool {

        $error = FavouriteValidator::validateUserId(
            $userId
        );

        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        $sql = "
            SELECT 1
            FROM users
            WHERE id = :user_id
            LIMIT 1
        ";

        $statement = $this->pdo->prepare($sql);

        $statement->execute([
            'user_id' => (int) $userId
        ]);

        return $statement->fetchColumn() !== false;
    }

    // ======================================
    // CHECK WHETHER RECIPE EXISTS
    // ======================================

    public function recipeExists(
        mixed $recipeId
    ): bool {

        $error = FavouriteValidator::validateRecipeId(
            $recipeId
        );

        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        $sql = "
            SELECT 1
            FROM recipes
            WHERE id = :recipe_id
            LIMIT 1
        ";

        $statement = $this->pdo->prepare($sql);

        $statement->execute([
            'recipe_id' => (int) $recipeId
        ]);

        return $statement->fetchColumn() !== false;
    }

    // ======================================
    // GET FAVOURITE BY ID
    // ======================================

    public function getById(
        mixed $favouriteId
    ): ?array {

        $error =
            FavouriteValidator::validateFavouriteId(
                $favouriteId
            );

        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        $sql = "
            SELECT
                id,
                user_id,
                recipe_id,
                created_at
            FROM favourites
            WHERE id = :id
            LIMIT 1
        ";

        $statement = $this->pdo->prepare($sql);

        $statement->execute([
            'id' => (int) $favouriteId
        ]);

        $favourite = $statement->fetch();

        return $favourite === false
            ? null
            : $favourite;
    }

    // ======================================
    // GET FAVOURITE BY USER AND RECIPE
    // ======================================

    public function getByUserAndRecipe(
        mixed $userId,
        mixed $recipeId
    ): ?array {

        $errors = FavouriteValidator::validate([
            'user_id' => $userId,
            'recipe_id' => $recipeId
        ]);

        if (!empty($errors)) {
            throw new InvalidArgumentException(
                implode(' ', $errors)
            );
        }

        $sql = "
            SELECT
                id,
                user_id,
                recipe_id,
                created_at
            FROM favourites
            WHERE user_id = :user_id
            AND recipe_id = :recipe_id
            LIMIT 1
        ";

        $statement = $this->pdo->prepare($sql);

        $statement->execute([
            'user_id' => (int) $userId,
            'recipe_id' => (int) $recipeId
        ]);

        $favourite = $statement->fetch();

        return $favourite === false
            ? null
            : $favourite;
    }

    // ======================================
    // CHECK WHETHER FAVOURITE EXISTS
    // ======================================

    public function exists(
        mixed $userId,
        mixed $recipeId
    ): bool {

        return $this->getByUserAndRecipe(
            $userId,
            $recipeId
        ) !== null;
    }

    // ======================================
    // COUNT FAVOURITES BY USER
    // ======================================

    public function countByUser(
        mixed $userId
    ): int {

        $error = FavouriteValidator::validateUserId(
            $userId
        );

        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        $sql = "
            SELECT COUNT(*)
            FROM favourites
            WHERE user_id = :user_id
        ";

        $statement = $this->pdo->prepare($sql);

        $statement->execute([
            'user_id' => (int) $userId
        ]);

        return (int) $statement->fetchColumn();
    }

    // ======================================
    // GET ALL FAVOURITES WITH RECIPE DETAILS
    // ======================================

    public function getByUserId(
        mixed $userId
    ): array {

        $error = FavouriteValidator::validateUserId(
            $userId
        );

        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        $sql = "
            SELECT
                f.id AS favourite_id,
                f.user_id,
                f.recipe_id,
                f.created_at AS saved_at,

                r.title,
                r.description,
                r.prep_time,
                r.cooking_time,

                CASE
                    WHEN r.prep_time IS NULL
                    OR r.cooking_time IS NULL
                    THEN NULL
                    ELSE r.prep_time + r.cooking_time
                END AS total_time,

                r.servings,
                r.difficulty,
                r.region,
                r.category,
                r.dietary_type,
                r.image

            FROM favourites f

            INNER JOIN recipes r
                ON f.recipe_id = r.id

            WHERE f.user_id = :user_id

            ORDER BY
                f.created_at DESC,
                f.id DESC
        ";

        $statement = $this->pdo->prepare($sql);

        $statement->execute([
            'user_id' => (int) $userId
        ]);

        return $statement->fetchAll();
    }

    // ======================================
    // GET ONLY FAVOURITE RECIPE IDs
    // ======================================

    public function getFavouriteRecipeIds(
        mixed $userId
    ): array {

        $error = FavouriteValidator::validateUserId(
            $userId
        );

        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        $sql = "
            SELECT recipe_id
            FROM favourites
            WHERE user_id = :user_id
            ORDER BY created_at DESC, id DESC
        ";

        $statement = $this->pdo->prepare($sql);

        $statement->execute([
            'user_id' => (int) $userId
        ]);

        return array_map(
            'intval',
            $statement->fetchAll(PDO::FETCH_COLUMN)
        );
    }

    // ======================================
    // GET ONE DETAILED FAVOURITE
    // ======================================

    public function getDetailedFavourite(
        mixed $userId,
        mixed $recipeId
    ): ?array {

        $errors = FavouriteValidator::validate([
            'user_id' => $userId,
            'recipe_id' => $recipeId
        ]);

        if (!empty($errors)) {
            throw new InvalidArgumentException(
                implode(' ', $errors)
            );
        }

        $sql = "
            SELECT
                f.id AS favourite_id,
                f.user_id,
                f.recipe_id,
                f.created_at AS saved_at,

                r.title,
                r.description,
                r.instructions,
                r.prep_time,
                r.cooking_time,

                CASE
                    WHEN r.prep_time IS NULL
                    OR r.cooking_time IS NULL
                    THEN NULL
                    ELSE r.prep_time + r.cooking_time
                END AS total_time,

                r.servings,
                r.difficulty,
                r.region,
                r.category,
                r.dietary_type,
                r.image

            FROM favourites f

            INNER JOIN recipes r
                ON f.recipe_id = r.id

            WHERE f.user_id = :user_id
            AND f.recipe_id = :recipe_id

            LIMIT 1
        ";

        $statement = $this->pdo->prepare($sql);

        $statement->execute([
            'user_id' => (int) $userId,
            'recipe_id' => (int) $recipeId
        ]);

        $favourite = $statement->fetch();

        return $favourite === false
            ? null
            : $favourite;
    }

    // ======================================
    // DELETE FAVOURITE BY USER AND RECIPE
    // ======================================

    public function delete(
        mixed $userId,
        mixed $recipeId
    ): bool {

        $errors = FavouriteValidator::validate([
            'user_id' => $userId,
            'recipe_id' => $recipeId
        ]);

        if (!empty($errors)) {
            throw new InvalidArgumentException(
                implode(' ', $errors)
            );
        }

        $sql = "
            DELETE FROM favourites
            WHERE user_id = :user_id
            AND recipe_id = :recipe_id
        ";

        $statement = $this->pdo->prepare($sql);

        $statement->execute([
            'user_id' => (int) $userId,
            'recipe_id' => (int) $recipeId
        ]);

        return $statement->rowCount() > 0;
    }

    // ======================================
    // DELETE FAVOURITE BY ID AND OWNER
    // ======================================

    public function deleteById(
        mixed $userId,
        mixed $favouriteId
    ): bool {

        $userError =
            FavouriteValidator::validateUserId(
                $userId
            );

        if ($userError !== null) {
            throw new InvalidArgumentException(
                $userError
            );
        }

        $favouriteError =
            FavouriteValidator::validateFavouriteId(
                $favouriteId
            );

        if ($favouriteError !== null) {
            throw new InvalidArgumentException(
                $favouriteError
            );
        }

        $sql = "
            DELETE FROM favourites
            WHERE id = :id
            AND user_id = :user_id
        ";

        $statement = $this->pdo->prepare($sql);

        $statement->execute([
            'id' => (int) $favouriteId,
            'user_id' => (int) $userId
        ]);

        return $statement->rowCount() > 0;
    }

    // ======================================
    // TOGGLE FAVOURITE
    // ======================================

    public function toggle(
        mixed $userId,
        mixed $recipeId
    ): array {

        // Validate input

        $errors = FavouriteValidator::validate([
            'user_id' => $userId,
            'recipe_id' => $recipeId
        ]);

        if (!empty($errors)) {
            throw new InvalidArgumentException(
                implode(' ', $errors)
            );
        }

        $userId = (int) $userId;
        $recipeId = (int) $recipeId;

        // Prevent nested transactions

        if ($this->pdo->inTransaction()) {
            throw new RuntimeException(
                'Another transaction is already active.'
            );
        }

        // Start transaction

        $this->pdo->beginTransaction();

        try {

            // Lock the user record

            $statement = $this->pdo->prepare("
                SELECT id
                FROM users
                WHERE id = :user_id
                FOR UPDATE
            ");

            $statement->execute([
                'user_id' => $userId
            ]);

            if ($statement->fetchColumn() === false) {
                throw new InvalidArgumentException(
                    'User does not exist.'
                );
            }

            // Verify and lock the recipe record

            $statement = $this->pdo->prepare("
                SELECT id
                FROM recipes
                WHERE id = :recipe_id
                FOR SHARE
            ");

            $statement->execute([
                'recipe_id' => $recipeId
            ]);

            if ($statement->fetchColumn() === false) {
                throw new InvalidArgumentException(
                    'Recipe does not exist.'
                );
            }

            // Check current favourite state

            $statement = $this->pdo->prepare("
                SELECT id
                FROM favourites
                WHERE user_id = :user_id
                AND recipe_id = :recipe_id
                FOR UPDATE
            ");

            $statement->execute([
                'user_id' => $userId,
                'recipe_id' => $recipeId
            ]);

            $existingId = $statement->fetchColumn();

            // Remove existing favourite

            if ($existingId !== false) {

                $deleted = $this->deleteById(
                    $userId,
                    (int) $existingId
                );

                if (!$deleted) {
                    throw new RuntimeException(
                        'Unable to remove favourite.'
                    );
                }

                $result = [
                    'action' => 'removed',
                    'is_favourite' => false,
                    'favourite_id' => null,
                    'recipe_id' => $recipeId,
                    'message' =>
                        'Recipe removed from favourites.'
                ];

            } else {

                // Create new favourite

                $statement = $this->pdo->prepare("
                    INSERT INTO favourites (
                        user_id,
                        recipe_id
                    )
                    VALUES (
                        :user_id,
                        :recipe_id
                    )
                ");

                $statement->execute([
                    'user_id' => $userId,
                    'recipe_id' => $recipeId
                ]);

                $favouriteId =
                    (int) $this->pdo->lastInsertId();

                $result = [
                    'action' => 'added',
                    'is_favourite' => true,
                    'favourite_id' => $favouriteId,
                    'recipe_id' => $recipeId,
                    'message' =>
                        'Recipe added to favourites.'
                ];
            }

            // Retrieve updated favourite count

            $result['total_favourites'] =
                $this->countByUser($userId);

            // Complete transaction

            $this->pdo->commit();

            return $result;

        } catch (Throwable $e) {

            // Undo changes if an error occurs

            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }
}