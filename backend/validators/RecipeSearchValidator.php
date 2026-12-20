<?php

declare(strict_types=1);

final class RecipeSearchValidator
{
    private const ALLOWED_FIELDS = [
        'q',
        'category',
        'region',
        'dietary_type',
        'difficulty',
        'max_prep_time',
        'max_cooking_time',
        'max_total_time',
        'ingredients',
        'ingredient_match',
        'min_servings',
        'sort',
        'page',
        'limit'
    ];

    private const DIETARY_TYPES = [
        'Vegetarian',
        'Non-Vegetarian',
        'Vegan'
    ];

    private const DIFFICULTIES = [
        'Easy',
        'Medium',
        'Hard'
    ];

    private const MATCH_MODES = [
        'all',
        'any'
    ];

    private const SORT_OPTIONS = [
        'newest',
        'oldest',
        'title_asc',
        'title_desc',
        'fastest',
        'slowest',
        'prep_time',
        'cooking_time',
        'servings'
    ];

    private const MAX_INGREDIENTS = 20;

    private const MAX_ID = 2147483647;

    private const TEXT_FIELDS = [
        'q' => 150,
        'category' => 100,
        'region' => 100
    ];

    private const INTEGER_FIELDS = [
        'max_prep_time' => [0, 1440],
        'max_cooking_time' => [0, 1440],
        'max_total_time' => [0, 2880],
        'min_servings' => [1, 100],
        'page' => [1, 100000],
        'limit' => [1, 100]
    ];

    /*
    |--------------------------------------------------------------------------
    | Default Search Parameters
    |--------------------------------------------------------------------------
    */

    public static function getDefaults(): array
    {
        return [
            'q' => null,
            'category' => null,
            'region' => null,
            'dietary_type' => null,
            'difficulty' => null,
            'max_prep_time' => null,
            'max_cooking_time' => null,
            'max_total_time' => null,
            'ingredients' => [],
            'ingredient_match' => 'all',
            'min_servings' => null,
            'sort' => 'newest',
            'page' => 1,
            'limit' => 10
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Validate Text
    |--------------------------------------------------------------------------
    */

    public static function validateText(
        mixed $value,
        int $maximumLength
    ): ?string {
        if (!is_string($value)) {
            return 'Value must be a string.';
        }

        if (!mb_check_encoding($value, 'UTF-8')) {
            return 'Value must contain valid UTF-8 text.';
        }

        if (preg_match(
            '/[\x00-\x1F\x7F-\x9F]/u',
            $value
        ) === 1) {
            return 'Control characters are not allowed.';
        }

        if (mb_strlen(trim($value), 'UTF-8') > $maximumLength) {
            return "Value must not exceed {$maximumLength} characters.";
        }

        return null;
    }

    /*
    |--------------------------------------------------------------------------
    | Validate Integer
    |--------------------------------------------------------------------------
    */

    public static function validateInteger(
        mixed $value,
        int $minimum,
        int $maximum
    ): ?string {
        if (is_int($value)) {

            $number = $value;

        } elseif (
            is_string($value) &&
            preg_match('/^(0|[1-9][0-9]*)$/D', $value) === 1
        ) {

            $number = filter_var(
                $value,
                FILTER_VALIDATE_INT
            );

            if ($number === false) {
                return 'Value exceeds the supported integer range.';
            }

        } else {

            return 'Value must be a valid integer.';
        }

        if ($number < $minimum || $number > $maximum) {
            return "Value must be between {$minimum} and {$maximum}.";
        }

        return null;
    }

    /*
    |--------------------------------------------------------------------------
    | Validate Enumerated Values
    |--------------------------------------------------------------------------
    */

    private static function validateEnum(
        mixed $value,
        array $allowedValues
    ): ?string {
        if (!is_string($value)) {
            return 'Value must be a string.';
        }

        if (!in_array(
            trim($value),
            $allowedValues,
            true
        )) {
            return 'Supported values: ' .
                implode(', ', $allowedValues) . '.';
        }

        return null;
    }

    /*
    |--------------------------------------------------------------------------
    | Parse Ingredient IDs
    |--------------------------------------------------------------------------
    */

    private static function parseIngredientIds(
        mixed $value
    ): array {
        if (is_string($value)) {

            $value = trim($value);

            if ($value === '') {
                return [];
            }

            if (strlen($value) > 512) {
                throw new InvalidArgumentException(
                    'Ingredient input is too long.'
                );
            }

            $items = explode(',', $value);

        } elseif (
            is_array($value) &&
            array_is_list($value)
        ) {

            $items = $value;

        } else {

            throw new InvalidArgumentException(
                'Ingredients must be a comma-separated list or an array.'
            );
        }

        if (count($items) > self::MAX_INGREDIENTS) {
            throw new InvalidArgumentException(
                'A maximum of 20 ingredient IDs is allowed.'
            );
        }

        $ingredientIds = [];

        foreach ($items as $item) {

            if (is_string($item)) {
                $item = trim($item);
            }

            $error = self::validateInteger(
                $item,
                1,
                self::MAX_ID
            );

            if ($error !== null) {
                throw new InvalidArgumentException(
                    'Every ingredient ID must be a valid positive integer.'
                );
            }

            $ingredientIds[] = (int) $item;
        }

        $ingredientIds = array_values(
            array_unique($ingredientIds)
        );

        sort($ingredientIds, SORT_NUMERIC);

        return $ingredientIds;
    }

    /*
    |--------------------------------------------------------------------------
    | Validate Ingredient IDs
    |--------------------------------------------------------------------------
    */

    public static function validateIngredients(
        mixed $value
    ): ?string {
        try {

            self::parseIngredientIds($value);

            return null;

        } catch (InvalidArgumentException $exception) {

            return $exception->getMessage();
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Main Search Validation
    |--------------------------------------------------------------------------
    */

    public static function validate(
        array $data
    ): array {
        $errors = [];

        $unknownFields = array_diff(
            array_keys($data),
            self::ALLOWED_FIELDS
        );

        if ($unknownFields !== []) {
            $errors['fields'] =
                'Unsupported search parameters: ' .
                implode(', ', $unknownFields) . '.';
        }

        /*
         * Validate optional text fields.
         */

        foreach (
            self::TEXT_FIELDS as $field => $maximumLength
        ) {
            if (!array_key_exists($field, $data)) {
                continue;
            }

            if ($data[$field] === null) {
                continue;
            }

            $error = self::validateText(
                $data[$field],
                $maximumLength
            );

            if ($error !== null) {
                $errors[$field] = $error;
            }
        }

        /*
         * Validate integer fields.
         */

        foreach (
            self::INTEGER_FIELDS as $field => $range
        ) {
            if (!array_key_exists($field, $data)) {
                continue;
            }

            $optional = !in_array(
                $field,
                ['page', 'limit'],
                true
            );

            if ($optional && $data[$field] === null) {
                continue;
            }

            $error = self::validateInteger(
                $data[$field],
                $range[0],
                $range[1]
            );

            if ($error !== null) {
                $errors[$field] = $error;
            }
        }

        /*
         * Validate enumerated fields.
         */

        $enumFields = [
            'dietary_type' => self::DIETARY_TYPES,
            'difficulty' => self::DIFFICULTIES,
            'ingredient_match' => self::MATCH_MODES,
            'sort' => self::SORT_OPTIONS
        ];

        foreach (
            $enumFields as $field => $allowedValues
        ) {
            if (!array_key_exists($field, $data)) {
                continue;
            }

            $optional = in_array(
                $field,
                ['dietary_type', 'difficulty'],
                true
            );

            if ($optional && $data[$field] === null) {
                continue;
            }

            $error = self::validateEnum(
                $data[$field],
                $allowedValues
            );

            if ($error !== null) {
                $errors[$field] = $error;
            }
        }

        /*
         * Validate ingredient filters.
         */

        if (array_key_exists('ingredients', $data)) {

            $error = self::validateIngredients(
                $data['ingredients']
            );

            if ($error !== null) {
                $errors['ingredients'] = $error;
            }
        }

        return $errors;
    }

    /*
    |--------------------------------------------------------------------------
    | Normalize Search Parameters
    |--------------------------------------------------------------------------
    */

    public static function normalise(
        array $data
    ): array {
        $errors = self::validate($data);

        if ($errors !== []) {
            throw new InvalidArgumentException(
                implode(' ', $errors)
            );
        }

        $filters = self::getDefaults();

        foreach ($data as $field => $value) {

            if ($field === 'ingredients') {

                $filters[$field] =
                    self::parseIngredientIds($value);

            } elseif (
                array_key_exists(
                    $field,
                    self::INTEGER_FIELDS
                )
            ) {

                $filters[$field] =
                    $value === null
                    ? null
                    : (int) $value;

            } elseif (is_string($value)) {

                $value = trim($value);

                $filters[$field] =
                    $value === '' ? null : $value;

            } else {

                $filters[$field] = $value;
            }
        }

        return $filters;
    }

    /*
    |--------------------------------------------------------------------------
    | Search Metadata
    |--------------------------------------------------------------------------
    */

    public static function getAllowedFields(): array
    {
        return self::ALLOWED_FIELDS;
    }

    public static function getDietaryTypes(): array
    {
        return self::DIETARY_TYPES;
    }

    public static function getDifficulties(): array
    {
        return self::DIFFICULTIES;
    }

    public static function getMatchModes(): array
    {
        return self::MATCH_MODES;
    }

    public static function getSortOptions(): array
    {
        return self::SORT_OPTIONS;
    }

    public static function getLimits(): array
    {
        return [
            'keyword_length' => 150,
            'category_length' => 100,
            'region_length' => 100,
            'max_prep_time' => 1440,
            'max_cooking_time' => 1440,
            'max_total_time' => 2880,
            'max_ingredients' => self::MAX_INGREDIENTS,
            'max_ingredient_id' => self::MAX_ID,
            'max_servings' => 100,
            'max_page' => 100000,
            'max_limit' => 100
        ];
    }
}