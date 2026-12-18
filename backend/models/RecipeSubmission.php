<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../validators/RecipeSubmissionValidator.php';

class RecipeSubmission
{
    private PDO $pdo;

    private const MAX_PAGE_SIZE = 100;
    private const MAX_PAGE = 100000;

    public function __construct()
    {
        $this->pdo = getDatabaseConnection();
    }

    // ==============================
    // VALIDATION HELPERS
    // ==============================

    private function validateUserId(mixed $userId): int
    {
        $error = RecipeSubmissionValidator::validateUserId(
            $userId
        );

        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        return (int) $userId;
    }

    private function validateSubmissionId(
        mixed $submissionId
    ): int {

        $error =
            RecipeSubmissionValidator::validateSubmissionId(
                $submissionId
            );

        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        return (int) $submissionId;
    }

    private function validateStatus(mixed $status): string
    {
        $error = RecipeSubmissionValidator::validateStatus(
            $status
        );

        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        return $status;
    }

    private function validatePagination(
        mixed $value,
        int $maximum,
        string $label
    ): int {

        if (!is_int($value) && !is_string($value)) {
            throw new InvalidArgumentException(
                "$label must be a positive integer."
            );
        }

        if (
            is_string($value) &&
            !preg_match('/^[1-9][0-9]*$/D', $value)
        ) {
            throw new InvalidArgumentException(
                "Invalid $label."
            );
        }

        $number = filter_var(
            $value,
            FILTER_VALIDATE_INT,
            [
                'options' => [
                    'min_range' => 1,
                    'max_range' => $maximum
                ]
            ]
        );

        if ($number === false) {
            throw new InvalidArgumentException(
                "$label must be between 1 and $maximum."
            );
        }

        return $number;
    }

    private function getSortOrder(mixed $sort): string
    {
        return match ($sort) {
            'newest' =>
                's.submitted_at DESC, s.id DESC',

            'oldest' =>
                's.submitted_at ASC, s.id ASC',

            'title_asc' =>
                's.title ASC, s.id ASC',

            'title_desc' =>
                's.title DESC, s.id DESC',

            default =>
                throw new InvalidArgumentException(
                    'Invalid submission sort option.'
                )
        };
    }

    // ==============================
    // JSON INGREDIENT HANDLING
    // ==============================

    public function encodeIngredients(
        mixed $ingredients
    ): string {

        $error =
            RecipeSubmissionValidator::validateIngredients(
                $ingredients
            );

        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        $json = json_encode(
            $ingredients,
            JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES |
            JSON_THROW_ON_ERROR
        );

        if (strlen($json) > 65535) {
            throw new InvalidArgumentException(
                'Ingredient data exceeds database storage limit.'
            );
        }

        return $json;
    }

    public function decodeIngredients(
        string $ingredients
    ): array {

        try {

            $decoded = json_decode(
                $ingredients,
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

        $error =
            RecipeSubmissionValidator::validateIngredients(
                $decoded
            );

        if ($error !== null) {
            throw new RuntimeException(
                'Stored ingredient structure is invalid: ' .
                $error
            );
        }

        return $decoded;
    }

    // ==============================
    // EXISTENCE CHECKS
    // ==============================

    public function userExists(mixed $userId): bool
    {
        $userId = $this->validateUserId($userId);

        $stmt = $this->pdo->prepare(
            "SELECT 1
             FROM users
             WHERE id = :user_id
             LIMIT 1"
        );

        $stmt->bindValue(
            ':user_id',
            $userId,
            PDO::PARAM_INT
        );

        $stmt->execute();

        return $stmt->fetchColumn() !== false;
    }

    public function submissionExists(
        mixed $submissionId
    ): bool {

        $submissionId =
            $this->validateSubmissionId($submissionId);

        $stmt = $this->pdo->prepare(
            "SELECT 1
             FROM recipe_submissions
             WHERE id = :id
             LIMIT 1"
        );

        $stmt->bindValue(
            ':id',
            $submissionId,
            PDO::PARAM_INT
        );

        $stmt->execute();

        return $stmt->fetchColumn() !== false;
    }

    // ==============================
    // CREATE SUBMISSION
    // ==============================

    public function create(array $data): int
    {
        $data = RecipeSubmissionValidator::normalise(
            $data
        );

        if (!$this->userExists($data['user_id'])) {
            throw new InvalidArgumentException(
                'The specified user does not exist.'
            );
        }

        $ingredients = $this->encodeIngredients(
            $data['ingredients']
        );

        $sql = "
            INSERT INTO recipe_submissions (
                user_id,
                title,
                description,
                ingredients,
                instructions,
                prep_time,
                cooking_time,
                servings,
                difficulty,
                region,
                category,
                dietary_type,
                image,
                status,
                reviewed_by,
                reviewed_at,
                rejection_reason,
                published_recipe_id
            ) VALUES (
                :user_id,
                :title,
                :description,
                :ingredients,
                :instructions,
                :prep_time,
                :cooking_time,
                :servings,
                :difficulty,
                :region,
                :category,
                :dietary_type,
                :image,
                'Pending',
                NULL,
                NULL,
                NULL,
                NULL
            )
        ";

        $stmt = $this->pdo->prepare($sql);

        $parameters = [
            'user_id' => $data['user_id'],
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'ingredients' => $ingredients,
            'instructions' => $data['instructions'],
            'prep_time' => $data['prep_time'] ?? null,
            'cooking_time' => $data['cooking_time'] ?? null,
            'servings' => $data['servings'] ?? null,
            'difficulty' => $data['difficulty'] ?? 'Easy',
            'region' => $data['region'] ?? null,
            'category' => $data['category'] ?? null,
            'dietary_type' => $data['dietary_type'] ?? null,
            'image' => $data['image'] ?? null
        ];

        $this->bindParameters($stmt, $parameters);

        try {

            $stmt->execute();

        } catch (PDOException $e) {

            $mysqlError = (int) (
                $e->errorInfo[1] ?? 0
            );

            if ($mysqlError === 1452) {
                throw new InvalidArgumentException(
                    'The contributor no longer exists.',
                    0,
                    $e
                );
            }

            throw $e;
        }

        return (int) $this->pdo->lastInsertId();
    }

    // ==============================
    // INDIVIDUAL SUBMISSION LOOKUP
    // ==============================

    public function getById(
        mixed $submissionId
    ): ?array {

        $submissionId =
            $this->validateSubmissionId($submissionId);

        $stmt = $this->pdo->prepare(
            "SELECT *
             FROM recipe_submissions
             WHERE id = :id
             LIMIT 1"
        );

        $stmt->bindValue(
            ':id',
            $submissionId,
            PDO::PARAM_INT
        );

        $stmt->execute();

        $record = $stmt->fetch();

        return $record === false
            ? null
            : $this->formatRecord($record);
    }

    public function getByIdAndUser(
        mixed $submissionId,
        mixed $userId
    ): ?array {

        $submissionId =
            $this->validateSubmissionId($submissionId);

        $userId = $this->validateUserId($userId);

        $stmt = $this->pdo->prepare(
            "SELECT *
             FROM recipe_submissions
             WHERE id = :id
             AND user_id = :user_id
             LIMIT 1"
        );

        $this->bindParameters($stmt, [
            'id' => $submissionId,
            'user_id' => $userId
        ]);

        $stmt->execute();

        $record = $stmt->fetch();

        return $record === false
            ? null
            : $this->formatRecord($record);
    }

    // ==============================
    // PAGINATED SUBMISSION RETRIEVAL
    // ==============================

    private function retrieveSubmissions(
        ?int $userId,
        mixed $status,
        mixed $page,
        mixed $limit,
        mixed $sort
    ): array {

        $page = $this->validatePagination(
            $page,
            self::MAX_PAGE,
            'Page'
        );

        $limit = $this->validatePagination(
            $limit,
            self::MAX_PAGE_SIZE,
            'Limit'
        );

        $orderBy = $this->getSortOrder($sort);

        $conditions = [];
        $parameters = [];

        if ($userId !== null) {

            $conditions[] = 's.user_id = :user_id';

            $parameters['user_id'] = $userId;
        }

        if ($status !== null) {

            $conditions[] = 's.status = :status';

            $parameters['status'] =
                $this->validateStatus($status);
        }

        $where = empty($conditions)
            ? ''
            : ' WHERE ' . implode(' AND ', $conditions);

        // Count matching records

        $countStmt = $this->pdo->prepare(
            "SELECT COUNT(*)
             FROM recipe_submissions s
             $where"
        );

        $this->bindParameters(
            $countStmt,
            $parameters
        );

        $countStmt->execute();

        $totalRecords = (int) $countStmt->fetchColumn();

        $totalPages = (int) ceil(
            $totalRecords / $limit
        );

        $offset = ($page - 1) * $limit;

        // Retrieve lightweight submission summaries

        $sql = "
            SELECT
                s.id,
                s.user_id,
                s.title,
                s.description,
                s.prep_time,
                s.cooking_time,
                s.servings,
                s.difficulty,
                s.region,
                s.category,
                s.dietary_type,
                s.image,
                s.status,
                s.reviewed_by,
                s.reviewed_at,
                s.rejection_reason,
                s.published_recipe_id,
                s.submitted_at,
                u.name AS contributor_name
            FROM recipe_submissions s
            INNER JOIN users u
                ON s.user_id = u.id
            $where
            ORDER BY $orderBy
            LIMIT :limit
            OFFSET :offset
        ";

        $stmt = $this->pdo->prepare($sql);

        $this->bindParameters(
            $stmt,
            $parameters
        );

        $stmt->bindValue(
            ':limit',
            $limit,
            PDO::PARAM_INT
        );

        $stmt->bindValue(
            ':offset',
            $offset,
            PDO::PARAM_INT
        );

        $stmt->execute();

        $records = [];

        foreach ($stmt->fetchAll() as $record) {

            $records[] =
                $this->formatSummary($record);
        }

        return [
            'records' => $records,

            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total_records' => $totalRecords,
                'total_pages' => $totalPages,
                'has_next' => $page < $totalPages,
                'has_previous' =>
                    $totalPages > 0 && $page > 1
            ]
        ];
    }

    // Retrieve submissions belonging to a user

    public function getByUserId(
        mixed $userId,
        mixed $page = 1,
        mixed $limit = 10,
        mixed $status = null,
        mixed $sort = 'newest'
    ): array {

        $userId = $this->validateUserId($userId);

        return $this->retrieveSubmissions(
            $userId,
            $status,
            $page,
            $limit,
            $sort
        );
    }

    // Retrieve all submissions

    public function getAll(
        mixed $page = 1,
        mixed $limit = 10,
        mixed $status = null,
        mixed $sort = 'newest'
    ): array {

        return $this->retrieveSubmissions(
            null,
            $status,
            $page,
            $limit,
            $sort
        );
    }

    // Retrieve submissions by status

    public function getByStatus(
        mixed $status,
        mixed $page = 1,
        mixed $limit = 10,
        mixed $sort = 'newest'
    ): array {

        $status = $this->validateStatus($status);

        return $this->getAll(
            $page,
            $limit,
            $status,
            $sort
        );
    }

    // Retrieve the pending moderation queue

    public function getPendingSubmissions(
        mixed $page = 1,
        mixed $limit = 10
    ): array {

        return $this->getByStatus(
            'Pending',
            $page,
            $limit,
            'oldest'
        );
    }

    // Retrieve contributor submission history

    public function getSubmissionHistory(
        mixed $userId,
        mixed $page = 1,
        mixed $limit = 10
    ): array {

        return $this->getByUserId(
            $userId,
            $page,
            $limit,
            null,
            'newest'
        );
    }

    // ==============================
    // DETAILED SUBMISSION
    // ==============================

    public function getDetailedSubmission(
        mixed $submissionId,
        mixed $userId = null
    ): ?array {

        $submissionId =
            $this->validateSubmissionId($submissionId);

        $parameters = [
            'id' => $submissionId
        ];

        $where = 'WHERE s.id = :id';

        if ($userId !== null) {

            $parameters['user_id'] =
                $this->validateUserId($userId);

            $where .= ' AND s.user_id = :user_id';
        }

        $sql = "
            SELECT
                s.*,
                contributor.name AS contributor_name,
                reviewer.name AS reviewer_name,
                r.title AS published_recipe_title
            FROM recipe_submissions s
            INNER JOIN users contributor
                ON s.user_id = contributor.id
            LEFT JOIN users reviewer
                ON s.reviewed_by = reviewer.id
            LEFT JOIN recipes r
                ON s.published_recipe_id = r.id
            $where
            LIMIT 1
        ";

        $stmt = $this->pdo->prepare($sql);

        $this->bindParameters(
            $stmt,
            $parameters
        );

        $stmt->execute();

        $record = $stmt->fetch();

        if ($record === false) {
            return null;
        }

        $result = $this->formatRecord($record);

        $result['contributor_name'] =
            $record['contributor_name'];

        $result['reviewer_name'] =
            $record['reviewer_name'];

        $result['published_recipe_title'] =
            $record['published_recipe_title'];

        $result['total_time'] =
            $this->calculateTotalTime($record);

        $result['ingredient_count'] =
            count($result['ingredients']);

        return $result;
    }

    // ==============================
    // SUBMISSION COUNTS
    // ==============================

    public function countAll(): int
    {
        return (int) $this->pdo
            ->query(
                "SELECT COUNT(*)
                 FROM recipe_submissions"
            )
            ->fetchColumn();
    }

    public function countByUser(mixed $userId): int
    {
        $userId = $this->validateUserId($userId);

        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*)
             FROM recipe_submissions
             WHERE user_id = :user_id"
        );

        $stmt->bindValue(
            ':user_id',
            $userId,
            PDO::PARAM_INT
        );

        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    public function countByStatus(mixed $status): int
    {
        $status = $this->validateStatus($status);

        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*)
             FROM recipe_submissions
             WHERE status = :status"
        );

        $stmt->bindValue(
            ':status',
            $status,
            PDO::PARAM_STR
        );

        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    // Retrieve user dashboard summary

    public function getUserSummary(
        mixed $userId
    ): array {

        $userId = $this->validateUserId($userId);

        $sql = "
            SELECT
                COUNT(*) AS total_submissions,

                COUNT(
                    CASE WHEN status = 'Pending'
                    THEN 1 END
                ) AS pending,

                COUNT(
                    CASE WHEN status = 'Approved'
                    THEN 1 END
                ) AS approved,

                COUNT(
                    CASE WHEN status = 'Rejected'
                    THEN 1 END
                ) AS rejected

            FROM recipe_submissions
            WHERE user_id = :user_id
        ";

        $stmt = $this->pdo->prepare($sql);

        $stmt->bindValue(
            ':user_id',
            $userId,
            PDO::PARAM_INT
        );

        $stmt->execute();

        $record = $stmt->fetch();

        return [
            'user_id' => $userId,

            'total_submissions' =>
                (int) $record['total_submissions'],

            'pending' =>
                (int) $record['pending'],

            'approved' =>
                (int) $record['approved'],

            'rejected' =>
                (int) $record['rejected']
        ];
    }

    // ==============================
    // STATUS CHECK
    // ==============================

    public function isPending(
        mixed $submissionId
    ): bool {

        $submissionId =
            $this->validateSubmissionId($submissionId);

        $stmt = $this->pdo->prepare(
            "SELECT 1
             FROM recipe_submissions
             WHERE id = :id
             AND status = 'Pending'
             LIMIT 1"
        );

        $stmt->bindValue(
            ':id',
            $submissionId,
            PDO::PARAM_INT
        );

        $stmt->execute();

        return $stmt->fetchColumn() !== false;
    }

    // ==============================
    // DATABASE HELPERS
    // ==============================

    // ==============================
    // UPDATE PENDING SUBMISSION
    // ==============================

    public function update(
        mixed $submissionId,
        mixed $userId,
        array $changes
    ): bool {

        $submissionId =
            $this->validateSubmissionId($submissionId);

        $userId = $this->validateUserId($userId);

        $errors =
            RecipeSubmissionValidator::validateUpdate(
                $changes
            );

        if (!empty($errors)) {
            throw new InvalidArgumentException(
                implode(' ', $errors)
            );
        }

        $this->pdo->beginTransaction();

        try {

            // Lock the submission during editing

            $stmt = $this->pdo->prepare(
                "SELECT *
                 FROM recipe_submissions
                 WHERE id = :id
                 AND user_id = :user_id
                 AND status = 'Pending'
                 FOR UPDATE"
            );

            $this->bindParameters($stmt, [
                'id' => $submissionId,
                'user_id' => $userId
            ]);

            $stmt->execute();

            $record = $stmt->fetch();

            if ($record === false) {

                $this->pdo->rollBack();

                return false;
            }

            $existing = $this->formatRecord($record);

            $editableFields = [
                'title',
                'description',
                'ingredients',
                'instructions',
                'prep_time',
                'cooking_time',
                'servings',
                'difficulty',
                'region',
                'category',
                'dietary_type',
                'image'
            ];

            // Merge existing data with requested changes

            $data = [
                'user_id' => $userId
            ];

            foreach ($editableFields as $field) {
                $data[$field] = $existing[$field];
            }

            $data = array_replace(
                $data,
                $changes
            );

            $data =
                RecipeSubmissionValidator::normalise(
                    $data
                );

            $assignments = [];
            $parameters = [];

            foreach ($editableFields as $field) {

                if (!array_key_exists($field, $changes)) {
                    continue;
                }

                $value = $data[$field] ?? null;

                // Skip unchanged values

                if ($value === $existing[$field]) {
                    continue;
                }

                if ($field === 'ingredients') {

                    $value =
                        $this->encodeIngredients($value);
                }

                $assignments[] =
                    "$field = :$field";

                $parameters[$field] = $value;
            }

            // Identical updates are successful

            if (empty($assignments)) {

                $this->pdo->commit();

                return true;
            }

            $parameters['id'] = $submissionId;
            $parameters['user_id'] = $userId;

            $sql = "
                UPDATE recipe_submissions
                SET " . implode(', ', $assignments) . "
                WHERE id = :id
                AND user_id = :user_id
                AND status = 'Pending'
            ";

            $stmt = $this->pdo->prepare($sql);

            $this->bindParameters(
                $stmt,
                $parameters
            );

            $stmt->execute();

            $this->pdo->commit();

            return true;

        } catch (Throwable $e) {

            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }

    // ==============================
    // WITHDRAW PENDING SUBMISSION
    // ==============================

    public function withdraw(
        mixed $submissionId,
        mixed $userId
    ): bool {

        $submissionId =
            $this->validateSubmissionId($submissionId);

        $userId =
            $this->validateUserId($userId);

        $sql = "
            DELETE FROM recipe_submissions
            WHERE id = :id
            AND user_id = :user_id
            AND status = 'Pending'
        ";

        $stmt = $this->pdo->prepare($sql);

        $this->bindParameters($stmt, [
            'id' => $submissionId,
            'user_id' => $userId
        ]);

        $stmt->execute();

        return $stmt->rowCount() === 1;
    }

    private function bindParameters(
        PDOStatement $stmt,
        array $parameters
    ): void {

        foreach ($parameters as $field => $value) {

            $type = match (true) {
                $value === null => PDO::PARAM_NULL,
                is_int($value) => PDO::PARAM_INT,
                default => PDO::PARAM_STR
            };

            $stmt->bindValue(
                ':' . $field,
                $value,
                $type
            );
        }
    }

    private function nullableInt(mixed $value): ?int
    {
        return $value === null
            ? null
            : (int) $value;
    }

    private function calculateTotalTime(
        array $record
    ): ?int {

        if (
            $record['prep_time'] === null ||
            $record['cooking_time'] === null
        ) {
            return null;
        }

        return (int) $record['prep_time'] +
            (int) $record['cooking_time'];
    }

    // Format complete database records

    private function formatRecord(array $record): array
    {
        return [
            'id' => (int) $record['id'],

            'user_id' => (int) $record['user_id'],

            'title' => $record['title'],

            'description' => $record['description'],

            'ingredients' => $this->decodeIngredients(
                $record['ingredients']
            ),

            'instructions' => $record['instructions'],

            'prep_time' => $this->nullableInt(
                $record['prep_time']
            ),

            'cooking_time' => $this->nullableInt(
                $record['cooking_time']
            ),

            'servings' => $this->nullableInt(
                $record['servings']
            ),

            'difficulty' => $record['difficulty'],

            'region' => $record['region'],

            'category' => $record['category'],

            'dietary_type' => $record['dietary_type'],

            'image' => $record['image'],

            'status' => $record['status'],

            'reviewed_by' => $this->nullableInt(
                $record['reviewed_by']
            ),

            'reviewed_at' => $record['reviewed_at'],

            'rejection_reason' =>
                $record['rejection_reason'],

            'published_recipe_id' => $this->nullableInt(
                $record['published_recipe_id']
            ),

            'submitted_at' => $record['submitted_at']
        ];
    }

    // Format lightweight dashboard records

    private function formatSummary(
        array $record
    ): array {

        return [
            'id' => (int) $record['id'],

            'user_id' => (int) $record['user_id'],

            'title' => $record['title'],

            'description' => $record['description'],

            'contributor_name' =>
                $record['contributor_name'],

            'prep_time' => $this->nullableInt(
                $record['prep_time']
            ),

            'cooking_time' => $this->nullableInt(
                $record['cooking_time']
            ),

            'total_time' =>
                $this->calculateTotalTime($record),

            'servings' => $this->nullableInt(
                $record['servings']
            ),

            'difficulty' => $record['difficulty'],

            'region' => $record['region'],

            'category' => $record['category'],

            'dietary_type' => $record['dietary_type'],

            'image' => $record['image'],

            'status' => $record['status'],

            'reviewed_by' => $this->nullableInt(
                $record['reviewed_by']
            ),

            'reviewed_at' => $record['reviewed_at'],

            'rejection_reason' =>
                $record['rejection_reason'],

            'published_recipe_id' => $this->nullableInt(
                $record['published_recipe_id']
            ),

            'submitted_at' => $record['submitted_at']
        ];
    }
}
