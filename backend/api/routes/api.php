<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| API Core
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/../core/Router.php';

require_once __DIR__ . '/../core/Response.php';

/*
|--------------------------------------------------------------------------
| API Middleware
|--------------------------------------------------------------------------
*/

require_once __DIR__ .
    '/../middleware/CsrfMiddleware.php';

/*
|--------------------------------------------------------------------------
| API Controllers
|--------------------------------------------------------------------------
*/

require_once __DIR__ .
    '/../controllers/AuthController.php';

require_once __DIR__ .
    '/../controllers/RecipeController.php';

require_once __DIR__ .
    '/../controllers/IngredientController.php';

require_once __DIR__ .
    '/../controllers/RecipeIngredientController.php';

require_once __DIR__ .
    '/../controllers/RecipeSearchController.php';

require_once __DIR__ .
    '/../controllers/FavouriteController.php';

require_once __DIR__ .
    '/../controllers/RatingReviewController.php';

/*
|--------------------------------------------------------------------------
| Register API Routes
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/../controllers/AdminModerationController.php';
require_once __DIR__ . '/../controllers/AdminAnalyticsController.php';

function registerApiRoutes(Router $router): void
{
    // Administrator moderation and analytics
    $router->get('/admin/submissions', [AdminModerationController::class, 'index']);
    $router->get('/admin/submissions/pending', [AdminModerationController::class, 'pending']);
    $router->get('/admin/submissions/approved', [AdminModerationController::class, 'approved']);
    $router->get('/admin/submissions/rejected', [AdminModerationController::class, 'rejected']);
    $router->get('/admin/submissions/{id}', [AdminModerationController::class, 'show']);
    $router->get('/admin/submissions/{id}/options', [AdminModerationController::class, 'options']);
    $router->get('/admin/submissions/{id}/approval-preview', [AdminModerationController::class, 'approvalPreview']);
    $router->post('/admin/submissions/{id}/approve', [AdminModerationController::class, 'approve']);
    $router->post('/admin/submissions/{id}/reject', [AdminModerationController::class, 'reject']);
    $router->get('/admin/contributors/{id}/submissions', [AdminModerationController::class, 'contributorSubmissions']);
    $router->get('/admin/contributors/{id}/summary', [AdminModerationController::class, 'contributorSummary']);
    $router->get('/admin/contributors/{id}/statistics', [AdminAnalyticsController::class, 'contributorStatistics']);
    $router->get('/admin/dashboard', [AdminAnalyticsController::class, 'dashboard']);
    $router->get('/admin/analytics', [AdminAnalyticsController::class, 'analytics']);
    $router->get('/admin/analytics/moderation-time', [AdminAnalyticsController::class, 'moderationTime']);
    $router->get('/admin/analytics/top-contributors', [AdminAnalyticsController::class, 'topContributors']);
    $router->get('/admin/analytics/regions', [AdminAnalyticsController::class, 'regions']);
    $router->get('/admin/analytics/categories', [AdminAnalyticsController::class, 'categories']);
    $router->get('/admin/analytics/dietary-types', [AdminAnalyticsController::class, 'dietaryTypes']);
    $router->get('/admin/analytics/difficulties', [AdminAnalyticsController::class, 'difficulties']);
    $router->get('/admin/analytics/monthly-trends', [AdminAnalyticsController::class, 'monthlyTrends']);
    $router->get('/admin/analytics/reviewers', [AdminAnalyticsController::class, 'reviewers']);

    /*
    |--------------------------------------------------------------------------
    | 1. System Routes
    |--------------------------------------------------------------------------
    */

    $router->get(
        '/',
        static function (): void {

            Response::success([
                'application' => 'Tasteora AI',
                'version' => '1.0',
                'status' => 'online'
            ]);
        }
    );

    $router->get(
        '/health',
        static function (): void {

            Response::success([
                'status' => 'healthy',
                'timestamp' => date(DATE_ATOM)
            ]);
        }
    );

    $router->get(
        '/csrf-token',
        static function (): void {

            Response::success([
                'csrf_token' =>
                    CsrfMiddleware::getToken(),

                'header_name' =>
                    'X-CSRF-Token'
            ]);
        }
    );

    /*
    |--------------------------------------------------------------------------
    | 2. Authentication Routes
    |--------------------------------------------------------------------------
    */

    $router->post(
        '/auth/register',
        [AuthController::class, 'register']
    );

    $router->post(
        '/auth/login',
        [AuthController::class, 'login']
    );

    $router->post(
        '/auth/logout',
        [AuthController::class, 'logout']
    );

    $router->get(
        '/auth/me',
        [AuthController::class, 'me']
    );

    $router->get(
        '/auth/status',
        [AuthController::class, 'status']
    );

    $router->get(
        '/profile',
        [AuthController::class, 'getProfile']
    );

    $router->patch(
        '/profile',
        [AuthController::class, 'updateProfile']
    );

    $router->post(
        '/auth/change-password',
        [AuthController::class, 'changePassword']
    );

    /*
    |--------------------------------------------------------------------------
    | 3. Advanced Recipe Search Routes
    |--------------------------------------------------------------------------
    */

    $router->get(
        '/recipes/search',
        [RecipeSearchController::class, 'search']
    );

    $router->get(
        '/recipes/filters',
        [RecipeSearchController::class, 'filters']
    );

    $router->get(
        '/recipes/categories',
        [RecipeSearchController::class, 'categories']
    );

    $router->get(
        '/recipes/regions',
        [RecipeSearchController::class, 'regions']
    );

    $router->get(
        '/recipes/suggestions',
        [RecipeSearchController::class, 'suggestions']
    );

    /*
    |--------------------------------------------------------------------------
    | 4. Public Recipe Ranking Routes
    |--------------------------------------------------------------------------
    */

    $router->get(
        '/recipes/highest-rated',
        [
            RatingReviewController::class,
            'highestRated'
        ]
    );

    $router->get(
        '/recipes/most-rated',
        [
            RatingReviewController::class,
            'mostRated'
        ]
    );

    $router->get(
        '/recipes/unrated',
        [
            RatingReviewController::class,
            'unrated'
        ]
    );

    /*
    |--------------------------------------------------------------------------
    | 5. Recipe Routes
    |--------------------------------------------------------------------------
    */

    $router->get(
        '/recipes',
        [RecipeController::class, 'index']
    );

    $router->get(
        '/recipes/{id}',
        [RecipeController::class, 'show']
    );

    $router->get(
        '/recipes/{id}/ingredients',
        [RecipeController::class, 'ingredients']
    );

    $router->post(
        '/recipes',
        [RecipeController::class, 'store']
    );

    $router->patch(
        '/recipes/{id}',
        [RecipeController::class, 'update']
    );

    $router->delete(
        '/recipes/{id}',
        [RecipeController::class, 'destroy']
    );

    /*
    |--------------------------------------------------------------------------
    | 6. Ingredient Routes
    |--------------------------------------------------------------------------
    */

    $router->get(
        '/ingredients',
        [IngredientController::class, 'index']
    );

    $router->get(
        '/ingredients/search',
        [IngredientController::class, 'search']
    );

    $router->get(
        '/ingredients/categories',
        [IngredientController::class, 'categories']
    );

    $router->get(
        '/ingredients/{id}',
        [IngredientController::class, 'show']
    );

    $router->get(
        '/ingredients/{id}/recipes',
        [IngredientController::class, 'recipes']
    );

    $router->post(
        '/ingredients',
        [IngredientController::class, 'store']
    );

    $router->patch(
        '/ingredients/{id}',
        [IngredientController::class, 'update']
    );

    $router->delete(
        '/ingredients/{id}',
        [IngredientController::class, 'destroy']
    );

    /*
    |--------------------------------------------------------------------------
    | 7. Recipe Ingredient Relationship Routes
    |--------------------------------------------------------------------------
    */

    $router->post(
        '/recipes/{id}/ingredients',
        [
            RecipeIngredientController::class,
            'store'
        ]
    );

    $router->patch(
        '/recipes/{id}/ingredients/{ingredientId}',
        [
            RecipeIngredientController::class,
            'update'
        ]
    );

    $router->delete(
        '/recipes/{id}/ingredients/{ingredientId}',
        [
            RecipeIngredientController::class,
            'destroy'
        ]
    );

    /*
    |--------------------------------------------------------------------------
    | 8. Favourite Routes
    |--------------------------------------------------------------------------
    */

    $router->get(
        '/favourites',
        [FavouriteController::class, 'index']
    );

    $router->get(
        '/favourites/ids',
        [FavouriteController::class, 'ids']
    );

    $router->get(
        '/favourites/count',
        [FavouriteController::class, 'count']
    );

    $router->get(
        '/favourites/summary',
        [FavouriteController::class, 'summary']
    );

    $router->get(
        '/favourites/{recipeId}',
        [FavouriteController::class, 'show']
    );

    $router->get(
        '/favourites/{recipeId}/status',
        [FavouriteController::class, 'status']
    );

    $router->post(
        '/favourites',
        [FavouriteController::class, 'store']
    );

    $router->post(
        '/favourites/toggle',
        [FavouriteController::class, 'toggle']
    );

    $router->delete(
        '/favourites/{recipeId}',
        [FavouriteController::class, 'destroy']
    );

    /*
    |--------------------------------------------------------------------------
    | 9. Public Rating and Review Routes
    |--------------------------------------------------------------------------
    */

    $router->get(
        '/recipes/{id}/reviews',
        [
            RatingReviewController::class,
            'reviews'
        ]
    );

    $router->get(
        '/recipes/{id}/ratings/statistics',
        [
            RatingReviewController::class,
            'statistics'
        ]
    );

    $router->get(
        '/reviews/recent',
        [
            RatingReviewController::class,
            'recent'
        ]
    );

    /*
    |--------------------------------------------------------------------------
    | 10. Personal Rating Routes
    |--------------------------------------------------------------------------
    */

    $router->get(
        '/ratings/me',
        [
            RatingReviewController::class,
            'myRatings'
        ]
    );

    $router->get(
        '/ratings/me/count',
        [
            RatingReviewController::class,
            'myCount'
        ]
    );

    $router->get(
        '/recipes/{id}/ratings/me',
        [
            RatingReviewController::class,
            'myRating'
        ]
    );

    $router->get(
        '/recipes/{id}/ratings/status',
        [
            RatingReviewController::class,
            'status'
        ]
    );

    /*
    |--------------------------------------------------------------------------
    | 11. Rating Management Routes
    |--------------------------------------------------------------------------
    */

    $router->post(
        '/ratings',
        [
            RatingReviewController::class,
            'store'
        ]
    );

    $router->patch(
        '/ratings/{id}',
        [
            RatingReviewController::class,
            'update'
        ]
    );

    $router->delete(
        '/ratings/{id}',
        [
            RatingReviewController::class,
            'destroy'
        ]
    );

    /*
    |--------------------------------------------------------------------------
    | 12. Administrator Rating Analytics
    |--------------------------------------------------------------------------
    */

    $router->get(
        '/admin/ratings/statistics',
        [
            RatingReviewController::class,
            'globalStatistics'
        ]
    );


    /*
    |--------------------------------------------------------------------------
    | Recipe Submission API
    |--------------------------------------------------------------------------
    */

    require_once __DIR__ .
        '/../controllers/RecipeSubmissionController.php';

    $router->post('/submissions',
        [RecipeSubmissionController::class, 'store']);

    $router->get('/submissions',
        [RecipeSubmissionController::class, 'index']);

    $router->get('/submissions/pending',
        [RecipeSubmissionController::class, 'pending']);

    $router->get('/submissions/approved',
        [RecipeSubmissionController::class, 'approved']);

    $router->get('/submissions/rejected',
        [RecipeSubmissionController::class, 'rejected']);

    $router->get('/submissions/statistics',
        [RecipeSubmissionController::class, 'statistics']);

    $router->get('/submissions/dashboard',
        [RecipeSubmissionController::class, 'dashboard']);

    $router->get('/submissions/{id}/feedback',
        [RecipeSubmissionController::class, 'feedback']);

    $router->get('/submissions/{id}/actions',
        [RecipeSubmissionController::class, 'actions']);

    $router->get('/submissions/{id}',
        [RecipeSubmissionController::class, 'show']);

    $router->patch('/submissions/{id}',
        [RecipeSubmissionController::class, 'update']);

    $router->delete('/submissions/{id}',
        [RecipeSubmissionController::class, 'destroy']);

}