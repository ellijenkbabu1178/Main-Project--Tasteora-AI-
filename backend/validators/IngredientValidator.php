<?php

class IngredientValidator
{
    public static function validate(array $data): array
    {
        $errors = [];

        // ==========================================
        // Validate ingredient name
        // ==========================================

        $name = $data['name'] ?? '';

        if (!is_string($name) || trim($name) === '') {
            $errors['name'] = 'Ingredient name is required.';
        } elseif (mb_strlen(trim($name), 'UTF-8') > 150) {
            $errors['name'] = 'Ingredient name cannot exceed 150 characters.';
        }

        // ==========================================
        // Validate Malayalam name
        // ==========================================

        if (isset($data['malayalam_name'])) {

            if (!is_string($data['malayalam_name'])) {
                $errors['malayalam_name'] = 'Malayalam name must be text.';
            } elseif (mb_strlen($data['malayalam_name'], 'UTF-8') > 150) {
                $errors['malayalam_name'] = 'Malayalam name cannot exceed 150 characters.';
            }
        }

        // ==========================================
        // Validate category
        // ==========================================

        if (isset($data['category'])) {

            if (!is_string($data['category'])) {
                $errors['category'] = 'Category must be text.';
            } elseif (mb_strlen($data['category'], 'UTF-8') > 100) {
                $errors['category'] = 'Category cannot exceed 100 characters.';
            }
        }

        // ==========================================
        // Validate description
        // ==========================================

        if (isset($data['description'])) {

            if (!is_string($data['description'])) {
                $errors['description'] = 'Description must be text.';
            } elseif (strlen($data['description']) > 65535) {
                $errors['description'] = 'Description is too long.';
            }
        }

        return $errors;
    }
}