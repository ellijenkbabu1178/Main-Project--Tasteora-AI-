<?php

class RecipeIngredientValidator
{
    public static function validate(array $data): array
    {
        $errors = [];

        // ==========================================
        // Validate recipe ID
        // ==========================================

        $recipeId = $data['recipe_id'] ?? null;

        if (!self::isValidId($recipeId)) {

            $errors['recipe_id'] =
                'Recipe ID must be a positive integer.';
        }

        // ==========================================
        // Validate ingredient ID
        // ==========================================

        $ingredientId = $data['ingredient_id'] ?? null;

        if (!self::isValidId($ingredientId)) {

            $errors['ingredient_id'] =
                'Ingredient ID must be a positive integer.';
        }

        // ==========================================
        // Validate quantity
        // ==========================================

        if (isset($data['quantity'])) {

            if (!is_string($data['quantity'])) {

                $errors['quantity'] =
                    'Quantity must be text.';

            } elseif (
                mb_strlen($data['quantity'], 'UTF-8') > 50
            ) {

                $errors['quantity'] =
                    'Quantity cannot exceed 50 characters.';
            }
        }

        // ==========================================
        // Validate measurement unit
        // ==========================================

        if (isset($data['unit'])) {

            if (!is_string($data['unit'])) {

                $errors['unit'] =
                    'Measurement unit must be text.';

            } elseif (
                mb_strlen($data['unit'], 'UTF-8') > 50
            ) {

                $errors['unit'] =
                    'Measurement unit cannot exceed 50 characters.';
            }
        }

        return $errors;
    }

    // ==========================================
    // HELPER - Validate positive integer IDs
    // ==========================================

    private static function isValidId(mixed $value): bool
    {
        if (!is_int($value) && !is_string($value)) {
            return false;
        }

        return filter_var(
            $value,
            FILTER_VALIDATE_INT,
            [
                'options' => [
                    'min_range' => 1,
                    'max_range' => 2147483647
                ]
            ]
        ) !== false;
    }
}