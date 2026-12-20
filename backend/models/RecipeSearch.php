<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

require_once __DIR__ .
    '/../validators/RecipeSearchValidator.php';

final class RecipeSearch
{
    private PDO $pdo;

    /*
    |--------------------------------------------------------------------------
    | Constructor
    |--------------------------------------------------------------------------
    */

    public function __construct()
    {
        $this->pdo = getDatabaseConnection();
    }

    /*
    |--------------------------------------------------------------------------
    | Escape LIKE Wildcards
    |--------------------------------------------------------------------------
    */

    private function escapeLike(
        string $value
    ): string {
        return strtr($value, [
            '!' => '!!',
            '%' => '!%',
            '_' => '!_'
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Build Search Conditions
    |--------------------------------------------------------------------------
    */

    private function buildConditions(
        array $filters
    ): array {
        $conditions = [];
        $parameters = [];

        /*
         * Keyword search
         */

        if ($filters['q'] !== null) {

            $keyword = '%' .
                $this->escapeLike($filters['q']) .
                '%';

            $conditions[] = "
                (
                    r.title LIKE :keyword_title ESCAPE '!'
                    OR r.description LIKE :keyword_description ESCAPE '!'
                    OR EXISTS (
                        SELECT 1
                        FROM recipe_ingredients ri
                        INNER JOIN ingredients i
                            ON ri.ingredient_id = i.id
                        WHERE ri.recipe_id = r.id
                        AND (
                            i.name LIKE :keyword_ingredient ESCAPE '!'
                            OR i.malayalam_name LIKE :keyword_malayalam ESCAPE '!'
                        )
                    )
                )
            ";

            $parameters['keyword_title'] = $keyword;

            $parameters['keyword_description'] = $keyword;

            $parameters['keyword_ingredient'] = $keyword;

            $parameters['keyword_malayalam'] = $keyword;
        }

        /*
         * Category filter
         */

        if ($filters['category'] !== null) {

            $conditions[] =
                'r.category = :category';

            $parameters['category'] =
                $filters['category'];
        }

        /*
         * Region filter
         */

        if ($filters['region'] !== null) {

            $conditions[] =
                'r.region = :region';

            $parameters['region'] =
                $filters['region'];
        }

        /*
         * Dietary filter
         */

        if ($filters['dietary_type'] !== null) {

            $conditions[] =
                'r.dietary_type = :dietary_type';

            $parameters['dietary_type'] =
                $filters['dietary_type'];
        }

        /*
         * Difficulty filter
         */

        if ($filters['difficulty'] !== null) {

            $conditions[] =
                'r.difficulty = :difficulty';

            $parameters['difficulty'] =
                $filters['difficulty'];
        }

        /*
         * Preparation time filter
         */

        if ($filters['max_prep_time'] !== null) {

            $conditions[] =
                'r.prep_time <= :max_prep_time';

            $parameters['max_prep_time'] =
                $filters['max_prep_time'];
        }

        /*
         * Cooking time filter
         */

        if ($filters['max_cooking_time'] !== null) {

            $conditions[] =
                'r.cooking_time <= :max_cooking_time';

            $parameters['max_cooking_time'] =
                $filters['max_cooking_time'];
        }

        /*
         * Total time filter
         */

        if ($filters['max_total_time'] !== null) {

            $conditions[] = "
                (
                    r.prep_time IS NOT NULL
                    AND r.cooking_time IS NOT NULL
                    AND (
                        r.prep_time + r.cooking_time
                    ) <= :max_total_time
                )
            ";

            $parameters['max_total_time'] =
                $filters['max_total_time'];
        }

        /*
         * Minimum servings filter
         */

        if ($filters['min_servings'] !== null) {

            $conditions[] =
                'r.servings >= :min_servings';

            $parameters['min_servings'] =
                $filters['min_servings'];
        }

        /*
         * Ingredient filters
         */

        if ($filters['ingredients'] !== []) {

            $placeholders = [];

            foreach (
                $filters['ingredients'] as $index => $ingredientId
            ) {

                $parameterName =
                    'ingredient_' . $index;

                $placeholders[] =
                    ':' . $parameterName;

                $parameters[$parameterName] =
                    $ingredientId;
            }

            $ingredientList = implode(
                ', ',
                $placeholders
            );

            /*
             * Match ANY selected ingredient
             */

            if ($filters['ingredient_match'] === 'any') {

                $conditions[] = "
                    EXISTS (
                        SELECT 1
                        FROM recipe_ingredients ri
                        WHERE ri.recipe_id = r.id
                        AND ri.ingredient_id IN (
                            {$ingredientList}
                        )
                    )
                ";

            } else {

                /*
                 * Match ALL selected ingredients
                 */

                $conditions[] = "
                    (
                        SELECT COUNT(
                            DISTINCT ri.ingredient_id
                        )
                        FROM recipe_ingredients ri
                        WHERE ri.recipe_id = r.id
                        AND ri.ingredient_id IN (
                            {$ingredientList}
                        )
                    ) = :ingredient_count
                ";

                $parameters['ingredient_count'] =
                    count($filters['ingredients']);
            }
        }

        /*
         * Combine all search conditions
         */

        $whereClause = '';

        if ($conditions !== []) {

            $whereClause =
                ' WHERE ' .
                implode(' AND ', $conditions);
        }

        return [
            'where' => $whereClause,
            'parameters' => $parameters
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Sorting Options
    |--------------------------------------------------------------------------
    */

    private function buildOrderBy(
        string $sort
    ): string {
        return match ($sort) {

            'oldest' =>
                'r.created_at ASC, r.id ASC',

            'title_asc' =>
                'r.title ASC, r.id ASC',

            'title_desc' =>
                'r.title DESC, r.id ASC',

            'fastest' =>
                '(r.prep_time + r.cooking_time) IS NULL ASC,
                 (r.prep_time + r.cooking_time) ASC,
                 r.id ASC',

            'slowest' =>
                '(r.prep_time + r.cooking_time) IS NULL ASC,
                 (r.prep_time + r.cooking_time) DESC,
                 r.id ASC',

            'prep_time' =>
                'r.prep_time IS NULL ASC,
                 r.prep_time ASC,
                 r.id ASC',

            'cooking_time' =>
                'r.cooking_time IS NULL ASC,
                 r.cooking_time ASC,
                 r.id ASC',

            'servings' =>
                'r.servings IS NULL ASC,
                 r.servings DESC,
                 r.id ASC',

            default =>
                'r.created_at DESC, r.id DESC'
        };
    }

    /*
    |--------------------------------------------------------------------------
    | Bind Prepared Statement Parameters
    |--------------------------------------------------------------------------
    */

    private function bindParameters(
        PDOStatement $statement,
        array $parameters
    ): void {
        foreach ($parameters as $name => $value) {

            $type = match (true) {

                is_int($value) =>
                    PDO::PARAM_INT,

                is_bool($value) =>
                    PDO::PARAM_BOOL,

                $value === null =>
                    PDO::PARAM_NULL,

                default =>
                    PDO::PARAM_STR
            };

            $statement->bindValue(
                ':' . $name,
                $value,
                $type
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Build Complete Search Queries
    |--------------------------------------------------------------------------
    */

    public function buildQuery(
        array $data = []
    ): array {
        $filters =
            RecipeSearchValidator::normalise($data);

        $queryParts =
            $this->buildConditions($filters);

        $whereClause =
            $queryParts['where'];

        $orderBy =
            $this->buildOrderBy($filters['sort']);

        $limit = $filters['limit'];

        $offset =
            ($filters['page'] - 1) * $limit;

        /*
         * Search query
         */

        $sql = "
            SELECT
                r.id,
                r.title,
                r.description,
                r.prep_time,
                r.cooking_time,
                r.servings,
                r.difficulty,
                r.region,
                r.category,
                r.dietary_type,
                r.image,
                r.created_at,
                r.updated_at,

                (
                    r.prep_time + r.cooking_time
                ) AS total_time,

                (
                    SELECT COUNT(*)
                    FROM recipe_ingredients ri
                    WHERE ri.recipe_id = r.id
                ) AS ingredient_count

            FROM recipes r

            {$whereClause}

            ORDER BY {$orderBy}

            LIMIT :limit
            OFFSET :offset
        ";

        /*
         * Count query
         */

        $countSql = "
            SELECT COUNT(*)
            FROM recipes r
            {$whereClause}
        ";

        $searchParameters =
            $queryParts['parameters'];

        $searchParameters['limit'] = $limit;

        $searchParameters['offset'] = $offset;

        return [
            'sql' => trim($sql),

            'count_sql' => trim($countSql),

            'parameters' => $searchParameters,

            'count_parameters' =>
                $queryParts['parameters'],

            'filters' => $filters
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Format Search Results
    |--------------------------------------------------------------------------
    */

    private function formatRecipe(
        array $recipe
    ): array {
        return [
            'id' => (int) $recipe['id'],

            'title' => $recipe['title'],

            'description' => $recipe['description'],

            'prep_time' =>
                $recipe['prep_time'] === null
                    ? null
                    : (int) $recipe['prep_time'],

            'cooking_time' =>
                $recipe['cooking_time'] === null
                    ? null
                    : (int) $recipe['cooking_time'],

            'total_time' =>
                $recipe['total_time'] === null
                    ? null
                    : (int) $recipe['total_time'],

            'servings' =>
                $recipe['servings'] === null
                    ? null
                    : (int) $recipe['servings'],

            'difficulty' => $recipe['difficulty'],

            'region' => $recipe['region'],

            'category' => $recipe['category'],

            'dietary_type' => $recipe['dietary_type'],

            'image' => $recipe['image'],

            'ingredient_count' =>
                (int) $recipe['ingredient_count'],

            'created_at' => $recipe['created_at'],

            'updated_at' => $recipe['updated_at']
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Execute Recipe Search
    |--------------------------------------------------------------------------
    */

    public function search(
        array $data = []
    ): array {
        $query = $this->buildQuery($data);

        /*
         * Count matching recipes
         */

        $countStatement = $this->pdo->prepare(
            $query['count_sql']
        );

        $this->bindParameters(
            $countStatement,
            $query['count_parameters']
        );

        $countStatement->execute();

        $totalRecords =
            (int) $countStatement->fetchColumn();

        /*
         * Retrieve requested page
         */

        $statement = $this->pdo->prepare(
            $query['sql']
        );

        $this->bindParameters(
            $statement,
            $query['parameters']
        );

        $statement->execute();

        $records = array_map(
            fn(array $recipe): array =>
                $this->formatRecipe($recipe),

            $statement->fetchAll(PDO::FETCH_ASSOC)
        );

        /*
         * Calculate pagination
         */

        $page = $query['filters']['page'];

        $limit = $query['filters']['limit'];

        $totalPages = (int) ceil(
            $totalRecords / $limit
        );

        return [
            'records' => $records,

            'pagination' => [

                'page' => $page,

                'limit' => $limit,

                'total_records' => $totalRecords,

                'total_pages' => $totalPages,

                'has_next' => $page < $totalPages,

                'has_previous' =>
                    $page > 1 && $totalPages > 0
            ],

            'filters' => $query['filters']
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Count Matching Recipes
    |--------------------------------------------------------------------------
    */

    public function countMatching(
        array $data = []
    ): int {
        $query = $this->buildQuery($data);

        $statement = $this->pdo->prepare(
            $query['count_sql']
        );

        $this->bindParameters(
            $statement,
            $query['count_parameters']
        );

        $statement->execute();

        return (int) $statement->fetchColumn();
    }
}