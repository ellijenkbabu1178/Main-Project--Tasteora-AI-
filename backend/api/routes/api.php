<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/Router.php';
require_once __DIR__ . '/../middleware/CsrfMiddleware.php';

require_once __DIR__ . '/../controllers/AuthController.php';
require_once __DIR__ . '/../controllers/RecipeController.php';
require_once __DIR__ . '/../controllers/IngredientController.php';
require_once __DIR__ . '/../controllers/RecipeIngredientController.php';

function registerApiRoutes(Router $router): void
{
    /*
    |--------------------------------------------------------------------------
    | General API Routes
    |--------------------------------------------------------------------------
    */

    $router->get('/', static function (
        Request $request,
        array $parameters
    ): void {
        Response::success(
            [
                'application' => 'Tasteora AI',
                'version' => '1.0',
                'status' => 'online'
            ],
            'Welcome to the Tasteora AI REST API.'
        );
    });

    $router->get('/health', static function (
        Request $request,
        array $parameters
    ): void {
        Response::success(
            [
                'status' => 'healthy',
                'timestamp' => date(DATE_ATOM)
            ],
            'API is healthy.'
        );
    });

    $router->get('/csrf-token', static function (
        Request $request,
        array $parameters
    ): void {
        Response::success(
            [
                'csrf_token' => CsrfMiddleware::getToken(),
                'header_name' => 'X-CSRF-Token'
            ],
            'CSRF token retrieved successfully.'
        );
    });

    /*
    |--------------------------------------------------------------------------
    | Authentication Routes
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
    | Profile Routes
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
    | Public Recipe Routes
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
    | Administrator Recipe Routes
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
    | Public Ingredient Routes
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
    | Administrator Ingredient Routes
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
    | Administrator Recipe Ingredient Routes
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
}