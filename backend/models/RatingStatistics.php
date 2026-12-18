<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../validators/RatingReviewValidator.php';

class RatingStatistics
{
    private PDO $pdo;

    private const MAX_LIMIT = 100;

    // ======================================
    // DATABASE CONNECTION
    // ======================================

    public function __construct()
    {
        $this->pdo = getDatabaseConnection();
    }

    // ======================================
    // GET RECIPE STATISTICS
    // ======================================

    public function getRecipeStatistics(
        mixed $recipeId
    ): ?array {

        $error = RatingReviewValidator
            ::validateRecipeId($recipeId);

        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        $aggregate = $this->getAggregateColumns();

        $statement = $this->pdo->prepare("
            SELECT
                r.id AS recipe_id,
                r.title AS recipe_title,
                $aggregate

            FROM recipes r

            LEFT JOIN ratings_reviews rr
                ON r.id = rr.recipe_id

            WHERE r.id = :recipe_id

            GROUP BY r.id, r.title
        ");

        $statement->bindValue(
            ':recipe_id',
            (int) $recipeId,
            PDO::PARAM_INT
        );

        $statement->execute();

        $record = $statement->fetch();

        if ($record === false) {
            return null;
        }

        return array_merge(
            [
                'recipe_id' => (int) $record['recipe_id'],
                'recipe_title' => $record['recipe_title']
            ],
            $this->formatStatistics($record)
        );
    }

    // ======================================
    // GET AVERAGE RATING
    // ======================================

    public function getAverageRating(
        mixed $recipeId
    ): ?float {

        $statistics = $this->getRecipeStatistics(
            $recipeId
        );

        return $statistics['average_rating'] ?? null;
    }

    // ======================================
    // GET RATING DISTRIBUTION
    // ======================================

    public function getRatingDistribution(
        mixed $recipeId
    ): ?array {

        $statistics = $this->getRecipeStatistics(
            $recipeId
        );

        return $statistics['distribution'] ?? null;
    }

    // ======================================
    // GET GLOBAL STATISTICS
    // ======================================

    public function getGlobalStatistics(): array
    {
        $aggregate = $this->getAggregateColumns();

        $record = $this->pdo->query("
            SELECT
                $aggregate,

                COUNT(DISTINCT rr.recipe_id)
                    AS rated_recipes,

                COUNT(DISTINCT rr.user_id)
                    AS active_reviewers,

                (SELECT COUNT(*) FROM recipes)
                    AS total_recipes,

                (SELECT COUNT(*) FROM users)
                    AS total_users

            FROM ratings_reviews rr
        ")->fetch();

        $statistics = $this->formatStatistics(
            $record
        );

        $totalRecipes = (int) $record['total_recipes'];

        $ratedRecipes = (int) $record['rated_recipes'];

        $statistics['total_recipes'] = $totalRecipes;

        $statistics['rated_recipes'] = $ratedRecipes;

        $statistics['unrated_recipes'] =
            $totalRecipes - $ratedRecipes;

        $statistics['total_users'] =
            (int) $record['total_users'];

        $statistics['active_reviewers'] =
            (int) $record['active_reviewers'];

        $statistics['recipe_rating_coverage'] =
            $this->percentage(
                $ratedRecipes,
                $totalRecipes
            );

        return $statistics;
    }

    // ======================================
    // GET HIGHEST-RATED RECIPES
    // ======================================

    public function getHighestRatedRecipes(
        mixed $limit = 10,
        mixed $minimumRatings = 3
    ): array {

        return $this->getRankedRecipes(
            $limit,
            $minimumRatings,
            'highest'
        );
    }

    // ======================================
    // GET MOST-RATED RECIPES
    // ======================================

    public function getMostRatedRecipes(
        mixed $limit = 10,
        mixed $minimumRatings = 1
    ): array {

        return $this->getRankedRecipes(
            $limit,
            $minimumRatings,
            'popular'
        );
    }

    // ======================================
    // GET UNRATED RECIPES
    // ======================================

    public function getUnratedRecipes(
        mixed $limit = 10
    ): array {

        $limit = $this->validateLimit($limit);

        $statement = $this->pdo->prepare("
            SELECT
                r.id AS recipe_id,
                r.title,
                r.description,
                r.category,
                r.region,
                r.difficulty,
                r.dietary_type,
                r.image

            FROM recipes r

            WHERE NOT EXISTS (
                SELECT 1
                FROM ratings_reviews rr
                WHERE rr.recipe_id = r.id
            )

            ORDER BY r.id DESC

            LIMIT :limit
        ");

        $statement->bindValue(
            ':limit',
            $limit,
            PDO::PARAM_INT
        );

        $statement->execute();

        $records = $statement->fetchAll();

        foreach ($records as &$record) {

            $record['recipe_id'] =
                (int) $record['recipe_id'];

            $record['total_ratings'] = 0;

            $record['average_rating'] = null;
        }

        unset($record);

        return $records;
    }

    // ======================================
    // GET RANKED RECIPES
    // ======================================

    private function getRankedRecipes(
        mixed $limit,
        mixed $minimumRatings,
        string $ranking
    ): array {

        $limit = $this->validateLimit($limit);

        $error = RatingReviewValidator
            ::validateRecipeId($minimumRatings);

        if ($error !== null) {
            throw new InvalidArgumentException(
                'Minimum ratings must be a positive integer.'
            );
        }

        $minimumRatings = (int) $minimumRatings;

        $orderBy = match ($ranking) {

            'highest' =>
                'average_rating DESC,
                 total_ratings DESC,
                 r.id ASC',

            'popular' =>
                'total_ratings DESC,
                 average_rating DESC,
                 r.id ASC',

            default =>
                throw new InvalidArgumentException(
                    'Unsupported ranking type.'
                )
        };

        $statement = $this->pdo->prepare("
            SELECT
                r.id AS recipe_id,
                r.title,
                r.description,
                r.category,
                r.region,
                r.difficulty,
                r.dietary_type,
                r.image,

                COUNT(rr.id) AS total_ratings,

                AVG(rr.rating) AS average_rating,

                SUM(
                    CASE
                        WHEN rr.review IS NOT NULL
                        AND TRIM(rr.review) <> ''
                        THEN 1
                        ELSE 0
                    END
                ) AS written_reviews

            FROM recipes r

            INNER JOIN ratings_reviews rr
                ON r.id = rr.recipe_id

            GROUP BY
                r.id,
                r.title,
                r.description,
                r.category,
                r.region,
                r.difficulty,
                r.dietary_type,
                r.image

            HAVING COUNT(rr.id) >= :minimum_ratings

            ORDER BY $orderBy

            LIMIT :limit
        ");

        $statement->bindValue(
            ':minimum_ratings',
            $minimumRatings,
            PDO::PARAM_INT
        );

        $statement->bindValue(
            ':limit',
            $limit,
            PDO::PARAM_INT
        );

        $statement->execute();

        $records = $statement->fetchAll();

        foreach ($records as &$record) {

            $record['recipe_id'] =
                (int) $record['recipe_id'];

            $record['total_ratings'] =
                (int) $record['total_ratings'];

            $record['average_rating'] = round(
                (float) $record['average_rating'],
                2
            );

            $record['written_reviews'] =
                (int) $record['written_reviews'];
        }

        unset($record);

        return $records;
    }

    // ======================================
    // COMMON SQL AGGREGATE COLUMNS
    // ======================================

    private function getAggregateColumns(): string
    {
        return "
            COUNT(rr.id) AS total_ratings,

            AVG(rr.rating) AS average_rating,

            COALESCE(SUM(rr.rating), 0)
                AS total_rating_score,

            MIN(rr.rating) AS lowest_rating,

            MAX(rr.rating) AS highest_rating,

            COALESCE(
                SUM(
                    CASE
                        WHEN rr.review IS NOT NULL
                        AND TRIM(rr.review) <> ''
                        THEN 1
                        ELSE 0
                    END
                ), 0
            ) AS written_reviews,

            COALESCE(
                SUM(CASE WHEN rr.rating = 1
                    THEN 1 ELSE 0 END), 0
            ) AS star_1,

            COALESCE(
                SUM(CASE WHEN rr.rating = 2
                    THEN 1 ELSE 0 END), 0
            ) AS star_2,

            COALESCE(
                SUM(CASE WHEN rr.rating = 3
                    THEN 1 ELSE 0 END), 0
            ) AS star_3,

            COALESCE(
                SUM(CASE WHEN rr.rating = 4
                    THEN 1 ELSE 0 END), 0
            ) AS star_4,

            COALESCE(
                SUM(CASE WHEN rr.rating = 5
                    THEN 1 ELSE 0 END), 0
            ) AS star_5
        ";
    }

    // ======================================
    // FORMAT STATISTICS
    // ======================================

    private function formatStatistics(
        array $record
    ): array {

        $total = (int) $record['total_ratings'];

        $writtenReviews =
            (int) $record['written_reviews'];

        $distribution = [];

        for ($star = 5; $star >= 1; $star--) {

            $count = (int) $record['star_' . $star];

            $distribution[] = [
                'rating' => $star,
                'count' => $count,
                'percentage' => $this->percentage(
                    $count,
                    $total
                )
            ];
        }

        $positive =
            (int) $record['star_4'] +
            (int) $record['star_5'];

        $neutral =
            (int) $record['star_3'];

        $negative =
            (int) $record['star_1'] +
            (int) $record['star_2'];

        return [

            'total_ratings' => $total,

            'average_rating' =>
                $record['average_rating'] === null
                    ? null
                    : round(
                        (float) $record['average_rating'],
                        2
                    ),

            'total_rating_score' =>
                (int) $record['total_rating_score'],

            'lowest_rating' =>
                $record['lowest_rating'] === null
                    ? null
                    : (int) $record['lowest_rating'],

            'highest_rating' =>
                $record['highest_rating'] === null
                    ? null
                    : (int) $record['highest_rating'],

            'written_reviews' => $writtenReviews,

            'ratings_without_reviews' =>
                $total - $writtenReviews,

            'positive_ratings' => $positive,

            'neutral_ratings' => $neutral,

            'negative_ratings' => $negative,

            'positive_percentage' =>
                $this->percentage($positive, $total),

            'neutral_percentage' =>
                $this->percentage($neutral, $total),

            'negative_percentage' =>
                $this->percentage($negative, $total),

            'written_review_percentage' =>
                $this->percentage(
                    $writtenReviews,
                    $total
                ),

            'distribution' => $distribution
        ];
    }

    // ======================================
    // CALCULATE PERCENTAGE
    // ======================================

    private function percentage(
        int $count,
        int $total
    ): float {

        if ($total === 0) {
            return 0.0;
        }

        return round(
            ($count / $total) * 100,
            2
        );
    }

    // ======================================
    // VALIDATE RESULT LIMIT
    // ======================================

    private function validateLimit(
        mixed $limit
    ): int {

        $error = RatingReviewValidator
            ::validateRecipeId($limit);

        if (
            $error !== null ||
            (int) $limit > self::MAX_LIMIT
        ) {

            throw new InvalidArgumentException(
                'Limit must be between 1 and '
                . self::MAX_LIMIT . '.'
            );
        }

        return (int) $limit;
    }
}