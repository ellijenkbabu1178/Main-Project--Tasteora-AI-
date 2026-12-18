<?php

declare(strict_types=1);

class RecipeSubmissionValidator
{
    private const ALLOWED_FIELDS = [
        'user_id',
        'title',
        'description',
        'ingredients',
        'instructions',
        'prep_time',
        'cooking_time',
        'servings',
        'difficulty',
        'region',
        'category',
        'dietary_type',
        'image'
    ];

    private const DIFFICULTIES = [
        'Easy',
        'Medium',
        'Hard'
    ];

    private const DIETARY_TYPES = [
        'Vegetarian',
        'Non-Vegetarian',
        'Vegan'
    ];

    private const MAX_INGREDIENTS = 100;

    // Validate complete submission

    public static function validate(array $data): array
    {
        $errors = [];

        foreach ($data as $field => $value) {
            if (!in_array($field, self::ALLOWED_FIELDS, true)) {
                $errors[$field] = "Unsupported field: $field";
            }
        }

        $requiredFields = [
            'user_id',
            'title',
            'ingredients',
            'instructions'
        ];

        foreach ($requiredFields as $field) {
            if (!array_key_exists($field, $data)) {
                $errors[$field] = "$field is required.";
            }
        }

        foreach (self::ALLOWED_FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $error = self::validateField(
                    $field,
                    $data[$field]
                );

                if ($error !== null) {
                    $errors[$field] = $error;
                }
            }
        }

        return $errors;
    }

    // Validate individual field

    private static function validateField(
        string $field,
        mixed $value
    ): ?string {
        return match ($field) {

            'user_id' => self::validateUserId($value),

            'title' => self::validateText(
                $value, 'Title', 2, 200, true
            ),

            'description' => self::validateText(
                $value, 'Description', 0, 5000, false
            ),

            'ingredients' => self::validateIngredients($value),

            'instructions' => self::validateText(
                $value, 'Instructions', 1, 20000, true
            ),

            'prep_time' => self::validateInteger(
                $value, 'Preparation time', 0, 1440
            ),

            'cooking_time' => self::validateInteger(
                $value, 'Cooking time', 0, 1440
            ),

            'servings' => self::validateInteger(
                $value, 'Servings', 1, 100
            ),

            'difficulty' => self::validateDifficulty($value),

            'region' => self::validateText(
                $value, 'Region', 0, 100, false
            ),

            'category' => self::validateText(
                $value, 'Category', 0, 100, false
            ),

            'dietary_type' => self::validateDietaryType($value),

            'image' => self::validateImage($value),

            default => 'Unsupported field.'
        };
    }

    // Validate user ID

    public static function validateUserId(
        mixed $value
    ): ?string {
        return self::validateId($value, 'User ID');
    }

    // Validate submission ID

    public static function validateSubmissionId(
        mixed $value
    ): ?string {
        return self::validateId($value, 'Submission ID');
    }

    // Common ID validation

    private static function validateId(
        mixed $value,
        string $label
    ): ?string {

        if (!is_int($value) && !is_string($value)) {
            return "$label must be a positive integer.";
        }

        if (
            is_string($value) &&
            !preg_match('/^[1-9][0-9]*$/D', $value)
        ) {
            return "$label must be a positive integer.";
        }

        $id = filter_var(
            $value,
            FILTER_VALIDATE_INT,
            [
                'options' => [
                    'min_range' => 1,
                    'max_range' => 2147483647
                ]
            ]
        );

        if ($id === false) {
            return "$label is invalid.";
        }

        return null;
    }

    // Validate text fields

    private static function validateText(
        mixed $value,
        string $label,
        int $minimum,
        int $maximum,
        bool $required
    ): ?string {

        if ($value === null) {
            return $required
                ? "$label is required."
                : null;
        }

        if (!is_string($value)) {
            return "$label must be a string.";
        }

        if (!mb_check_encoding($value, 'UTF-8')) {
            return "$label contains invalid UTF-8.";
        }

        if (
            preg_match(
                '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\x9F]/u',
                $value
            )
        ) {
            return "$label contains invalid control characters.";
        }

        $value = self::normaliseText($value);

        if ($value === '') {
            return $required
                ? "$label cannot be empty."
                : null;
        }

        $length = mb_strlen($value, 'UTF-8');

        if ($length < $minimum) {
            return "$label must contain at least $minimum characters.";
        }

        if ($length > $maximum) {
            return "$label cannot exceed $maximum characters.";
        }

        return null;
    }

    // Validate numeric fields

    private static function validateInteger(
        mixed $value,
        string $label,
        int $minimum,
        int $maximum
    ): ?string {

        if ($value === null) {
            return null;
        }

        if (!is_int($value) && !is_string($value)) {
            return "$label must be an integer.";
        }

        if (
            is_string($value) &&
            !preg_match('/^(0|[1-9][0-9]*)$/D', $value)
        ) {
            return "$label must be an integer.";
        }

        $number = filter_var(
            $value,
            FILTER_VALIDATE_INT,
            [
                'options' => [
                    'min_range' => $minimum,
                    'max_range' => $maximum
                ]
            ]
        );

        if ($number === false) {
            return "$label must be between $minimum and $maximum.";
        }

        return null;
    }

    // Validate difficulty

    public static function validateDifficulty(
        mixed $value
    ): ?string {

        if ($value === null) {
            return null;
        }

        if (
            !is_string($value) ||
            !in_array($value, self::DIFFICULTIES, true)
        ) {
            return 'Difficulty must be Easy, Medium or Hard.';
        }

        return null;
    }

    // Validate dietary type

    public static function validateDietaryType(
        mixed $value
    ): ?string {

        if ($value === null) {
            return null;
        }

        if (
            !is_string($value) ||
            !in_array($value, self::DIETARY_TYPES, true)
        ) {
            return 'Invalid dietary type.';
        }

        return null;
    }

    // Validate structured ingredients

    public static function validateIngredients(
        mixed $ingredients
    ): ?string {

        if (
            !is_array($ingredients) ||
            !array_is_list($ingredients)
        ) {
            return 'Ingredients must be a list.';
        }

        if (count($ingredients) === 0) {
            return 'At least one ingredient is required.';
        }

        if (count($ingredients) > self::MAX_INGREDIENTS) {
            return 'Maximum 100 ingredients are allowed.';
        }

        $seen = [];

        foreach ($ingredients as $index => $ingredient) {

            $position = $index + 1;

            if (!is_array($ingredient)) {
                return "Ingredient $position must be an object.";
            }

            $allowed = ['name', 'quantity', 'unit'];

            foreach ($ingredient as $field => $value) {
                if (!in_array($field, $allowed, true)) {
                    return "Unsupported field in ingredient $position.";
                }
            }

            $error = self::validateText(
                $ingredient['name'] ?? null,
                "Ingredient $position name",
                1,
                150,
                true
            );

            if ($error !== null) {
                return $error;
            }

            $error = self::validateText(
                $ingredient['quantity'] ?? null,
                "Ingredient $position quantity",
                1,
                50,
                true
            );

            if ($error !== null) {
                return $error;
            }

            $error = self::validateText(
                $ingredient['unit'] ?? null,
                "Ingredient $position unit",
                0,
                50,
                false
            );

            if ($error !== null) {
                return $error;
            }

            $name = mb_strtolower(
                self::normaliseText($ingredient['name']),
                'UTF-8'
            );

            if (isset($seen[$name])) {
                return "Duplicate ingredient: $name";
            }

            $seen[$name] = true;
        }

        $json = json_encode(
            $ingredients,
            JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES
        );

        if ($json === false || strlen($json) > 65535) {
            return 'Ingredient data exceeds the storage limit.';
        }

        return null;
    }

    // Validate image filename

    public static function validateImage(
        mixed $value
    ): ?string {

        if ($value === null || $value === '') {
            return null;
        }

        if (!is_string($value)) {
            return 'Image must be a filename.';
        }

        if (strlen($value) > 255) {
            return 'Image filename is too long.';
        }

        if (
            !preg_match(
                '/^[a-zA-Z0-9][a-zA-Z0-9_-]*\.(jpg|jpeg|png|webp)$/iD',
                $value
            )
        ) {
            return 'Invalid image filename or extension.';
        }

        return null;
    }

    // Normalise text

    private static function normaliseText(
        string $value
    ): string {

        $value = str_replace(
            ["\r\n", "\r"],
            "\n",
            $value
        );

        return preg_replace(
            '/^\s+|\s+$/u',
            '',
            $value
        ) ?? trim($value);
    }

    // Normalise complete submission

    public static function normalise(
        array $data
    ): array {

        $errors = self::validate($data);

        if (!empty($errors)) {
            throw new InvalidArgumentException(
                implode(' ', $errors)
            );
        }

        $result = [];

        foreach ($data as $field => $value) {

            if ($field === 'ingredients') {

                $result[$field] = [];

                foreach ($value as $ingredient) {

                    $unit = isset($ingredient['unit'])
                        ? self::normaliseText($ingredient['unit'])
                        : null;

                    $result[$field][] = [
                        'name' => self::normaliseText(
                            $ingredient['name']
                        ),
                        'quantity' => self::normaliseText(
                            $ingredient['quantity']
                        ),
                        'unit' => $unit === '' ? null : $unit
                    ];
                }

            } elseif (
                in_array(
                    $field,
                    [
                        'user_id',
                        'prep_time',
                        'cooking_time',
                        'servings'
                    ],
                    true
                )
            ) {

                $result[$field] = $value === null
                    ? null
                    : (int) $value;

            } elseif (is_string($value)) {

                $value = self::normaliseText($value);

                $result[$field] = $value === ''
                    ? null
                    : $value;

            } else {

                $result[$field] = $value;
            }
        }

        $result['difficulty'] =
            $result['difficulty'] ?? 'Easy';

        return $result;
    }

    // Validate pending submission updates

    public static function validateUpdate(
        array $changes
    ): array {

        if (empty($changes)) {
            return [
                'changes' => 'At least one change is required.'
            ];
        }

        $errors = [];

        foreach ($changes as $field => $value) {

            if (
                $field === 'user_id' ||
                !in_array($field, self::ALLOWED_FIELDS, true)
            ) {
                $errors[$field] =
                    "Field cannot be updated: $field";

                continue;
            }

            $error = self::validateField($field, $value);

            if ($error !== null) {
                $errors[$field] = $error;
            }
        }

        return $errors;
    }

    // Validate administrator rejection reason

    public static function validateRejectionReason(
        mixed $reason
    ): ?string {

        return self::validateText(
            $reason,
            'Rejection reason',
            5,
            2000,
            true
        );
    }

    // Validate moderation status filters

    public static function validateStatus(
        mixed $status
    ): ?string {

        if (
            !is_string($status) ||
            !in_array(
                $status,
                ['Pending', 'Approved', 'Rejected'],
                true
            )
        ) {
            return 'Invalid submission status.';
        }

        return null;
    }

    // Return validation limits

    public static function getLimits(): array
    {
        return [
            'title_max_length' => 200,
            'description_max_length' => 5000,
            'instructions_max_length' => 20000,
            'maximum_ingredients' => self::MAX_INGREDIENTS,
            'maximum_prep_time' => 1440,
            'maximum_cooking_time' => 1440,
            'maximum_servings' => 100,
            'rejection_reason_max_length' => 2000,
            'difficulties' => self::DIFFICULTIES,
            'dietary_types' => self::DIETARY_TYPES
        ];
    }
}
