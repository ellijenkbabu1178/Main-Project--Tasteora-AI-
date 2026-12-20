<?php

declare(strict_types=1);

require_once __DIR__ .
    '/../config/database.php';

class RecipeSearchSuggestion
{
    private PDO $pdo;

    private const MIN_QUERY_LENGTH = 2;

    private const MAX_QUERY_LENGTH = 100;

    private const MAX_LIMIT = 20;

    private const TYPES = [
        'all',
        'recipe',
        'ingredient',
        'category',
        'region'
    ];

    public function __construct()
    {
        $this->pdo = getDatabaseConnection();
    }

    /*
    |--------------------------------------------------------------------------
    | Validate and normalize search keyword
    |--------------------------------------------------------------------------
    */

    private function normalizeQuery(
        string $query
    ): string {

        if (!mb_check_encoding($query, 'UTF-8')) {

            throw new InvalidArgumentException(
                'Invalid UTF-8 search keyword.'
            );
        }

        if (preg_match(
            '/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u',
            $query
        )) {

            throw new InvalidArgumentException(
                'Search keyword contains invalid characters.'
            );
        }

        $query = trim($query);

        if (
            mb_strlen($query, 'UTF-8') >
            self::MAX_QUERY_LENGTH
        ) {

            throw new InvalidArgumentException(
                'Search keyword is too long.'
            );
        }

        return $query;
    }

    /*
    |--------------------------------------------------------------------------
    | Validate suggestion type
    |--------------------------------------------------------------------------
    */

    private function validateType(
        string $type
    ): void {

        if (!in_array(
            $type,
            self::TYPES,
            true
        )) {

            throw new InvalidArgumentException(
                'Unsupported suggestion type.'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Validate result limit
    |--------------------------------------------------------------------------
    */

    private function validateLimit(
        int $limit
    ): void {

        if (
            $limit < 1 ||
            $limit > self::MAX_LIMIT
        ) {

            throw new InvalidArgumentException(
                'Suggestion limit must be between 1 and 20.'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Escape SQL LIKE wildcard characters
    |--------------------------------------------------------------------------
    */

    private function escapeLike(
        string $query
    ): string {

        return strtr($query, [
            '!' => '!!',
            '%' => '!%',
            '_' => '!_'
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Calculate text relevance
    |--------------------------------------------------------------------------
    */

    private function calculateScore(
        string $value,
        string $query
    ): int {

        $value = mb_strtolower(
            trim($value),
            'UTF-8'
        );

        $query = mb_strtolower(
            trim($query),
            'UTF-8'
        );

        if ($value === $query) {
            return 100;
        }

        if (str_starts_with($value, $query)) {
            return 80;
        }

        if (str_contains($value, $query)) {
            return 50;
        }

        return 0;
    }

    /*
    |--------------------------------------------------------------------------
    | Recipe title suggestions
    |--------------------------------------------------------------------------
    */

    private function getRecipeSuggestions(
        string $query
    ): array {

        $statement = $this->pdo->prepare("
            SELECT
                id,
                title,
                category,
                region,
                dietary_type
            FROM recipes
            WHERE title LIKE :pattern ESCAPE '!'
        ");

        $statement->execute([
            'pattern' =>
                '%' . $this->escapeLike($query) . '%'
        ]);

        $records = $statement->fetchAll(
            PDO::FETCH_ASSOC
        );

        $suggestions = [];

        foreach ($records as $record) {

            $score = $this->calculateScore(
                $record['title'],
                $query
            );

            $suggestions[] = [
                'type' => 'recipe',
                'id' => (int) $record['id'],
                'label' => $record['title'],
                'value' => $record['title'],
                'category' => $record['category'],
                'region' => $record['region'],
                'dietary_type' =>
                    $record['dietary_type'],
                'score' => max(50, $score)
            ];
        }

        return $suggestions;
    }

    /*
    |--------------------------------------------------------------------------
    | English and Malayalam ingredient suggestions
    |--------------------------------------------------------------------------
    */

    private function getIngredientSuggestions(
        string $query
    ): array {

        $pattern =
            '%' . $this->escapeLike($query) . '%';

        $statement = $this->pdo->prepare("
            SELECT
                id,
                name,
                malayalam_name,
                category
            FROM ingredients
            WHERE name LIKE :english ESCAPE '!'
            OR malayalam_name LIKE :malayalam ESCAPE '!'
        ");

        $statement->execute([
            'english' => $pattern,
            'malayalam' => $pattern
        ]);

        $records = $statement->fetchAll(
            PDO::FETCH_ASSOC
        );

        $suggestions = [];

        foreach ($records as $record) {

            $englishScore = $this->calculateScore(
                $record['name'],
                $query
            );

            $malayalamScore =
                $this->calculateScore(
                    $record['malayalam_name'] ?? '',
                    $query
                );

            $suggestions[] = [

                'type' => 'ingredient',

                'id' => (int) $record['id'],

                'label' => $record['name'],

                'value' => $record['name'],

                'malayalam_name' =>
                    $record['malayalam_name'],

                'category' =>
                    $record['category'],

                'score' => max(
                    50,
                    $englishScore,
                    $malayalamScore
                )
            ];
        }

        return $suggestions;
    }

    /*
    |--------------------------------------------------------------------------
    | Category and regional suggestions
    |--------------------------------------------------------------------------
    */

    private function getGroupedSuggestions(
        string $query,
        string $column
    ): array {

        if (!in_array(
            $column,
            ['category', 'region'],
            true
        )) {

            throw new InvalidArgumentException(
                'Invalid suggestion column.'
            );
        }

        $statement = $this->pdo->prepare("
            SELECT
                {$column} AS value,
                COUNT(*) AS recipe_count
            FROM recipes
            WHERE {$column} IS NOT NULL
            AND TRIM({$column}) <> ''
            AND {$column} LIKE :pattern ESCAPE '!'
            GROUP BY {$column}
        ");

        $statement->execute([
            'pattern' =>
                '%' . $this->escapeLike($query) . '%'
        ]);

        $records = $statement->fetchAll(
            PDO::FETCH_ASSOC
        );

        $suggestions = [];

        foreach ($records as $record) {

            $score = $this->calculateScore(
                $record['value'],
                $query
            );

            $suggestions[] = [

                'type' => $column,

                'id' => null,

                'label' => $record['value'],

                'value' => $record['value'],

                'recipe_count' =>
                    (int) $record['recipe_count'],

                'score' => max(50, $score)
            ];
        }

        return $suggestions;
    }

    /*
    |--------------------------------------------------------------------------
    | Rank autocomplete suggestions
    |--------------------------------------------------------------------------
    */

    private function rankSuggestions(
        array $suggestions
    ): array {

        $typePriority = [
            'recipe' => 1,
            'ingredient' => 2,
            'category' => 3,
            'region' => 4
        ];

        usort(
            $suggestions,
            static function (
                array $first,
                array $second
            ) use ($typePriority): int {

                $scoreComparison =
                    $second['score']
                    <=>
                    $first['score'];

                if ($scoreComparison !== 0) {
                    return $scoreComparison;
                }

                $typeComparison =
                    $typePriority[$first['type']]
                    <=>
                    $typePriority[$second['type']];

                if ($typeComparison !== 0) {
                    return $typeComparison;
                }

                $labelComparison = strcasecmp(
                    $first['label'],
                    $second['label']
                );

                if ($labelComparison !== 0) {
                    return $labelComparison;
                }

                return
                    ($first['id'] ?? 0)
                    <=>
                    ($second['id'] ?? 0);
            }
        );

        return $suggestions;
    }

    /*
    |--------------------------------------------------------------------------
    | Public autocomplete method
    |--------------------------------------------------------------------------
    */

    public function suggest(
        string $query,
        string $type = 'all',
        int $limit = 10
    ): array {

        $query = $this->normalizeQuery($query);

        $this->validateType($type);

        $this->validateLimit($limit);

        if (
            mb_strlen($query, 'UTF-8') <
            self::MIN_QUERY_LENGTH
        ) {

            return [
                'query' => $query,
                'type' => $type,
                'limit' => $limit,
                'total_matches' => 0,
                'returned' => 0,
                'suggestions' => []
            ];
        }

        $suggestions = [];

        if ($type === 'all' || $type === 'recipe') {

            $suggestions = array_merge(
                $suggestions,
                $this->getRecipeSuggestions($query)
            );
        }

        if (
            $type === 'all' ||
            $type === 'ingredient'
        ) {

            $suggestions = array_merge(
                $suggestions,
                $this->getIngredientSuggestions($query)
            );
        }

        if (
            $type === 'all' ||
            $type === 'category'
        ) {

            $suggestions = array_merge(
                $suggestions,
                $this->getGroupedSuggestions(
                    $query,
                    'category'
                )
            );
        }

        if ($type === 'all' || $type === 'region') {

            $suggestions = array_merge(
                $suggestions,
                $this->getGroupedSuggestions(
                    $query,
                    'region'
                )
            );
        }

        $suggestions = $this->rankSuggestions(
            $suggestions
        );

        $totalMatches = count($suggestions);

        $suggestions = array_slice(
            $suggestions,
            0,
            $limit
        );

        return [

            'query' => $query,

            'type' => $type,

            'limit' => $limit,

            'total_matches' => $totalMatches,

            'returned' => count($suggestions),

            'suggestions' => $suggestions
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Supported options and validation limits
    |--------------------------------------------------------------------------
    */

    public function getTypes(): array
    {
        return self::TYPES;
    }

    public function getLimits(): array
    {
        return [

            'minimum_query_length' =>
                self::MIN_QUERY_LENGTH,

            'maximum_query_length' =>
                self::MAX_QUERY_LENGTH,

            'default_limit' => 10,

            'maximum_limit' =>
                self::MAX_LIMIT
        ];
    }
}