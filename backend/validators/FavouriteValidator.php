<?php

// ==========================================
// TASTEORA AI FAVOURITE VALIDATOR
// ==========================================

class FavouriteValidator
{
    private const MAX_ID = 2147483647;

    // ======================================
    // VALIDATE FAVOURITE DATA
    // ======================================

    public static function validate(
        array $data
    ): array {

        $errors = [];

        $allowedFields = [
            'user_id',
            'recipe_id'
        ];

        // Reject unexpected fields

        foreach ($data as $field => $value) {

            if (
                !in_array(
                    $field,
                    $allowedFields,
                    true
                )
            ) {

                $errors[$field] =
                    'Unexpected favourite field.';
            }
        }

        // Validate user ID

        $userError = self::validateUserId(
            $data['user_id'] ?? null
        );

        if ($userError !== null) {

            $errors['user_id'] = $userError;
        }

        // Validate recipe ID

        $recipeError = self::validateRecipeId(
            $data['recipe_id'] ?? null
        );

        if ($recipeError !== null) {

            $errors['recipe_id'] = $recipeError;
        }

        return $errors;
    }

    // ======================================
    // VALIDATE USER ID
    // ======================================

    public static function validateUserId(
        mixed $userId
    ): ?string {

        if (!self::isValidId($userId)) {

            return 'User ID must be a valid positive integer.';
        }

        return null;
    }

    // ======================================
    // VALIDATE RECIPE ID
    // ======================================

    public static function validateRecipeId(
        mixed $recipeId
    ): ?string {

        if (!self::isValidId($recipeId)) {

            return 'Recipe ID must be a valid positive integer.';
        }

        return null;
    }

    // ======================================
    // VALIDATE FAVOURITE ID
    // ======================================

    public static function validateFavouriteId(
        mixed $favouriteId
    ): ?string {

        if (!self::isValidId($favouriteId)) {

            return 'Favourite ID must be a valid positive integer.';
        }

        return null;
    }

    // ======================================
    // CHECK POSITIVE INTEGER
    // ======================================

    private static function isValidId(
        mixed $value
    ): bool {

        if (
            !is_int($value) &&
            !is_string($value)
        ) {

            return false;
        }

        if (
            is_string($value) &&
            preg_match('/^[1-9][0-9]*$/D', $value) !== 1
        ) {

            return false;
        }

        return filter_var(
            $value,
            FILTER_VALIDATE_INT,
            [
                'options' => [
                    'min_range' => 1,
                    'max_range' => self::MAX_ID
                ]
            ]
        ) !== false;
    }
}