<?php

// ==========================================
// TASTEORA AI RATING AND REVIEW VALIDATOR
// ==========================================

class RatingReviewValidator
{
    private const MAX_ID = 2147483647;

    private const MIN_RATING = 1;

    private const MAX_RATING = 5;

    private const MAX_REVIEW_LENGTH = 2000;

    // ======================================
    // VALIDATE COMPLETE RECORD
    // ======================================

    public static function validate(
        array $data
    ): array {

        $errors = [];

        $allowedFields = [
            'user_id',
            'recipe_id',
            'rating',
            'review'
        ];

        foreach ($data as $field => $value) {

            if (!in_array(
                $field,
                $allowedFields,
                true
            )) {

                $errors[$field] =
                    'Unsupported field: ' . $field;
            }
        }

        $userError = self::validateUserId(
            $data['user_id'] ?? null
        );

        if ($userError !== null) {
            $errors['user_id'] = $userError;
        }

        $recipeError = self::validateRecipeId(
            $data['recipe_id'] ?? null
        );

        if ($recipeError !== null) {
            $errors['recipe_id'] = $recipeError;
        }

        $ratingError = self::validateRating(
            $data['rating'] ?? null
        );

        if ($ratingError !== null) {
            $errors['rating'] = $ratingError;
        }

        $reviewError = self::validateReview(
            $data['review'] ?? null
        );

        if ($reviewError !== null) {
            $errors['review'] = $reviewError;
        }

        return $errors;
    }

    // ======================================
    // VALIDATE PARTIAL UPDATE
    // ======================================

    public static function validateUpdate(
        array $data
    ): array {

        $errors = [];

        if ($data === []) {

            return [
                '_request' =>
                    'At least one update field is required.'
            ];
        }

        $allowedFields = [
            'rating',
            'review'
        ];

        foreach ($data as $field => $value) {

            if (!in_array(
                $field,
                $allowedFields,
                true
            )) {

                $errors[$field] =
                    'Field cannot be updated: ' . $field;
            }
        }

        if (array_key_exists('rating', $data)) {

            $error = self::validateRating(
                $data['rating']
            );

            if ($error !== null) {
                $errors['rating'] = $error;
            }
        }

        if (array_key_exists('review', $data)) {

            $error = self::validateReview(
                $data['review']
            );

            if ($error !== null) {
                $errors['review'] = $error;
            }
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

            return 'User ID must be a valid '
                . 'positive integer.';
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

            return 'Recipe ID must be a valid '
                . 'positive integer.';
        }

        return null;
    }

    // ======================================
    // VALIDATE RATING REVIEW ID
    // ======================================

    public static function validateRatingReviewId(
        mixed $ratingReviewId
    ): ?string {

        if (!self::isValidId($ratingReviewId)) {

            return 'Rating review ID must be a '
                . 'valid positive integer.';
        }

        return null;
    }

    // ======================================
    // COMMON ID VALIDATION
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
            preg_match(
                '/^[1-9][0-9]*$/D',
                $value
            ) !== 1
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

    // ======================================
    // VALIDATE STAR RATING
    // ======================================

    public static function validateRating(
        mixed $rating
    ): ?string {

        if (
            !is_int($rating) &&
            !is_string($rating)
        ) {

            return 'Rating must be an integer '
                . 'between 1 and 5.';
        }

        if (
            is_string($rating) &&
            preg_match('/^[1-5]$/D', $rating) !== 1
        ) {

            return 'Rating must be an integer '
                . 'between 1 and 5.';
        }

        $rating = (int) $rating;

        if (
            $rating < self::MIN_RATING ||
            $rating > self::MAX_RATING
        ) {

            return 'Rating must be between '
                . '1 and 5.';
        }

        return null;
    }

    // ======================================
    // VALIDATE WRITTEN REVIEW
    // ======================================

    public static function validateReview(
        mixed $review
    ): ?string {

        if ($review === null) {
            return null;
        }

        if (!is_string($review)) {
            return 'Review must be text.';
        }

        if (!mb_check_encoding($review, 'UTF-8')) {

            return 'Review contains invalid '
                . 'UTF-8 characters.';
        }

        if (
            preg_match(
                '/[\x00-\x08\x0B\x0C\x0E-\x1F'
                . '\x7F\x{0080}-\x{009F}]/u',
                $review
            ) === 1
        ) {

            return 'Review contains unsupported '
                . 'control characters.';
        }

        if (
            mb_strlen($review, 'UTF-8')
                > self::MAX_REVIEW_LENGTH
        ) {

            return 'Review cannot exceed '
                . self::MAX_REVIEW_LENGTH
                . ' characters.';
        }

        return null;
    }

    // ======================================
    // NORMALISE RATING
    // ======================================

    public static function normaliseRating(
        mixed $rating
    ): int {

        $error = self::validateRating($rating);

        if ($error !== null) {

            throw new InvalidArgumentException(
                $error
            );
        }

        return (int) $rating;
    }

    // ======================================
    // NORMALISE WRITTEN REVIEW
    // ======================================

    public static function normaliseReview(
        mixed $review
    ): ?string {

        $error = self::validateReview($review);

        if ($error !== null) {

            throw new InvalidArgumentException(
                $error
            );
        }

        if ($review === null) {
            return null;
        }

        $review = str_replace(
            ["\r\n", "\r"],
            "\n",
            $review
        );

        $review = preg_replace(
            '/^\s+|\s+$/u',
            '',
            $review
        );

        if ($review === null) {

            throw new RuntimeException(
                'Unable to normalise review.'
            );
        }

        return $review === ''
            ? null
            : $review;
    }

    // ======================================
    // GET VALIDATION LIMITS
    // ======================================

    public static function getLimits(): array
    {
        return [
            'min_id' => 1,
            'max_id' => self::MAX_ID,
            'min_rating' => self::MIN_RATING,
            'max_rating' => self::MAX_RATING,
            'max_review_length' =>
                self::MAX_REVIEW_LENGTH
        ];
    }
}