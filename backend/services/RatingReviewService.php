<?php

require_once __DIR__ . '/../models/RatingReview.php';
require_once __DIR__ . '/../models/RatingStatistics.php';
require_once __DIR__ . '/../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../validators/RatingReviewValidator.php';

class RatingReviewService
{
    private RatingReview $ratingModel;
    private RatingStatistics $statistics;

    // ======================================
    // CONSTRUCTOR
    // ======================================

    public function __construct()
    {
        $this->ratingModel = new RatingReview();

        $this->statistics = new RatingStatistics();
    }

    // ======================================
    // GET AUTHENTICATED USER
    // ======================================

    private function getAuthorisedUserId(): int
    {
        $user = AuthMiddleware::requireLogin();

        AuthMiddleware::requirePermission(
            'rating.create'
        );

        return (int) $user['id'];
    }

    // ======================================
    // VALIDATE ALLOWED REQUEST FIELDS
    // ======================================

    private function validateFields(
        array $data,
        array $allowedFields
    ): void {

        foreach (array_keys($data) as $field) {

            if (!in_array(
                $field,
                $allowedFields,
                true
            )) {

                throw new InvalidArgumentException(
                    'Unsupported request field: ' . $field
                );
            }
        }
    }

    // ======================================
    // VALIDATE RECIPE ID
    // ======================================

    private function validateRecipeId(
        mixed $recipeId
    ): int {

        $error = RatingReviewValidator
            ::validateRecipeId($recipeId);

        if ($error !== null) {

            throw new InvalidArgumentException(
                $error
            );
        }

        return (int) $recipeId;
    }

    // ======================================
    // VALIDATE RATING REVIEW ID
    // ======================================

    private function validateRatingReviewId(
        mixed $ratingReviewId
    ): int {

        $error = RatingReviewValidator
            ::validateRatingReviewId($ratingReviewId);

        if ($error !== null) {

            throw new InvalidArgumentException(
                $error
            );
        }

        return (int) $ratingReviewId;
    }

    // ======================================
    // CREATE RATING AND REVIEW
    // ======================================

    public function createRating(
        array $data
    ): array {

        $userId = $this->getAuthorisedUserId();

        $this->validateFields(
            $data,
            [
                'recipe_id',
                'rating',
                'review'
            ]
        );

        if (array_key_exists('review', $data)) {

            AuthMiddleware::requirePermission(
                'review.create'
            );
        }

        $payload = [
            'user_id' => $userId,

            'recipe_id' =>
                $data['recipe_id'] ?? null,

            'rating' =>
                $data['rating'] ?? null,

            'review' =>
                $data['review'] ?? null
        ];

        $ratingId = $this->ratingModel->create(
            $payload
        );

        $record = $this->ratingModel->getById(
            $ratingId
        );

        if ($record === null) {

            throw new RuntimeException(
                'Created rating is no longer available.'
            );
        }

        return [
            'action' => 'created',

            'message' =>
                'Rating submitted successfully.',

            'rating' => $record,

            'statistics' =>
                $this->statistics->getRecipeStatistics(
                    $record['recipe_id']
                )
        ];
    }

    // ======================================
    // UPDATE OWN RATING
    // ======================================

    public function updateRating(
        array $data
    ): array {

        $userId = $this->getAuthorisedUserId();

        $this->validateFields(
            $data,
            [
                'rating_review_id',
                'rating',
                'review'
            ]
        );

        $ratingId = $this->validateRatingReviewId(
            $data['rating_review_id'] ?? null
        );

        $changes = [];

        if (array_key_exists('rating', $data)) {

            $changes['rating'] = $data['rating'];
        }

        if (array_key_exists('review', $data)) {

            AuthMiddleware::requirePermission(
                'review.create'
            );

            $changes['review'] = $data['review'];
        }

        $errors = RatingReviewValidator
            ::validateUpdate($changes);

        if ($errors !== []) {

            throw new InvalidArgumentException(
                implode(' ', $errors)
            );
        }

        $updated = $this->ratingModel->update(
            $ratingId,
            $userId,
            $changes
        );

        if (!$updated) {

            throw new AuthorizationException(
                'Rating unavailable or access denied.'
            );
        }

        $record = $this->ratingModel->getById(
            $ratingId
        );

        if (
            $record === null ||
            $record['user_id'] !== $userId
        ) {

            throw new RuntimeException(
                'Updated rating is no longer available.'
            );
        }

        return [
            'action' => 'updated',

            'message' =>
                'Rating updated successfully.',

            'rating' => $record,

            'statistics' =>
                $this->statistics->getRecipeStatistics(
                    $record['recipe_id']
                )
        ];
    }

    // ======================================
    // DELETE OWN RATING
    // ======================================

    public function deleteRating(
        array $data
    ): array {

        $userId = $this->getAuthorisedUserId();

        $this->validateFields(
            $data,
            ['rating_review_id']
        );

        $ratingId = $this->validateRatingReviewId(
            $data['rating_review_id'] ?? null
        );

        $record = $this->ratingModel->getById(
            $ratingId
        );

        if (
            $record === null ||
            $record['user_id'] !== $userId
        ) {

            throw new AuthorizationException(
                'Rating unavailable or access denied.'
            );
        }

        $deleted = $this->ratingModel->delete(
            $ratingId,
            $userId
        );

        if (!$deleted) {

            throw new AuthorizationException(
                'Rating unavailable or access denied.'
            );
        }

        return [
            'action' => 'deleted',

            'message' =>
                'Rating deleted successfully.',

            'rating_review_id' => $ratingId,

            'recipe_id' => $record['recipe_id'],

            'statistics' =>
                $this->statistics->getRecipeStatistics(
                    $record['recipe_id']
                )
        ];
    }

    // ======================================
    // GET MY RATING FOR A RECIPE
    // ======================================

    public function getMyRating(
        mixed $recipeId
    ): ?array {

        $userId = $this->getAuthorisedUserId();

        $recipeId = $this->validateRecipeId(
            $recipeId
        );

        return $this->ratingModel
            ->getByUserAndRecipe(
                $userId,
                $recipeId
            );
    }

    // ======================================
    // CHECK IF I HAVE RATED A RECIPE
    // ======================================

    public function hasRated(
        mixed $recipeId
    ): bool {

        return $this->getMyRating(
            $recipeId
        ) !== null;
    }

    // ======================================
    // GET PERSONAL RATING HISTORY
    // ======================================

    public function getMyRatings(
        mixed $page = 1,
        mixed $limit = 10,
        mixed $sort = 'newest'
    ): array {

        $userId = $this->getAuthorisedUserId();

        return $this->ratingModel->getByUserId(
            $userId,
            $page,
            $limit,
            $sort
        );
    }

    // ======================================
    // GET PERSONAL RATING COUNT
    // ======================================

    public function getMyRatingCount(): int
    {
        $userId = $this->getAuthorisedUserId();

        return $this->ratingModel->countByUser(
            $userId
        );
    }

    // ======================================
    // GET PUBLIC RECIPE REVIEWS
    // ======================================

    public function getRecipeReviews(
        mixed $recipeId,
        mixed $page = 1,
        mixed $limit = 10,
        mixed $sort = 'newest',
        mixed $ratingFilter = null,
        mixed $writtenOnly = false
    ): array {

        AuthMiddleware::requirePermission(
            'recipe.view'
        );

        return $this->ratingModel->getByRecipeId(
            $recipeId,
            $page,
            $limit,
            $sort,
            $ratingFilter,
            $writtenOnly
        );
    }

    // ======================================
    // GET RECENT PUBLIC REVIEWS
    // ======================================

    public function getRecentReviews(
        mixed $limit = 10
    ): array {

        AuthMiddleware::requirePermission(
            'recipe.view'
        );

        return $this->ratingModel->getRecentReviews(
            $limit
        );
    }

    // ======================================
    // GET PUBLIC RECIPE STATISTICS
    // ======================================

    public function getRecipeStatistics(
        mixed $recipeId
    ): ?array {

        AuthMiddleware::requirePermission(
            'recipe.view'
        );

        return $this->statistics->getRecipeStatistics(
            $recipeId
        );
    }

    // ======================================
    // GET HIGHEST-RATED RECIPES
    // ======================================

    public function getHighestRatedRecipes(
        mixed $limit = 10,
        mixed $minimumRatings = 3
    ): array {

        AuthMiddleware::requirePermission(
            'recipe.view'
        );

        return $this->statistics
            ->getHighestRatedRecipes(
                $limit,
                $minimumRatings
            );
    }

    // ======================================
    // GET MOST-RATED RECIPES
    // ======================================

    public function getMostRatedRecipes(
        mixed $limit = 10,
        mixed $minimumRatings = 1
    ): array {

        AuthMiddleware::requirePermission(
            'recipe.view'
        );

        return $this->statistics
            ->getMostRatedRecipes(
                $limit,
                $minimumRatings
            );
    }

    // ======================================
    // GET UNRATED RECIPES
    // ======================================

    public function getUnratedRecipes(
        mixed $limit = 10
    ): array {

        AuthMiddleware::requirePermission(
            'recipe.view'
        );

        return $this->statistics->getUnratedRecipes(
            $limit
        );
    }

    // ======================================
    // ADMIN GLOBAL STATISTICS
    // ======================================

    public function getGlobalStatistics(): array
    {
        AuthMiddleware::requireAdmin();

        AuthMiddleware::requirePermission(
            'admin.dashboard'
        );

        return $this->statistics->getGlobalStatistics();
    }
}