<?php

declare(strict_types=1);

require_once __DIR__ .
    '/../core/Request.php';

require_once __DIR__ .
    '/../core/Response.php';

require_once __DIR__ .
    '/../core/ErrorHandler.php';

require_once __DIR__ .
    '/../../middleware/AuthMiddleware.php';

require_once __DIR__ .
    '/../../validators/RecipeSearchValidator.php';

require_once __DIR__ .
    '/../../models/RecipeSearch.php';

require_once __DIR__ .
    '/../../models/RecipeSearchMetadata.php';

require_once __DIR__ .
    '/../../models/RecipeSearchSuggestion.php';

final class RecipeSearchController
{
    /*
    |--------------------------------------------------------------------------
    | Public search permission
    |--------------------------------------------------------------------------
    */

    private static function requireSearchPermission(): void
    {
        AuthMiddleware::requirePermission(
            'recipe.search'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Reject unsupported query parameters
    |--------------------------------------------------------------------------
    */

    private static function validateAllowedParameters(
        array $parameters,
        array $allowed
    ): void {

        $unknown = array_diff(
            array_keys($parameters),
            $allowed
        );

        if ($unknown !== []) {

            Response::validationError([

                'fields' =>

                    'Unsupported query parameters: ' .
                    implode(', ', $unknown)

            ]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Advanced recipe search
    |--------------------------------------------------------------------------
    */

    public static function search(
        Request $request,
        array $parameters = []
    ): void {

        self::requireSearchPermission();

        $filters =
            $request->getQueryParameters();

        $errors =
            RecipeSearchValidator::validate(
                $filters
            );

        if ($errors !== []) {

            Response::validationError(
                $errors,
                'Invalid recipe search parameters.'
            );
        }

        $model = new RecipeSearch();

        $result = $model->search(
            $filters
        );

        Response::success(

            [
                'records' => $result['records'],

                'pagination' =>
                    $result['pagination'],

                'filters' =>
                    $result['filters']
            ],

            'Recipes retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Complete dynamic filter metadata
    |--------------------------------------------------------------------------
    */

    public static function filters(
        Request $request,
        array $parameters = []
    ): void {

        self::requireSearchPermission();

        self::validateAllowedParameters(
            $request->getQueryParameters(),
            []
        );

        $model = new RecipeSearchMetadata();

        Response::success(

            $model->getMetadata(),

            'Search filter options retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Recipe categories
    |--------------------------------------------------------------------------
    */

    public static function categories(
        Request $request,
        array $parameters = []
    ): void {

        self::requireSearchPermission();

        self::validateAllowedParameters(
            $request->getQueryParameters(),
            []
        );

        $model = new RecipeSearchMetadata();

        $categories = $model->getCategories();

        Response::success(

            [
                'categories' => $categories,

                'total_categories' =>
                    count($categories)
            ],

            'Recipe categories retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Recipe regions
    |--------------------------------------------------------------------------
    */

    public static function regions(
        Request $request,
        array $parameters = []
    ): void {

        self::requireSearchPermission();

        self::validateAllowedParameters(
            $request->getQueryParameters(),
            []
        );

        $model = new RecipeSearchMetadata();

        $regions = $model->getRegions();

        Response::success(

            [
                'regions' => $regions,

                'total_regions' =>
                    count($regions)
            ],

            'Recipe regions retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Intelligent autocomplete suggestions
    |--------------------------------------------------------------------------
    */

    public static function suggestions(
        Request $request,
        array $parameters = []
    ): void {

        self::requireSearchPermission();

        $queryParameters =
            $request->getQueryParameters();

        self::validateAllowedParameters(

            $queryParameters,

            [
                'q',
                'type',
                'limit'
            ]
        );

        $query = $request->getQuery(
            'q',
            ''
        );

        $type = $request->getQuery(
            'type',
            'all'
        );

        $errors = [];

        if (!is_string($query)) {

            $errors['q'] =
                'Search keyword must be a string.';

        } elseif (
            !mb_check_encoding(
                $query,
                'UTF-8'
            )
        ) {

            $errors['q'] =
                'Search keyword must contain valid UTF-8.';

        } elseif (
            preg_match(
                '/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u',
                $query
            )
        ) {

            $errors['q'] =
                'Search keyword contains invalid characters.';

        } elseif (
            mb_strlen(
                trim($query),
                'UTF-8'
            ) > 100
        ) {

            $errors['q'] =
                'Search keyword cannot exceed 100 characters.';
        }

        $allowedTypes = [

            'all',

            'recipe',

            'ingredient',

            'category',

            'region'
        ];

        if (
            !is_string($type) ||
            !in_array(
                $type,
                $allowedTypes,
                true
            )
        ) {

            $errors['type'] =
                'Unsupported suggestion type.';
        }

        try {

            $limit = $request->getQueryInteger(
                'limit',
                10,
                1,
                20
            );

        } catch (RequestException $exception) {

            $errors['limit'] =
                'Suggestion limit must be an integer between 1 and 20.';

            $limit = 10;
        }

        if ($errors !== []) {

            Response::validationError(

                $errors,

                'Invalid autocomplete parameters.'
            );
        }

        $model = new RecipeSearchSuggestion();

        $result = $model->suggest(

            $query,

            $type,

            $limit
        );

        Response::success(

            $result,

            'Suggestions retrieved successfully.'
        );
    }
}