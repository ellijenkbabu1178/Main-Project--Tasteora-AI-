<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

require_once __DIR__ .
    '/../validators/RecipeSubmissionValidator.php';

class SubmissionStatistics
{
    private PDO $pdo;

    private const MAX_LIMIT = 100;

    public function __construct()
    {
        $this->pdo = getDatabaseConnection();
    }

    // VALIDATE POSITIVE INTEGER

    private function validateInteger(
        mixed $value,
        int $maximum,
        string $label
    ): int {

        if (
            !is_int($value) &&
            !is_string($value)
        ) {
            throw new InvalidArgumentException(
                "$label must be a positive integer."
            );
        }

        if (
            !preg_match(
                '/^[1-9][0-9]*$/D',
                (string) $value
            )
        ) {
            throw new InvalidArgumentException(
                "$label must be a positive integer."
            );
        }

        $result = filter_var(
            $value,
            FILTER_VALIDATE_INT,
            [
                'options' => [
                    'min_range' => 1,
                    'max_range' => $maximum
                ]
            ]
        );

        if ($result === false) {

            throw new InvalidArgumentException(
                "$label must be between 1 and $maximum."
            );
        }

        return $result;
    }

    // CALCULATE PERCENTAGE

    private function percentage(
        int $value,
        int $total
    ): float {

        if ($total === 0) {
            return 0.0;
        }

        return round(
            ($value / $total) * 100,
            2
        );
    }

    // FORMAT STATUS STATISTICS

    private function formatStatistics(
        array $row
    ): array {

        $total = (int) $row['total_submissions'];

        $pending = (int) $row['pending'];

        $approved = (int) $row['approved'];

        $rejected = (int) $row['rejected'];

        $reviewed = $approved + $rejected;

        return [
            'total_submissions' => $total,

            'pending' => $pending,

            'approved' => $approved,

            'rejected' => $rejected,

            'reviewed' => $reviewed,

            'published' =>
                (int) $row['published'],

            'approval_rate' =>
                $this->percentage(
                    $approved,
                    $reviewed
                ),

            'rejection_rate' =>
                $this->percentage(
                    $rejected,
                    $reviewed
                ),

            'pending_rate' =>
                $this->percentage(
                    $pending,
                    $total
                ),

            'review_completion_rate' =>
                $this->percentage(
                    $reviewed,
                    $total
                )
        ];
    }

    // REUSABLE AGGREGATE SQL

    private function aggregateColumns(): string
    {
        return "
            COUNT(*) AS total_submissions,

            COALESCE(SUM(
                status = 'Pending'
            ), 0) AS pending,

            COALESCE(SUM(
                status = 'Approved'
            ), 0) AS approved,

            COALESCE(SUM(
                status = 'Rejected'
            ), 0) AS rejected,

            COALESCE(SUM(
                status = 'Approved'
                AND published_recipe_id IS NOT NULL
            ), 0) AS published
        ";
    }

    // GLOBAL SUBMISSION STATISTICS

    public function getGlobalStatistics(): array
    {
        $columns = $this->aggregateColumns();

        $stmt = $this->pdo->query(
            "SELECT $columns,
                    COUNT(DISTINCT user_id)
                        AS total_contributors
             FROM recipe_submissions"
        );

        $row = $stmt->fetch();

        $result = $this->formatStatistics(
            $row
        );

        $result['total_contributors'] =
            (int) $row['total_contributors'];

        return $result;
    }

    // INDIVIDUAL CONTRIBUTOR STATISTICS

    public function getContributorStatistics(
        mixed $userId
    ): array {

        $error = RecipeSubmissionValidator
            ::validateUserId($userId);

        if ($error !== null) {

            throw new InvalidArgumentException(
                $error
            );
        }

        $columns = $this->aggregateColumns();

        $stmt = $this->pdo->prepare(
            "SELECT $columns
             FROM recipe_submissions
             WHERE user_id = :user_id"
        );

        $stmt->execute([
            'user_id' => (int) $userId
        ]);

        $result = $this->formatStatistics(
            $stmt->fetch()
        );

        $result['user_id'] = (int) $userId;

        return $result;
    }

    // MODERATION TIME STATISTICS

    public function getModerationTime(): array
    {
        $stmt = $this->pdo->query(
            "SELECT
                COUNT(*) AS reviewed_records,

                AVG(
                    TIMESTAMPDIFF(
                        SECOND,
                        submitted_at,
                        reviewed_at
                    )
                ) AS average_seconds,

                MIN(
                    TIMESTAMPDIFF(
                        SECOND,
                        submitted_at,
                        reviewed_at
                    )
                ) AS fastest_seconds,

                MAX(
                    TIMESTAMPDIFF(
                        SECOND,
                        submitted_at,
                        reviewed_at
                    )
                ) AS slowest_seconds

             FROM recipe_submissions

             WHERE status IN (
                 'Approved',
                 'Rejected'
             )

             AND reviewed_at IS NOT NULL

             AND reviewed_at >= submitted_at"
        );

        $row = $stmt->fetch();

        return [
            'reviewed_records' =>
                (int) $row['reviewed_records'],

            'average_minutes' =>
                $row['average_seconds'] === null
                    ? null
                    : round(
                        (float) $row['average_seconds']
                        / 60,
                        2
                    ),

            'average_hours' =>
                $row['average_seconds'] === null
                    ? null
                    : round(
                        (float) $row['average_seconds']
                        / 3600,
                        2
                    ),

            'fastest_minutes' =>
                $row['fastest_seconds'] === null
                    ? null
                    : round(
                        (float) $row['fastest_seconds']
                        / 60,
                        2
                    ),

            'slowest_minutes' =>
                $row['slowest_seconds'] === null
                    ? null
                    : round(
                        (float) $row['slowest_seconds']
                        / 60,
                        2
                    )
        ];
    }

    // TOP RECIPE CONTRIBUTORS

    public function getTopContributors(
        mixed $limit = 10,
        mixed $minimumSubmissions = 1
    ): array {

        $limit = $this->validateInteger(
            $limit,
            self::MAX_LIMIT,
            'Limit'
        );

        $minimumSubmissions =
            $this->validateInteger(
                $minimumSubmissions,
                2147483647,
                'Minimum submissions'
            );

        $columns = $this->aggregateColumns();

        $stmt = $this->pdo->prepare(
            "SELECT
                u.id AS user_id,
                u.name AS contributor_name,
                $columns

             FROM recipe_submissions s

             JOIN users u
                 ON u.id = s.user_id

             GROUP BY u.id, u.name

             HAVING COUNT(*) >= :minimum

             ORDER BY approved DESC,
                      total_submissions DESC,
                      u.id ASC

             LIMIT :limit"
        );

        $stmt->bindValue(
            ':minimum',
            $minimumSubmissions,
            PDO::PARAM_INT
        );

        $stmt->bindValue(
            ':limit',
            $limit,
            PDO::PARAM_INT
        );

        $stmt->execute();

        $results = [];

        foreach ($stmt->fetchAll() as $row) {

            $results[] = array_merge(
                [
                    'user_id' =>
                        (int) $row['user_id'],

                    'contributor_name' =>
                        $row['contributor_name']
                ],

                $this->formatStatistics($row)
            );
        }

        return $results;
    }

    // GROUPED STATISTICS

    private function getGroupedStatistics(
        string $column,
        mixed $limit
    ): array {

        $allowedColumns = [
            'region',
            'category',
            'dietary_type',
            'difficulty'
        ];

        if (
            !in_array(
                $column,
                $allowedColumns,
                true
            )
        ) {
            throw new InvalidArgumentException(
                'Invalid grouping column.'
            );
        }

        $limit = $this->validateInteger(
            $limit,
            self::MAX_LIMIT,
            'Limit'
        );

        $columns = $this->aggregateColumns();

        $groupExpression =
            "COALESCE(
                NULLIF(TRIM($column), ''),
                'Unspecified'
            )";

        $stmt = $this->pdo->prepare(
            "SELECT
                $groupExpression AS group_name,
                $columns

             FROM recipe_submissions

             GROUP BY $groupExpression

             ORDER BY total_submissions DESC,
                      group_name ASC

             LIMIT :limit"
        );

        $stmt->bindValue(
            ':limit',
            $limit,
            PDO::PARAM_INT
        );

        $stmt->execute();

        $results = [];

        foreach ($stmt->fetchAll() as $row) {

            $results[] = array_merge(
                [
                    $column => $row['group_name']
                ],

                $this->formatStatistics($row)
            );
        }

        return $results;
    }

    // REGIONAL CONTRIBUTIONS

    public function getRegionalStatistics(
        mixed $limit = 20
    ): array {

        return $this->getGroupedStatistics(
            'region',
            $limit
        );
    }

    // CATEGORY STATISTICS

    public function getCategoryStatistics(
        mixed $limit = 20
    ): array {

        return $this->getGroupedStatistics(
            'category',
            $limit
        );
    }

    // DIETARY STATISTICS

    public function getDietaryStatistics(
        mixed $limit = 20
    ): array {

        return $this->getGroupedStatistics(
            'dietary_type',
            $limit
        );
    }

    // DIFFICULTY STATISTICS

    public function getDifficultyStatistics(
        mixed $limit = 20
    ): array {

        return $this->getGroupedStatistics(
            'difficulty',
            $limit
        );
    }

    // MONTHLY SUBMISSION TRENDS

    public function getMonthlyTrends(
        mixed $months = 6
    ): array {

        $months = $this->validateInteger(
            $months,
            24,
            'Months'
        );

        $databaseDate = $this->pdo
            ->query("SELECT CURRENT_DATE()")
            ->fetchColumn();

        $currentMonth =
            new DateTimeImmutable(
                substr($databaseDate, 0, 7) . '-01'
            );

        $start = $currentMonth->modify(
            '-' . ($months - 1) . ' months'
        );

        $end = $currentMonth->modify(
            '+1 month'
        );

        $columns = $this->aggregateColumns();

        $stmt = $this->pdo->prepare(
            "SELECT
                DATE_FORMAT(
                    submitted_at,
                    '%Y-%m'
                ) AS month,

                $columns

             FROM recipe_submissions

             WHERE submitted_at >= :start_date

             AND submitted_at < :end_date

             GROUP BY DATE_FORMAT(
                 submitted_at,
                 '%Y-%m'
             )

             ORDER BY month ASC"
        );

        $stmt->execute([
            'start_date' =>
                $start->format('Y-m-d'),

            'end_date' =>
                $end->format('Y-m-d')
        ]);

        $records = [];

        foreach ($stmt->fetchAll() as $row) {

            $records[$row['month']] =
                $this->formatStatistics($row);
        }

        $results = [];

        for ($i = 0; $i < $months; $i++) {

            $date = $start->modify(
                "+$i months"
            );

            $month = $date->format('Y-m');

            $statistics = $records[$month]
                ?? $this->formatStatistics([
                    'total_submissions' => 0,
                    'pending' => 0,
                    'approved' => 0,
                    'rejected' => 0,
                    'published' => 0
                ]);

            $results[] = array_merge(
                [
                    'month' => $month,

                    'label' =>
                        $date->format('M Y')
                ],

                $statistics
            );
        }

        return $results;
    }

    // REVIEWER PERFORMANCE

    public function getReviewerStatistics(
        mixed $limit = 10
    ): array {

        $limit = $this->validateInteger(
            $limit,
            self::MAX_LIMIT,
            'Limit'
        );

        $stmt = $this->pdo->prepare(
            "SELECT
                u.id AS reviewer_id,

                u.name AS reviewer_name,

                COUNT(*) AS total_reviewed,

                SUM(
                    s.status = 'Approved'
                ) AS approved,

                SUM(
                    s.status = 'Rejected'
                ) AS rejected,

                AVG(
                    CASE
                        WHEN s.reviewed_at >= s.submitted_at

                        THEN TIMESTAMPDIFF(
                            SECOND,
                            s.submitted_at,
                            s.reviewed_at
                        )

                        ELSE NULL
                    END
                ) AS average_seconds

             FROM recipe_submissions s

             JOIN users u
                 ON u.id = s.reviewed_by

             WHERE s.status IN (
                 'Approved',
                 'Rejected'
             )

             AND s.reviewed_at IS NOT NULL

             GROUP BY u.id, u.name

             ORDER BY total_reviewed DESC,
                      u.id ASC

             LIMIT :limit"
        );

        $stmt->bindValue(
            ':limit',
            $limit,
            PDO::PARAM_INT
        );

        $stmt->execute();

        $results = [];

        foreach ($stmt->fetchAll() as $row) {

            $total = (int) $row['total_reviewed'];

            $approved = (int) $row['approved'];

            $results[] = [
                'reviewer_id' =>
                    (int) $row['reviewer_id'],

                'reviewer_name' =>
                    $row['reviewer_name'],

                'total_reviewed' => $total,

                'approved' => $approved,

                'rejected' =>
                    (int) $row['rejected'],

                'approval_rate' =>
                    $this->percentage(
                        $approved,
                        $total
                    ),

                'average_moderation_minutes' =>
                    $row['average_seconds'] === null
                        ? null
                        : round(
                            (float) $row['average_seconds']
                            / 60,
                            2
                        )
            ];
        }

        return $results;
    }

    // PENDING QUEUE STATISTICS

    public function getPendingQueueStatistics(): array
    {
        $stmt = $this->pdo->query(
            "SELECT
                COUNT(*) AS total_pending,

                MIN(submitted_at)
                    AS oldest_submission,

                COALESCE(SUM(
                    submitted_at <=
                    NOW() - INTERVAL 24 HOUR
                ), 0) AS waiting_over_24_hours,

                COALESCE(SUM(
                    submitted_at <=
                    NOW() - INTERVAL 7 DAY
                ), 0) AS waiting_over_7_days

             FROM recipe_submissions

             WHERE status = 'Pending'"
        );

        $row = $stmt->fetch();

        return [
            'total_pending' =>
                (int) $row['total_pending'],

            'oldest_submission' =>
                $row['oldest_submission'],

            'waiting_over_24_hours' =>
                (int) $row['waiting_over_24_hours'],

            'waiting_over_7_days' =>
                (int) $row['waiting_over_7_days']
        ];
    }

    // COMPLETE ANALYTICS DASHBOARD

    public function getDashboardAnalytics(
        mixed $months = 6
    ): array {

        $months = $this->validateInteger(
            $months,
            24,
            'Months'
        );

        return [
            'overview' =>
                $this->getGlobalStatistics(),

            'moderation_time' =>
                $this->getModerationTime(),

            'pending_queue' =>
                $this->getPendingQueueStatistics(),

            'top_contributors' =>
                $this->getTopContributors(10),

            'regional_statistics' =>
                $this->getRegionalStatistics(),

            'category_statistics' =>
                $this->getCategoryStatistics(),

            'dietary_statistics' =>
                $this->getDietaryStatistics(),

            'difficulty_statistics' =>
                $this->getDifficultyStatistics(),

            'monthly_trends' =>
                $this->getMonthlyTrends($months),

            'reviewer_statistics' =>
                $this->getReviewerStatistics()
        ];
    }
}
