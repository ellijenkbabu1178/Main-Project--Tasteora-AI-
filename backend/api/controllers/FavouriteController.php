<?php

declare(strict_types=1);

require_once __DIR__ .
    '/../core/Request.php';

require_once __DIR__ .
    '/../core/Response.php';

require_once __DIR__ .
    '/../core/ErrorHandler.php';

require_once __DIR__ .
    '/../../services/FavouriteService.php';

require_once __DIR__ .
    '/../../validators/FavouriteValidator.php';

require_once __DIR__ .
    '/../../middleware/AuthMiddleware.php';

require_once __DIR__ .
    '/../../models/Recipe.php';

final class FavouriteController
{
    /*
    |--------------------------------------------------------------------------
    | Authentication and authorization
    |--------------------------------------------------------------------------
    */

    private static function requireAccess(): void
    {
        AuthMiddleware::requireLogin();

        AuthMiddleware::requirePermission(
            'favourite.manage'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Reject unsupported query parameters
    |--------------------------------------------------------------------------
    */

    private static function validateQuery(
        Request $request
    ): void {

        if ($request->getQueryParameters() !== []) {

            Response::validationError([

                'query' =>
                    'Query parameters are not supported.'
            ]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Validate recipe ID
    |--------------------------------------------------------------------------
    */

    private static function validateRecipeId(
        mixed $value
    ): int {

        $error = FavouriteValidator::validateRecipeId(
            $value
        );

        if ($error !== null) {

            Response::validationError([

                'recipe_id' => $error
            ]);
        }

        return (int) $value;
    }

    /*
    |--------------------------------------------------------------------------
    | Extract recipe ID from route
    |--------------------------------------------------------------------------
    */

    private static function getRouteRecipeId(
        array $parameters
    ): int {

        return self::validateRecipeId(
            $parameters['recipeId'] ?? null
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Validate request body
    |--------------------------------------------------------------------------
    */

    private static function getRecipePayload(
        Request $request
    ): array {

        $body = $request->getJsonBody();

        $allowedFields = [
            'recipe_id'
        ];

        $unknownFields = array_diff(
            array_keys($body),
            $allowedFields
        );

        if ($unknownFields !== []) {

            Response::validationError([

                'fields' =>
                    'Unsupported request fields: ' .
                    implode(', ', $unknownFields)
            ]);
        }

        if (!array_key_exists('recipe_id', $body)) {

            Response::validationError([

                'recipe_id' =>
                    'Recipe ID is required.'
            ]);
        }

        return [

            'recipe_id' => self::validateRecipeId(
                $body['recipe_id']
            )
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Reject unexpected request body
    |--------------------------------------------------------------------------
    */

    private static function requireEmptyBody(
        Request $request
    ): void {

        if ($request->getJsonBody() !== []) {

            Response::validationError([

                'body' =>
                    'A request body is not supported.'
            ]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Verify recipe exists
    |--------------------------------------------------------------------------
    */

    private static function requireRecipe(
        int $recipeId
    ): void {

        $recipe = new Recipe();

        if ($recipe->getById($recipeId) === null) {

            Response::notFound(
                'Recipe not found.'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | GET /favourites
    |--------------------------------------------------------------------------
    */

    public static function index(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAccess();

        self::validateQuery($request);

        $service = new FavouriteService();

        $favourites = $service->getFavourites();

        Response::success(

            [
                'favourites' => $favourites
            ],

            'Favourites retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET /favourites/ids
    |--------------------------------------------------------------------------
    */

    public static function ids(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAccess();

        self::validateQuery($request);

        $service = new FavouriteService();

        $recipeIds = $service->getFavouriteRecipeIds();

        $recipeIds = array_values(
            array_map('intval', $recipeIds)
        );

        Response::success(

            [
                'recipe_ids' => $recipeIds,

                'total_favourites' =>
                    count($recipeIds)
            ],

            'Favourite recipe IDs retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET /favourites/count
    |--------------------------------------------------------------------------
    */

    public static function count(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAccess();

        self::validateQuery($request);

        $service = new FavouriteService();

        $count = $service->getFavouriteCount();

        Response::success(

            [
                'total_favourites' => (int) $count
            ],

            'Favourite count retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET /favourites/summary
    |--------------------------------------------------------------------------
    */

    public static function summary(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAccess();

        self::validateQuery($request);

        $service = new FavouriteService();

        $summary = $service->getSummary();

        Response::success(

            $summary,

            'Favourite summary retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET /favourites/{recipeId}
    |--------------------------------------------------------------------------
    */

    public static function show(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAccess();

        self::validateQuery($request);

        $recipeId = self::getRouteRecipeId(
            $parameters
        );

        self::requireRecipe($recipeId);

        $service = new FavouriteService();

        if (!$service->isFavourite(['recipe_id' => $recipeId])) {

            Response::notFound(
                'Recipe is not in your favourites.'
            );
        }

        $favourite = $service->getFavouriteDetails(['recipe_id' => $recipeId]);

        if ($favourite === null) {

            Response::notFound(
                'Favourite recipe not found.'
            );
        }

        Response::success(

            $favourite,

            'Favourite details retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET /favourites/{recipeId}/status
    |--------------------------------------------------------------------------
    */

    public static function status(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAccess();

        self::validateQuery($request);

        $recipeId = self::getRouteRecipeId(
            $parameters
        );

        self::requireRecipe($recipeId);

        $service = new FavouriteService();

        $isFavourite = $service->isFavourite(['recipe_id' => $recipeId]);

        Response::success(

            [
                'recipe_id' => $recipeId,

                'is_favourite' =>
                    (bool) $isFavourite
            ],

            'Favourite status retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | POST /favourites
    |--------------------------------------------------------------------------
    */

    public static function store(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAccess();

        self::validateQuery($request);

        $payload = self::getRecipePayload(
            $request
        );

        self::requireRecipe(
            $payload['recipe_id']
        );

        $service = new FavouriteService();

        $result = $service->addFavourite(
            $payload
        );

        Response::success(

            $result,

            'Recipe saved to favourites.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | POST /favourites/toggle
    |--------------------------------------------------------------------------
    */

    public static function toggle(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAccess();

        self::validateQuery($request);

        $payload = self::getRecipePayload(
            $request
        );

        self::requireRecipe(
            $payload['recipe_id']
        );

        $service = new FavouriteService();

        $result = $service->toggleFavourite(
            $payload
        );

        Response::success(

            $result,

            'Favourite status updated successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | DELETE /favourites/{recipeId}
    |--------------------------------------------------------------------------
    */

    public static function destroy(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAccess();

        self::validateQuery($request);

        self::requireEmptyBody($request);

        $recipeId = self::getRouteRecipeId(
            $parameters
        );

        $service = new FavouriteService();

        $result = $service->removeFavourite([

            'recipe_id' => $recipeId
        ]);

        Response::success(

            $result,

            'Favourite removal request completed.'
        );
    }
}
