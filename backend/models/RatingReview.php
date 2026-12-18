<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../validators/RatingReviewValidator.php';

class RatingReview
{
    private PDO $pdo;

    private const MAX_PAGE_SIZE = 100;
    private const MAX_PAGE = 100000;

    // ======================================
    // DATABASE CONNECTION
    // ======================================

    public function __construct()
    {
        $this->pdo = getDatabaseConnection();
    }

    // ======================================
    // CREATE RATING AND REVIEW
    // ======================================

    public function create(array $data): int
    {
        $errors = RatingReviewValidator::validate($data);

        if ($errors !== []) {
            throw new InvalidArgumentException(
                implode(' ', $errors)
            );
        }

        $userId = (int) $data['user_id'];
        $recipeId = (int) $data['recipe_id'];

        $rating = RatingReviewValidator::normaliseRating(
            $data['rating']
        );

        $review = RatingReviewValidator::normaliseReview(
            $data['review'] ?? null
        );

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
                'User has already rated this recipe.'
            );
        }

        try {

            $statement = $this->pdo->prepare("
                INSERT INTO ratings_reviews (
                    user_id,
                    recipe_id,
                    rating,
                    review
                )
                VALUES (
                    :user_id,
                    :recipe_id,
                    :rating,
                    :review
                )
            ");

            $statement->bindValue(
                ':user_id', $userId, PDO::PARAM_INT
            );

            $statement->bindValue(
                ':recipe_id', $recipeId, PDO::PARAM_INT
            );

            $statement->bindValue(
                ':rating', $rating, PDO::PARAM_INT
            );

            $statement->bindValue(
                ':review',
                $review,
                $review === null
                    ? PDO::PARAM_NULL
                    : PDO::PARAM_STR
            );

            $statement->execute();

            return (int) $this->pdo->lastInsertId();

        } catch (PDOException $e) {

            $errorCode = (int) ($e->errorInfo[1] ?? 0);

            if ($errorCode === 1062) {
                throw new InvalidArgumentException(
                    'User has already rated this recipe.',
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

            if ($errorCode === 3819) {
                throw new InvalidArgumentException(
                    'Rating violates a database constraint.',
                    0,
                    $e
                );
            }

            throw $e;
        }
    }

    // ======================================
    // UPDATE RATING AND REVIEW
    // ======================================

    public function update(
        mixed $ratingReviewId,
        mixed $userId,
        array $data
    ): bool {

        $idError = RatingReviewValidator
            ::validateRatingReviewId($ratingReviewId);

        $userError = RatingReviewValidator
            ::validateUserId($userId);

        if ($idError !== null) {
            throw new InvalidArgumentException($idError);
        }

        if ($userError !== null) {
            throw new InvalidArgumentException($userError);
        }

        $errors = RatingReviewValidator::validateUpdate(
            $data
        );

        if ($errors !== []) {
            throw new InvalidArgumentException(
                implode(' ', $errors)
            );
        }

        $ratingReviewId = (int) $ratingReviewId;
        $userId = (int) $userId;

        if ($this->pdo->inTransaction()) {
            throw new RuntimeException(
                'Unexpected active transaction.'
            );
        }

        $this->pdo->beginTransaction();

        try {

            $statement = $this->pdo->prepare("
                SELECT
                    id,
                    user_id,
                    recipe_id,
                    rating,
                    review,
                    created_at,
                    updated_at
                FROM ratings_reviews
                WHERE id = :id
                AND user_id = :user_id
                FOR UPDATE
            ");

            $statement->execute([
                'id' => $ratingReviewId,
                'user_id' => $userId
            ]);

            $record = $statement->fetch();

            if ($record === false) {
                $this->pdo->rollBack();
                return false;
            }

            $record = $this->formatRecord($record);

            $rating = $record['rating'];
            $review = $record['review'];

            if (array_key_exists('rating', $data)) {
                $rating = RatingReviewValidator
                    ::normaliseRating($data['rating']);
            }

            if (array_key_exists('review', $data)) {
                $review = RatingReviewValidator
                    ::normaliseReview($data['review']);
            }

            if (
                $rating === $record['rating'] &&
                $review === $record['review']
            ) {
                $this->pdo->commit();
                return true;
            }

            $statement = $this->pdo->prepare("
                UPDATE ratings_reviews
                SET
                    rating = :rating,
                    review = :review,
                    updated_at = NOW()
                WHERE id = :id
                AND user_id = :user_id
            ");

            $statement->bindValue(
                ':rating', $rating, PDO::PARAM_INT
            );

            $statement->bindValue(
                ':review',
                $review,
                $review === null
                    ? PDO::PARAM_NULL
                    : PDO::PARAM_STR
            );

            $statement->bindValue(
                ':id', $ratingReviewId, PDO::PARAM_INT
            );

            $statement->bindValue(
                ':user_id', $userId, PDO::PARAM_INT
            );

            $statement->execute();

            $this->pdo->commit();

            return true;

        } catch (Throwable $e) {

            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }

    // ======================================
    // UPDATE BY USER AND RECIPE
    // ======================================

    public function updateByUserAndRecipe(
        mixed $userId,
        mixed $recipeId,
        array $data
    ): bool {

        $this->validateUserRecipePair(
            $userId, $recipeId
        );

        $errors = RatingReviewValidator::validateUpdate(
            $data
        );

        if ($errors !== []) {
            throw new InvalidArgumentException(
                implode(' ', $errors)
            );
        }

        $record = $this->getByUserAndRecipe(
            $userId, $recipeId
        );

        if ($record === null) {
            return false;
        }

        return $this->update(
            $record['id'],
            $userId,
            $data
        );
    }

    // ======================================
    // DELETE RATING BY ID
    // NEW - STEP 97
    // ======================================

    public function delete(
        mixed $ratingReviewId,
        mixed $userId
    ): bool {

        $idError = RatingReviewValidator
            ::validateRatingReviewId($ratingReviewId);

        $userError = RatingReviewValidator
            ::validateUserId($userId);

        if ($idError !== null) {
            throw new InvalidArgumentException($idError);
        }

        if ($userError !== null) {
            throw new InvalidArgumentException($userError);
        }

        $statement = $this->pdo->prepare("
            DELETE FROM ratings_reviews
            WHERE id = :id
            AND user_id = :user_id
        ");

        $statement->bindValue(
            ':id',
            (int) $ratingReviewId,
            PDO::PARAM_INT
        );

        $statement->bindValue(
            ':user_id',
            (int) $userId,
            PDO::PARAM_INT
        );

        $statement->execute();

        return $statement->rowCount() > 0;
    }

    // ======================================
    // DELETE BY USER AND RECIPE
    // NEW - STEP 97
    // ======================================

    public function deleteByUserAndRecipe(
        mixed $userId,
        mixed $recipeId
    ): bool {

        $this->validateUserRecipePair(
            $userId, $recipeId
        );

        $statement = $this->pdo->prepare("
            DELETE FROM ratings_reviews
            WHERE user_id = :user_id
            AND recipe_id = :recipe_id
        ");

        $statement->bindValue(
            ':user_id',
            (int) $userId,
            PDO::PARAM_INT
        );

        $statement->bindValue(
            ':recipe_id',
            (int) $recipeId,
            PDO::PARAM_INT
        );

        $statement->execute();

        return $statement->rowCount() > 0;
    }

    // ======================================
    // CHECK USER EXISTENCE
    // ======================================

    public function userExists(mixed $userId): bool
    {
        $error = RatingReviewValidator
            ::validateUserId($userId);

        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        $statement = $this->pdo->prepare("
            SELECT 1
            FROM users
            WHERE id = :user_id
            LIMIT 1
        ");

        $statement->execute([
            'user_id' => (int) $userId
        ]);

        return $statement->fetchColumn() !== false;
    }

    // ======================================
    // CHECK RECIPE EXISTENCE
    // ======================================

    public function recipeExists(mixed $recipeId): bool
    {
        $error = RatingReviewValidator
            ::validateRecipeId($recipeId);

        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        $statement = $this->pdo->prepare("
            SELECT 1
            FROM recipes
            WHERE id = :recipe_id
            LIMIT 1
        ");

        $statement->execute([
            'recipe_id' => (int) $recipeId
        ]);

        return $statement->fetchColumn() !== false;
    }

    // ======================================
    // GET RATING BY ID
    // ======================================

    public function getById(
        mixed $ratingReviewId
    ): ?array {

        $error = RatingReviewValidator
            ::validateRatingReviewId($ratingReviewId);

        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        $statement = $this->pdo->prepare("
            SELECT
                id,
                user_id,
                recipe_id,
                rating,
                review,
                created_at,
                updated_at
            FROM ratings_reviews
            WHERE id = :id
            LIMIT 1
        ");

        $statement->execute([
            'id' => (int) $ratingReviewId
        ]);

        $record = $statement->fetch();

        return $record === false
            ? null
            : $this->formatRecord($record);
    }

    // ======================================
    // GET RATING BY USER AND RECIPE
    // ======================================

    public function getByUserAndRecipe(
        mixed $userId,
        mixed $recipeId
    ): ?array {

        $this->validateUserRecipePair(
            $userId, $recipeId
        );

        $statement = $this->pdo->prepare("
            SELECT
                id,
                user_id,
                recipe_id,
                rating,
                review,
                created_at,
                updated_at
            FROM ratings_reviews
            WHERE user_id = :user_id
            AND recipe_id = :recipe_id
            LIMIT 1
        ");

        $statement->execute([
            'user_id' => (int) $userId,
            'recipe_id' => (int) $recipeId
        ]);

        $record = $statement->fetch();

        return $record === false
            ? null
            : $this->formatRecord($record);
    }

    // ======================================
    // CHECK RATING EXISTENCE
    // ======================================

    public function exists(
        mixed $userId,
        mixed $recipeId
    ): bool {

        return $this->getByUserAndRecipe(
            $userId, $recipeId
        ) !== null;
    }

    // ======================================
    // GET PUBLIC RATINGS BY RECIPE
    // ======================================

    public function getByRecipeId(
        mixed $recipeId,
        mixed $page = 1,
        mixed $limit = 10,
        mixed $sort = 'newest',
        mixed $ratingFilter = null,
        mixed $writtenOnly = false
    ): array {

        $error = RatingReviewValidator
            ::validateRecipeId($recipeId);

        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        $pagination = $this->validatePagination(
            $page, $limit
        );

        $orderBy = $this->validateSort($sort);

        if (!is_bool($writtenOnly)) {
            throw new InvalidArgumentException(
                'Written review filter must be boolean.'
            );
        }

        $conditions = [
            'rr.recipe_id = :recipe_id'
        ];

        $parameters = [
            'recipe_id' => (int) $recipeId
        ];

        if ($ratingFilter !== null) {

            $rating = RatingReviewValidator
                ::normaliseRating($ratingFilter);

            $conditions[] = 'rr.rating = :rating';
            $parameters['rating'] = $rating;
        }

        if ($writtenOnly) {
            $conditions[] =
                "rr.review IS NOT NULL
                 AND TRIM(rr.review) <> ''";
        }

        $where = implode(' AND ', $conditions);

        $countStatement = $this->pdo->prepare("
            SELECT COUNT(*)
            FROM ratings_reviews rr
            INNER JOIN users u
                ON rr.user_id = u.id
            WHERE $where
        ");

        $countStatement->execute($parameters);

        $total = (int) $countStatement->fetchColumn();

        $statement = $this->pdo->prepare("
            SELECT
                rr.id,
                rr.recipe_id,
                u.name AS reviewer_name,
                rr.rating,
                rr.review,
                rr.created_at,
                rr.updated_at
            FROM ratings_reviews rr
            INNER JOIN users u
                ON rr.user_id = u.id
            WHERE $where
            ORDER BY $orderBy
            LIMIT :limit
            OFFSET :offset
        ");

        foreach ($parameters as $key => $value) {
            $statement->bindValue(
                ':' . $key,
                $value,
                PDO::PARAM_INT
            );
        }

        $statement->bindValue(
            ':limit',
            $pagination['limit'],
            PDO::PARAM_INT
        );

        $statement->bindValue(
            ':offset',
            $pagination['offset'],
            PDO::PARAM_INT
        );

        $statement->execute();

        $records = array_map(
            fn(array $record): array =>
                $this->formatPublicRecord($record),
            $statement->fetchAll()
        );

        return $this->buildPaginatedResult(
            $records, $total, $pagination
        );
    }

    // ======================================
    // GET PERSONAL RATING HISTORY
    // ======================================

    public function getByUserId(
        mixed $userId,
        mixed $page = 1,
        mixed $limit = 10,
        mixed $sort = 'newest'
    ): array {

        $error = RatingReviewValidator
            ::validateUserId($userId);

        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        $pagination = $this->validatePagination(
            $page, $limit
        );

        $orderBy = $this->validateSort($sort);

        $total = $this->countByUser($userId);

        $statement = $this->pdo->prepare("
            SELECT
                rr.id,
                rr.user_id,
                rr.recipe_id,
                r.title AS recipe_title,
                r.image AS recipe_image,
                r.category,
                r.dietary_type,
                rr.rating,
                rr.review,
                rr.created_at,
                rr.updated_at
            FROM ratings_reviews rr
            INNER JOIN recipes r
                ON rr.recipe_id = r.id
            WHERE rr.user_id = :user_id
            ORDER BY $orderBy
            LIMIT :limit
            OFFSET :offset
        ");

        $statement->bindValue(
            ':user_id',
            (int) $userId,
            PDO::PARAM_INT
        );

        $statement->bindValue(
            ':limit',
            $pagination['limit'],
            PDO::PARAM_INT
        );

        $statement->bindValue(
            ':offset',
            $pagination['offset'],
            PDO::PARAM_INT
        );

        $statement->execute();

        $records = array_map(
            fn(array $record): array =>
                $this->formatUserRecord($record),
            $statement->fetchAll()
        );

        return $this->buildPaginatedResult(
            $records, $total, $pagination
        );
    }

    // ======================================
    // GET RECENT WRITTEN REVIEWS
    // ======================================

    public function getRecentReviews(
        mixed $limit = 10
    ): array {

        $pagination = $this->validatePagination(
            1, $limit
        );

        $statement = $this->pdo->prepare("
            SELECT
                rr.id,
                rr.recipe_id,
                r.title AS recipe_title,
                r.image AS recipe_image,
                u.name AS reviewer_name,
                rr.rating,
                rr.review,
                rr.created_at,
                rr.updated_at
            FROM ratings_reviews rr
            INNER JOIN users u
                ON rr.user_id = u.id
            INNER JOIN recipes r
                ON rr.recipe_id = r.id
            WHERE rr.review IS NOT NULL
            AND TRIM(rr.review) <> ''
            ORDER BY
                rr.created_at DESC,
                rr.id DESC
            LIMIT :limit
        ");

        $statement->bindValue(
            ':limit',
            $pagination['limit'],
            PDO::PARAM_INT
        );

        $statement->execute();

        $records = [];

        foreach ($statement->fetchAll() as $record) {

            $formatted = $this->formatPublicRecord(
                $record
            );

            $formatted['recipe_title'] =
                $record['recipe_title'];

            $formatted['recipe_image'] =
                $record['recipe_image'];

            $records[] = $formatted;
        }

        return $records;
    }

    // ======================================
    // COUNT WRITTEN REVIEWS
    // ======================================

    public function getWrittenReviewCount(
        mixed $recipeId
    ): int {

        $error = RatingReviewValidator
            ::validateRecipeId($recipeId);

        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        $statement = $this->pdo->prepare("
            SELECT COUNT(*)
            FROM ratings_reviews
            WHERE recipe_id = :recipe_id
            AND review IS NOT NULL
            AND TRIM(review) <> ''
        ");

        $statement->execute([
            'recipe_id' => (int) $recipeId
        ]);

        return (int) $statement->fetchColumn();
    }

    // ======================================
    // COUNT RATINGS BY USER
    // ======================================

    public function countByUser(mixed $userId): int
    {
        $error = RatingReviewValidator
            ::validateUserId($userId);

        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        $statement = $this->pdo->prepare("
            SELECT COUNT(*)
            FROM ratings_reviews
            WHERE user_id = :user_id
        ");

        $statement->execute([
            'user_id' => (int) $userId
        ]);

        return (int) $statement->fetchColumn();
    }

    // ======================================
    // COUNT RATINGS BY RECIPE
    // ======================================

    public function countByRecipe(
        mixed $recipeId
    ): int {

        $error = RatingReviewValidator
            ::validateRecipeId($recipeId);

        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        $statement = $this->pdo->prepare("
            SELECT COUNT(*)
            FROM ratings_reviews
            WHERE recipe_id = :recipe_id
        ");

        $statement->execute([
            'recipe_id' => (int) $recipeId
        ]);

        return (int) $statement->fetchColumn();
    }

    // ======================================
    // COUNT ALL RATINGS
    // ======================================

    public function countAll(): int
    {
        return (int) $this->pdo->query("
            SELECT COUNT(*)
            FROM ratings_reviews
        ")->fetchColumn();
    }

    // ======================================
    // VALIDATE PAGINATION
    // ======================================

    private function validatePagination(
        mixed $page,
        mixed $limit
    ): array {

        $pageError = RatingReviewValidator
            ::validateRecipeId($page);

        $limitError = RatingReviewValidator
            ::validateRecipeId($limit);

        if (
            $pageError !== null ||
            (int) $page > self::MAX_PAGE
        ) {
            throw new InvalidArgumentException(
                'Page must be between 1 and '
                . self::MAX_PAGE . '.'
            );
        }

        if (
            $limitError !== null ||
            (int) $limit > self::MAX_PAGE_SIZE
        ) {
            throw new InvalidArgumentException(
                'Limit must be between 1 and '
                . self::MAX_PAGE_SIZE . '.'
            );
        }

        $page = (int) $page;
        $limit = (int) $limit;

        return [
            'page' => $page,
            'limit' => $limit,
            'offset' => ($page - 1) * $limit
        ];
    }

    // ======================================
    // VALIDATE SORTING
    // ======================================

    private function validateSort(
        mixed $sort
    ): string {

        if (!is_string($sort)) {
            throw new InvalidArgumentException(
                'Sort must be text.'
            );
        }

        $allowedSorts = [

            'newest' =>
                'rr.created_at DESC, rr.id DESC',

            'oldest' =>
                'rr.created_at ASC, rr.id ASC',

            'highest' =>
                'rr.rating DESC,
                 rr.created_at DESC,
                 rr.id DESC',

            'lowest' =>
                'rr.rating ASC,
                 rr.created_at DESC,
                 rr.id DESC'
        ];

        if (!isset($allowedSorts[$sort])) {
            throw new InvalidArgumentException(
                'Unsupported sorting option.'
            );
        }

        return $allowedSorts[$sort];
    }

    // ======================================
    // BUILD PAGINATION RESPONSE
    // ======================================

    private function buildPaginatedResult(
        array $records,
        int $total,
        array $pagination
    ): array {

        $totalPages = (int) ceil(
            $total / $pagination['limit']
        );

        return [
            'records' => $records,

            'pagination' => [
                'page' => $pagination['page'],
                'limit' => $pagination['limit'],
                'total_records' => $total,
                'total_pages' => $totalPages,

                'has_next' =>
                    $pagination['page'] < $totalPages,

                'has_previous' =>
                    $totalPages > 0 &&
                    $pagination['page'] > 1
            ]
        ];
    }

    // ======================================
    // VALIDATE USER AND RECIPE PAIR
    // ======================================

    private function validateUserRecipePair(
        mixed $userId,
        mixed $recipeId
    ): void {

        $userError = RatingReviewValidator
            ::validateUserId($userId);

        $recipeError = RatingReviewValidator
            ::validateRecipeId($recipeId);

        $errors = [];

        if ($userError !== null) {
            $errors[] = $userError;
        }

        if ($recipeError !== null) {
            $errors[] = $recipeError;
        }

        if ($errors !== []) {
            throw new InvalidArgumentException(
                implode(' ', $errors)
            );
        }
    }

    // ======================================
    // FORMAT INTERNAL RECORD
    // ======================================

    private function formatRecord(
        array $record
    ): array {

        return [
            'id' => (int) $record['id'],
            'user_id' => (int) $record['user_id'],
            'recipe_id' => (int) $record['recipe_id'],
            'rating' => (int) $record['rating'],
            'review' => $record['review'],
            'created_at' => $record['created_at'],
            'updated_at' => $record['updated_at']
        ];
    }

    // ======================================
    // FORMAT PUBLIC RECORD
    // ======================================

    private function formatPublicRecord(
        array $record
    ): array {

        return [
            'id' => (int) $record['id'],
            'recipe_id' => (int) $record['recipe_id'],
            'reviewer_name' => $record['reviewer_name'],
            'rating' => (int) $record['rating'],
            'review' => $record['review'],
            'created_at' => $record['created_at'],
            'updated_at' => $record['updated_at']
        ];
    }

    // ======================================
    // FORMAT PERSONAL RECORD
    // ======================================

    private function formatUserRecord(
        array $record
    ): array {

        $formatted = $this->formatRecord($record);

        $formatted['recipe_title'] =
            $record['recipe_title'];

        $formatted['recipe_image'] =
            $record['recipe_image'];

        $formatted['category'] =
            $record['category'];

        $formatted['dietary_type'] =
            $record['dietary_type'];

        return $formatted;
    }
}