<?php

class RecipeValidator
{
    public static function validate(array $data): array
    {
        $errors = [];

        // Validate title
        $title = $data['title'] ?? '';

        if (!is_string($title) || trim($title) === '') {
            $errors['title'] = 'Recipe title is required.';
        } elseif (mb_strlen($title) > 200) {
            $errors['title'] = 'Title cannot exceed 200 characters.';
        }

        // Validate instructions
        $instructions = $data['instructions'] ?? '';

        if (!is_string($instructions) || trim($instructions) === '') {
            $errors['instructions'] = 'Cooking instructions are required.';
        }

        // Validate preparation time
        if (isset($data['prep_time'])) {
            if (filter_var(
                $data['prep_time'],
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 0, 'max_range' => 2147483647]]
            ) === false) {
                $errors['prep_time'] = 'Enter a valid preparation time.';
            }
        }

        // Validate cooking time
        if (isset($data['cooking_time'])) {
            if (filter_var(
                $data['cooking_time'],
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 0, 'max_range' => 2147483647]]
            ) === false) {
                $errors['cooking_time'] = 'Enter a valid cooking time.';
            }
        }

        // Validate servings
        if (isset($data['servings'])) {
            if (filter_var(
                $data['servings'],
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1, 'max_range' => 2147483647]]
            ) === false) {
                $errors['servings'] = 'Servings must be a positive integer.';
            }
        }

        // Validate difficulty
        $allowedDifficulties = ['Easy', 'Medium', 'Hard'];

        if (
            isset($data['difficulty']) &&
            !in_array($data['difficulty'], $allowedDifficulties, true)
        ) {
            $errors['difficulty'] = 'Invalid difficulty level.';
        }

        // Validate dietary type
        $allowedDietaryTypes = [
            'Vegetarian',
            'Non-Vegetarian',
            'Vegan'
        ];

        if (
            isset($data['dietary_type']) &&
            !in_array($data['dietary_type'], $allowedDietaryTypes, true)
        ) {
            $errors['dietary_type'] = 'Invalid dietary type.';
        }

        // Validate description
        if (
            isset($data['description']) &&
            !is_string($data['description'])
        ) {
            $errors['description'] = 'Description must be text.';
        }

        // Validate optional text fields
        $textFields = [
            'region' => 100,
            'category' => 100,
            'image' => 255
        ];

        foreach ($textFields as $field => $maxLength) {
            if (isset($data[$field])) {
                if (
                    !is_string($data[$field]) ||
                    mb_strlen($data[$field]) > $maxLength
                ) {
                    $errors[$field] = "Invalid value for $field.";
                }
            }
        }

        return $errors;
    }
}