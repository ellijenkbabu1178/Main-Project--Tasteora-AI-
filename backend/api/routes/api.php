<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Core dependencies
|--------------------------------------------------------------------------
*/

require_once __DIR__ .
    '/../core/Router.php';

require_once __DIR__ .
    '/../middleware/CsrfMiddleware.php';

/*
|--------------------------------------------------------------------------
| API controllers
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

/*
|--------------------------------------------------------------------------
| Register API routes
|--------------------------------------------------------------------------
*/

function registerApiRoutes(Router $router): void
{
    /*
    |--------------------------------------------------------------------------
    | Application and health endpoints
    |--------------------------------------------------------------------------
    */

    $router->get(
        '/',
        static function (
            Request $request,
            array $parameters = []
        ): void {

            Response::success([

                'application' => 'Tasteora AI',

                'version' => '1.0',

                'status' => 'online'

            ], 'Tasteora AI API is running.');
        }
    );

    $router->get(
        '/health',
        static function (
            Request $request,
            array $parameters = []
        ): void {

            Response::success([

                'status' => 'healthy',

                'timestamp' => date(DATE_ATOM)

            ], 'API health check successful.');
        }
    );

    /*
    |--------------------------------------------------------------------------
    | CSRF token endpoint
    |--------------------------------------------------------------------------
    */

    $router->get(
        '/csrf-token',
        static function (
            Request $request,
            array $parameters = []
        ): void {

            Response::success([

                'csrf_token' =>
                    CsrfMiddleware::getToken(),

                'header_name' =>
                    'X-CSRF-Token'

            ], 'CSRF token retrieved successfully.');
        }
    );

    /*
    |--------------------------------------------------------------------------
    | Authentication routes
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

    /*
    |--------------------------------------------------------------------------
    | User profile routes
    |--------------------------------------------------------------------------
    */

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
    | Recipe search and filtering routes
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
    | Public recipe routes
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

    /*
    |--------------------------------------------------------------------------
    | Administrative recipe routes
    |--------------------------------------------------------------------------
    */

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
    | Public ingredient routes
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

    /*
    |--------------------------------------------------------------------------
    | Administrative ingredient routes
    |--------------------------------------------------------------------------
    */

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
    | Recipe ingredient relationship routes
    |--------------------------------------------------------------------------
    */

    $router->post(
        '/recipes/{id}/ingredients',
        [RecipeIngredientController::class, 'store']
    );

    $router->patch(
        '/recipes/{id}/ingredients/{ingredientId}',
        [RecipeIngredientController::class, 'update']
    );

    $router->delete(
        '/recipes/{id}/ingredients/{ingredientId}',
        [RecipeIngredientController::class, 'destroy']
    );

    /*
    |--------------------------------------------------------------------------
    | Favourite collection routes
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

    /*
    |--------------------------------------------------------------------------
    | Favourite mutation routes
    |--------------------------------------------------------------------------
    */

    $router->post(
        '/favourites',
        [FavouriteController::class, 'store']
    );

    $router->post(
        '/favourites/toggle',
        [FavouriteController::class, 'toggle']
    );

    /*
    |--------------------------------------------------------------------------
    | Individual favourite routes
    |--------------------------------------------------------------------------
    */

    $router->get(
        '/favourites/{recipeId}/status',
        [FavouriteController::class, 'status']
    );

    $router->get(
        '/favourites/{recipeId}',
        [FavouriteController::class, 'show']
    );

    $router->delete(
        '/favourites/{recipeId}',
        [FavouriteController::class, 'destroy']
    );
}
