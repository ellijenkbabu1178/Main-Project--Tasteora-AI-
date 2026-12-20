<?php

declare(strict_types=1);

require_once __DIR__ .
    '/../config/database.php';

require_once __DIR__ .
    '/../validators/RecipeSearchValidator.php';

class RecipeSearchMetadata
{
    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = getDatabaseConnection();
    }

    /*
    |--------------------------------------------------------------------------
    | Grouped recipe statistics
    |--------------------------------------------------------------------------
    */

    private function getGroupedOptions(
        string $column
    ): array {

        $allowedColumns = [
            'category',
            'region',
            'dietary_type',
            'difficulty'
        ];

        if (!in_array(
            $column,
            $allowedColumns,
            true
        )) {

            throw new InvalidArgumentException(
                'Unsupported metadata column.'
            );
        }

        $sql = "
            SELECT
                {$column} AS value,
                COUNT(*) AS recipe_count
            FROM recipes
            WHERE {$column} IS NOT NULL
            AND TRIM({$column}) <> ''
            GROUP BY {$column}
            ORDER BY {$column} ASC
        ";

        $records = $this->pdo
            ->query($sql)
            ->fetchAll(PDO::FETCH_ASSOC);

        return array_map(
            static function (array $record): array {

                return [
                    'value' => $record['value'],
                    'label' => $record['value'],
                    'recipe_count' =>
                        (int) $record['recipe_count']
                ];
            },
            $records
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Recipe categories
    |--------------------------------------------------------------------------
    */

    public function getCategories(): array
    {
        return $this->getGroupedOptions(
            'category'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Recipe regions
    |--------------------------------------------------------------------------
    */

    public function getRegions(): array
    {
        return $this->getGroupedOptions(
            'region'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Dietary preferences
    |--------------------------------------------------------------------------
    */

    public function getDietaryTypes(): array
    {
        return $this->getGroupedOptions(
            'dietary_type'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Difficulty levels
    |--------------------------------------------------------------------------
    */

    public function getDifficulties(): array
    {
        $records = $this->getGroupedOptions(
            'difficulty'
        );

        $order = [
            'Easy' => 1,
            'Medium' => 2,
            'Hard' => 3
        ];

        usort(
            $records,
            static function (
                array $first,
                array $second
            ) use ($order): int {

                return
                    ($order[$first['value']] ?? 99)
                    <=>
                    ($order[$second['value']] ?? 99);
            }
        );

        return $records;
    }

    /*
    |--------------------------------------------------------------------------
    | Nullable integer conversion
    |--------------------------------------------------------------------------
    */

    private function nullableInteger(
        mixed $value
    ): ?int {

        return $value === null
            ? null
            : (int) $value;
    }

    /*
    |--------------------------------------------------------------------------
    | Preparation and cooking time ranges
    |--------------------------------------------------------------------------
    */

    public function getTimeRanges(): array
    {
        $sql = "
            SELECT
                MIN(prep_time) AS min_prep_time,
                MAX(prep_time) AS max_prep_time,

                MIN(cooking_time) AS min_cooking_time,
                MAX(cooking_time) AS max_cooking_time,

                MIN(
                    prep_time + cooking_time
                ) AS min_total_time,

                MAX(
                    prep_time + cooking_time
                ) AS max_total_time

            FROM recipes
        ";

        $record = $this->pdo
            ->query($sql)
            ->fetch(PDO::FETCH_ASSOC);

        return [

            'prep_time' => [
                'min' => $this->nullableInteger(
                    $record['min_prep_time']
                ),
                'max' => $this->nullableInteger(
                    $record['max_prep_time']
                ),
                'unit' => 'minutes'
            ],

            'cooking_time' => [
                'min' => $this->nullableInteger(
                    $record['min_cooking_time']
                ),
                'max' => $this->nullableInteger(
                    $record['max_cooking_time']
                ),
                'unit' => 'minutes'
            ],

            'total_time' => [
                'min' => $this->nullableInteger(
                    $record['min_total_time']
                ),
                'max' => $this->nullableInteger(
                    $record['max_total_time']
                ),
                'unit' => 'minutes'
            ]
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Serving size range
    |--------------------------------------------------------------------------
    */

    public function getServingRange(): array
    {
        $record = $this->pdo->query("
            SELECT
                MIN(servings) AS min_servings,
                MAX(servings) AS max_servings
            FROM recipes
        ")->fetch(PDO::FETCH_ASSOC);

        return [

            'min' => $this->nullableInteger(
                $record['min_servings']
            ),

            'max' => $this->nullableInteger(
                $record['max_servings']
            ),

            'unit' => 'servings'
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Ingredient filter options
    |--------------------------------------------------------------------------
    */

    public function getIngredientOptions(
        int $limit = 100
    ): array {

        if ($limit < 1 || $limit > 100) {

            throw new InvalidArgumentException(
                'Ingredient limit must be between 1 and 100.'
            );
        }

        $sql = "
            SELECT
                i.id,
                i.name,
                i.malayalam_name,
                i.category,

                COUNT(
                    DISTINCT ri.recipe_id
                ) AS recipe_count

            FROM ingredients i

            LEFT JOIN recipe_ingredients ri
                ON ri.ingredient_id = i.id

            GROUP BY
                i.id,
                i.name,
                i.malayalam_name,
                i.category

            ORDER BY
                recipe_count DESC,
                i.name ASC,
                i.id ASC

            LIMIT :limit
        ";

        $statement = $this->pdo->prepare($sql);

        $statement->bindValue(
            ':limit',
            $limit,
            PDO::PARAM_INT
        );

        $statement->execute();

        $records = $statement->fetchAll(
            PDO::FETCH_ASSOC
        );

        return array_map(
            static function (array $record): array {

                return [
                    'id' => (int) $record['id'],
                    'name' => $record['name'],
                    'malayalam_name' =>
                        $record['malayalam_name'],
                    'category' =>
                        $record['category'],
                    'recipe_count' =>
                        (int) $record['recipe_count']
                ];
            },
            $records
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Sorting options
    |--------------------------------------------------------------------------
    */

    public function getSortOptions(): array
    {
        $labels = [

            'newest' => 'Newest first',

            'oldest' => 'Oldest first',

            'title_asc' => 'Name A-Z',

            'title_desc' => 'Name Z-A',

            'fastest' => 'Fastest recipes',

            'slowest' => 'Slowest recipes',

            'prep_time' => 'Shortest preparation',

            'cooking_time' => 'Shortest cooking time',

            'servings' => 'Most servings'
        ];

        $options = [];

        foreach (
            RecipeSearchValidator::getSortOptions()
            as $value
        ) {

            $options[] = [
                'value' => $value,
                'label' => $labels[$value] ?? $value
            ];
        }

        return $options;
    }

    /*
    |--------------------------------------------------------------------------
    | Ingredient matching modes
    |--------------------------------------------------------------------------
    */

    public function getIngredientMatchModes(): array
    {
        return [

            [
                'value' => 'all',
                'label' => 'Match all ingredients'
            ],

            [
                'value' => 'any',
                'label' => 'Match any ingredient'
            ]
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Database summary
    |--------------------------------------------------------------------------
    */

    public function getSummary(): array
    {
        $sql = "
            SELECT

                (
                    SELECT COUNT(*)
                    FROM recipes
                ) AS total_recipes,

                (
                    SELECT COUNT(*)
                    FROM ingredients
                ) AS total_ingredients,

                (
                    SELECT COUNT(*)
                    FROM recipe_ingredients
                ) AS total_relationships,

                (
                    SELECT COUNT(DISTINCT category)
                    FROM recipes
                    WHERE category IS NOT NULL
                    AND TRIM(category) <> ''
                ) AS total_categories,

                (
                    SELECT COUNT(DISTINCT region)
                    FROM recipes
                    WHERE region IS NOT NULL
                    AND TRIM(region) <> ''
                ) AS total_regions,

                (
                    SELECT COUNT(DISTINCT dietary_type)
                    FROM recipes
                    WHERE dietary_type IS NOT NULL
                    AND TRIM(dietary_type) <> ''
                ) AS total_dietary_types,

                (
                    SELECT COUNT(DISTINCT difficulty)
                    FROM recipes
                    WHERE difficulty IS NOT NULL
                    AND TRIM(difficulty) <> ''
                ) AS total_difficulties,

                (
                    SELECT COUNT(*)
                    FROM recipes r
                    WHERE EXISTS (
                        SELECT 1
                        FROM recipe_ingredients ri
                        WHERE ri.recipe_id = r.id
                    )
                ) AS recipes_with_ingredients
        ";

        $record = $this->pdo
            ->query($sql)
            ->fetch(PDO::FETCH_ASSOC);

        $summary = array_map(
            'intval',
            $record
        );

        $summary['recipes_without_ingredients'] =
            $summary['total_recipes'] -
            $summary['recipes_with_ingredients'];

        return $summary;
    }

    /*
    |--------------------------------------------------------------------------
    | Complete search metadata
    |--------------------------------------------------------------------------
    */

    public function getMetadata(): array
    {
        return [

            'summary' => $this->getSummary(),

            'categories' => $this->getCategories(),

            'regions' => $this->getRegions(),

            'dietary_types' =>
                $this->getDietaryTypes(),

            'difficulties' =>
                $this->getDifficulties(),

            'time_ranges' =>
                $this->getTimeRanges(),

            'serving_range' =>
                $this->getServingRange(),

            'ingredients' =>
                $this->getIngredientOptions(),

            'ingredient_match_modes' =>
                $this->getIngredientMatchModes(),

            'sort_options' =>
                $this->getSortOptions(),

            'pagination' => [
                'default_page' => 1,
                'default_limit' => 10,
                'maximum_limit' => 100,
                'maximum_page' => 100000
            ],

            'validation_limits' =>
                RecipeSearchValidator::getLimits()
        ];
    }
}