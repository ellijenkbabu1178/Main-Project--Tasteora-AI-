<?php

declare(strict_types=1);

require_once __DIR__ .
    '/../core/Request.php';

require_once __DIR__ .
    '/../core/Response.php';

require_once __DIR__ .
    '/../core/ErrorHandler.php';

require_once __DIR__ .
    '/../../services/RatingReviewService.php';

require_once __DIR__ .
    '/../../validators/RatingReviewValidator.php';

require_once __DIR__ .
    '/../../middleware/AuthMiddleware.php';

require_once __DIR__ .
    '/../../models/Recipe.php';

require_once __DIR__ .
    '/../../models/RatingReview.php';

final class RatingReviewController
{
    private const SORT_OPTIONS = [

        'newest',
        'oldest',
        'highest',
        'lowest'
    ];

    /*
    |--------------------------------------------------------------------------
    | Authentication and permissions
    |--------------------------------------------------------------------------
    */

    private static function requireUser(): array
    {
        $user = AuthMiddleware::requireLogin();

        AuthMiddleware::requirePermission(
            'rating.create'
        );

        return $user;
    }

    private static function requirePublicAccess(): void
    {
        AuthMiddleware::requirePermission(
            'recipe.view'
        );
    }

    private static function requireAdmin(): void
    {
        AuthMiddleware::requireAdmin();

        AuthMiddleware::requirePermission(
            'admin.dashboard'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Validate query parameters
    |--------------------------------------------------------------------------
    */

    private static function validateQuery(
        Request $request,
        array $allowed = []
    ): void {

        $unknown = array_diff(

            array_keys(
                $request->getQueryParameters()
            ),

            $allowed
        );

        if ($unknown !== []) {

            throw new ApiException(

                'Unsupported query parameters.',

                422,

                [
                    'query' => array_values($unknown)
                ]
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Validate request body
    |--------------------------------------------------------------------------
    */

    private static function validateBody(
        Request $request,
        array $allowed,
        array $required = []
    ): array {

        $data = $request->getJsonBody();

        $errors = [];

        foreach ($data as $field => $value) {

            if (!in_array($field, $allowed, true)) {

                $errors[$field] =
                    'Unsupported request field.';
            }
        }

        foreach ($required as $field) {

            if (!array_key_exists($field, $data)) {

                $errors[$field] =
                    'This field is required.';
            }
        }

        if ($errors !== []) {

            throw new ApiException(

                'Request validation failed.',

                422,

                $errors
            );
        }

        return $data;
    }

    /*
    |--------------------------------------------------------------------------
    | Validate identifiers
    |--------------------------------------------------------------------------
    */

    private static function validateRecipeId(
        mixed $value
    ): int {

        $error = RatingReviewValidator
            ::validateRecipeId($value);

        if ($error !== null) {

            throw new ApiException(

                'Invalid recipe ID.',

                422,

                ['recipe_id' => $error]
            );
        }

        return (int) $value;
    }

    private static function validateRatingId(
        mixed $value
    ): int {

        $error = RatingReviewValidator
            ::validateRatingReviewId($value);

        if ($error !== null) {

            throw new ApiException(

                'Invalid rating ID.',

                422,

                ['rating_review_id' => $error]
            );
        }

        return (int) $value;
    }

    private static function getRecipeId(
        array $parameters
    ): int {

        return self::validateRecipeId(
            $parameters['id'] ?? null
        );
    }

    private static function getRatingId(
        array $parameters
    ): int {

        return self::validateRatingId(
            $parameters['id'] ?? null
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Verify recipe existence
    |--------------------------------------------------------------------------
    */

    private static function requireRecipe(
        int $recipeId
    ): void {

        $recipe = (new Recipe())
            ->getById($recipeId);

        if ($recipe === null) {

            throw new ApiException(

                'Recipe not found.',

                404
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Verify rating ownership
    |--------------------------------------------------------------------------
    */

    private static function requireOwnedRating(
        int $ratingId,
        int $userId
    ): array {

        $rating = (new RatingReview())
            ->getById($ratingId);

        if (
            $rating === null ||
            (int) $rating['user_id'] !== $userId
        ) {

            throw new ApiException(

                'Rating not found.',

                404
            );
        }

        return $rating;
    }

    /*
    |--------------------------------------------------------------------------
    | Validate rating and review content
    |--------------------------------------------------------------------------
    */

    private static function validateRatingContent(
        array $data
    ): array {

        $errors = [];

        if (array_key_exists('rating', $data)) {

            $error = RatingReviewValidator
                ::validateRating($data['rating']);

            if ($error !== null) {

                $errors['rating'] = $error;

            } else {

                $data['rating'] =
                    RatingReviewValidator
                    ::normaliseRating(
                        $data['rating']
                    );
            }
        }

        if (array_key_exists('review', $data)) {

            $error = RatingReviewValidator
                ::validateReview($data['review']);

            if ($error !== null) {

                $errors['review'] = $error;

            } else {

                $data['review'] =
                    RatingReviewValidator
                    ::normaliseReview(
                        $data['review']
                    );
            }
        }

        if ($errors !== []) {

            throw new ApiException(

                'Rating validation failed.',

                422,

                $errors
            );
        }

        return $data;
    }

    /*
    |--------------------------------------------------------------------------
    | Pagination and sorting
    |--------------------------------------------------------------------------
    */

    private static function getSort(
        Request $request
    ): string {

        $sort = $request->getQuery(
            'sort',
            'newest'
        );

        if (
            !is_string($sort) ||
            !in_array(
                $sort,
                self::SORT_OPTIONS,
                true
            )
        ) {

            throw new ApiException(

                'Invalid sorting option.',

                422,

                [
                    'sort' => self::SORT_OPTIONS
                ]
            );
        }

        return $sort;
    }

    private static function getRatingFilter(
        Request $request
    ): ?int {

        if (!$request->hasQuery('rating')) {

            return null;
        }

        return $request->getQueryInteger(

            'rating',

            5,

            1,

            5
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 1. Create rating
    |--------------------------------------------------------------------------
    |
    | POST /ratings
    |
    */

    public static function store(
        Request $request,
        array $parameters = []
    ): void {

        $user = self::requireUser();

        self::validateQuery($request);

        $data = self::validateBody(

            $request,

            [
                'recipe_id',
                'rating',
                'review'
            ],

            [
                'recipe_id',
                'rating'
            ]
        );

        $data['recipe_id'] =
            self::validateRecipeId(
                $data['recipe_id']
            );

        $data = self::validateRatingContent(
            $data
        );

        self::requireRecipe(
            $data['recipe_id']
        );

        $model = new RatingReview();

        $existing = $model->getByUserAndRecipe(

            (int) $user['id'],

            $data['recipe_id']
        );

        if ($existing !== null) {

            throw new ApiException(

                'You have already rated this recipe.',

                409
            );
        }

        $service = new RatingReviewService();

        $result = $service->createRating(
            $data
        );

        Response::created(

            $result,

            'Rating created successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 2. Update rating
    |--------------------------------------------------------------------------
    |
    | PATCH /ratings/{id}
    |
    */

    public static function update(
        Request $request,
        array $parameters = []
    ): void {

        $user = self::requireUser();

        self::validateQuery($request);

        $ratingId = self::getRatingId(
            $parameters
        );

        self::requireOwnedRating(

            $ratingId,

            (int) $user['id']
        );

        $data = self::validateBody(

            $request,

            [
                'rating',
                'review'
            ]
        );

        if ($data === []) {

            throw new ApiException(

                'At least one update field is required.',

                422
            );
        }

        $data = self::validateRatingContent(
            $data
        );

        $data['rating_review_id'] = $ratingId;

        $service = new RatingReviewService();

        $result = $service->updateRating(
            $data
        );

        Response::success(

            $result,

            'Rating updated successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 3. Delete rating
    |--------------------------------------------------------------------------
    |
    | DELETE /ratings/{id}
    |
    */

    public static function destroy(
        Request $request,
        array $parameters = []
    ): void {

        $user = self::requireUser();

        self::validateQuery($request);

        self::validateBody(
            $request,
            []
        );

        $ratingId = self::getRatingId(
            $parameters
        );

        self::requireOwnedRating(

            $ratingId,

            (int) $user['id']
        );

        $service = new RatingReviewService();

        $result = $service->deleteRating([

            'rating_review_id' => $ratingId
        ]);

        Response::success(

            $result,

            'Rating deleted successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 4. Retrieve own rating for a recipe
    |--------------------------------------------------------------------------
    |
    | GET /recipes/{id}/ratings/me
    |
    */

    public static function myRating(
        Request $request,
        array $parameters = []
    ): void {

        self::requireUser();

        self::validateQuery($request);

        $recipeId = self::getRecipeId(
            $parameters
        );

        self::requireRecipe($recipeId);

        $service = new RatingReviewService();

        $result = $service->getMyRating($recipeId);

        Response::success(

            [
                'recipe_id' => $recipeId,
                'rating' => $result
            ],

            'Personal rating retrieved.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 5. Check personal rating status
    |--------------------------------------------------------------------------
    |
    | GET /recipes/{id}/ratings/status
    |
    */

    public static function status(
        Request $request,
        array $parameters = []
    ): void {

        self::requireUser();

        self::validateQuery($request);

        $recipeId = self::getRecipeId(
            $parameters
        );

        self::requireRecipe($recipeId);

        $service = new RatingReviewService();

        $hasRated = $service->hasRated($recipeId);

        Response::success(

            [
                'recipe_id' => $recipeId,

                'has_rated' => $hasRated
            ],

            'Rating status retrieved.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 6. Personal rating history
    |--------------------------------------------------------------------------
    |
    | GET /ratings/me
    |
    */

    public static function myRatings(
        Request $request,
        array $parameters = []
    ): void {

        self::requireUser();

        self::validateQuery(

            $request,

            [
                'page',
                'limit',
                'sort'
            ]
        );

        $pagination = $request->getPagination();

        $sort = self::getSort($request);

        $service = new RatingReviewService();

        $result = $service->getMyRatings($pagination['page'], $pagination['limit'], $sort);

        Response::success(

            $result,

            'Personal ratings retrieved.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 7. Personal rating count
    |--------------------------------------------------------------------------
    |
    | GET /ratings/me/count
    |
    */

    public static function myCount(
        Request $request,
        array $parameters = []
    ): void {

        self::requireUser();

        self::validateQuery($request);

        $service = new RatingReviewService();

        $count = $service->getMyRatingCount();

        Response::success(

            [
                'total_ratings' => $count
            ],

            'Personal rating count retrieved.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 8. Public recipe reviews
    |--------------------------------------------------------------------------
    |
    | GET /recipes/{id}/reviews
    |
    */

    public static function reviews(
        Request $request,
        array $parameters = []
    ): void {

        self::requirePublicAccess();

        self::validateQuery(

            $request,

            [
                'page',
                'limit',
                'sort',
                'rating',
                'written_only'
            ]
        );

        $recipeId = self::getRecipeId(
            $parameters
        );

        self::requireRecipe($recipeId);

        $pagination = $request->getPagination();

        $sort = self::getSort($request);

        $ratingFilter = self::getRatingFilter(
            $request
        );

        $writtenOnly = $request->getQueryBoolean(

            'written_only',

            false
        );

        $service = new RatingReviewService();

        $result = $service->getRecipeReviews($recipeId, $pagination['page'], $pagination['limit'], $sort, $ratingFilter, $writtenOnly);

        Response::success(

            $result,

            'Recipe reviews retrieved.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 9. Recent written reviews
    |--------------------------------------------------------------------------
    |
    | GET /reviews/recent
    |
    */

    public static function recent(
        Request $request,
        array $parameters = []
    ): void {

        self::requirePublicAccess();

        self::validateQuery(
            $request,
            ['limit']
        );

        $limit = $request->getQueryInteger(

            'limit',

            10,

            1,

            100
        );

        $service = new RatingReviewService();

        $result = $service->getRecentReviews($limit);

        Response::success(

            $result,

            'Recent reviews retrieved.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 10. Recipe rating statistics
    |--------------------------------------------------------------------------
    |
    | GET /recipes/{id}/ratings/statistics
    |
    */

    public static function statistics(
        Request $request,
        array $parameters = []
    ): void {

        self::requirePublicAccess();

        self::validateQuery($request);

        $recipeId = self::getRecipeId(
            $parameters
        );

        self::requireRecipe($recipeId);

        $service = new RatingReviewService();

        $result = $service->getRecipeStatistics($recipeId);

        Response::success(

            $result,

            'Recipe rating statistics retrieved.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 11. Highest-rated recipes
    |--------------------------------------------------------------------------
    |
    | GET /recipes/highest-rated
    |
    */

    public static function highestRated(
        Request $request,
        array $parameters = []
    ): void {

        self::requirePublicAccess();

        self::validateQuery(

            $request,

            [
                'limit',
                'minimum_ratings'
            ]
        );

        $limit = $request->getQueryInteger(

            'limit',

            10,

            1,

            100
        );

        $minimumRatings =
            $request->getQueryInteger(

                'minimum_ratings',

                3,

                1,

                2147483647
            );

        $service = new RatingReviewService();

        $result = $service->getHighestRatedRecipes($limit, $minimumRatings);

        Response::success(

            $result,

            'Highest-rated recipes retrieved.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 12. Most-rated recipes
    |--------------------------------------------------------------------------
    |
    | GET /recipes/most-rated
    |
    */

    public static function mostRated(
        Request $request,
        array $parameters = []
    ): void {

        self::requirePublicAccess();

        self::validateQuery(

            $request,

            [
                'limit',
                'minimum_ratings'
            ]
        );

        $limit = $request->getQueryInteger(

            'limit',

            10,

            1,

            100
        );

        $minimumRatings =
            $request->getQueryInteger(

                'minimum_ratings',

                1,

                1,

                2147483647
            );

        $service = new RatingReviewService();

        $result = $service->getMostRatedRecipes($limit, $minimumRatings);

        Response::success(

            $result,

            'Most-rated recipes retrieved.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 13. Unrated recipes
    |--------------------------------------------------------------------------
    |
    | GET /recipes/unrated
    |
    */

    public static function unrated(
        Request $request,
        array $parameters = []
    ): void {

        self::requirePublicAccess();

        self::validateQuery(
            $request,
            ['limit']
        );

        $limit = $request->getQueryInteger(

            'limit',

            10,

            1,

            100
        );

        $service = new RatingReviewService();

        $result = $service->getUnratedRecipes($limit);

        Response::success(

            $result,

            'Unrated recipes retrieved.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 14. Administrator rating analytics
    |--------------------------------------------------------------------------
    |
    | GET /admin/ratings/statistics
    |
    */

    public static function globalStatistics(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAdmin();

        self::validateQuery($request);

        $service = new RatingReviewService();

        $result = $service->getGlobalStatistics();

        Response::success(

            $result,

            'Global rating statistics retrieved.'
        );
    }
}
