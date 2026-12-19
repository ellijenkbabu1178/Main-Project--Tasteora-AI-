<?php

declare(strict_types=1);

require_once __DIR__ .
    '/../core/ErrorHandler.php';

require_once __DIR__ .
    '/../../models/Recipe.php';

require_once __DIR__ .
    '/../../models/RecipeIngredient.php';

require_once __DIR__ .
    '/../../validators/RecipeValidator.php';

require_once __DIR__ .
    '/../../middleware/AuthMiddleware.php';


final class RecipeController
{
    private const ALLOWED_FIELDS = [
        'title',
        'description',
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


    // VALIDATE RECIPE ID

    private static function getRecipeId(
        array $parameters
    ): int {

        return Request::validateInteger(
            $parameters['id'] ?? null
        );
    }


    // VALIDATE REQUEST FIELDS

    private static function validateFields(
        array $data
    ): void {

        $unknown = array_diff(
            array_keys($data),
            self::ALLOWED_FIELDS
        );

        if ($unknown !== []) {

            throw new ApiException(
                'Unsupported recipe fields.',
                422
            );
        }

        if ($data === []) {

            throw new ApiException(
                'Recipe data is required.',
                422
            );
        }
    }


    // VALIDATE RECIPE DATA

    private static function validateRecipe(
        array $data
    ): void {

        $errors = RecipeValidator::validate(
            $data
        );

        if ($errors !== []) {

            throw new ApiException(
                'Recipe validation failed.',
                422,
                $errors
            );
        }
    }


    // FORMAT RECIPE RESPONSE

    private static function formatRecipe(
        array $recipe,
        bool $includeInstructions = true
    ): array {

        $prepTime =
            isset($recipe['prep_time'])
                ? (int) $recipe['prep_time']
                : null;

        $cookingTime =
            isset($recipe['cooking_time'])
                ? (int) $recipe['cooking_time']
                : null;

        $totalTime = null;

        if (
            $prepTime !== null &&
            $cookingTime !== null
        ) {

            $totalTime =
                $prepTime + $cookingTime;
        }

        $result = [
            'id' => (int) $recipe['id'],

            'title' => $recipe['title'],

            'description' =>
                $recipe['description'] ?? null,

            'prep_time' => $prepTime,

            'cooking_time' => $cookingTime,

            'total_time' => $totalTime,

            'servings' =>
                isset($recipe['servings'])
                    ? (int) $recipe['servings']
                    : null,

            'difficulty' =>
                $recipe['difficulty'] ?? null,

            'region' =>
                $recipe['region'] ?? null,

            'category' =>
                $recipe['category'] ?? null,

            'dietary_type' =>
                $recipe['dietary_type'] ?? null,

            'image' =>
                $recipe['image'] ?? null,

            'created_at' =>
                $recipe['created_at'] ?? null,

            'updated_at' =>
                $recipe['updated_at'] ?? null
        ];

        if ($includeInstructions) {

            $result['instructions'] =
                $recipe['instructions'];
        }

        return $result;
    }


    // FORMAT RECIPE INGREDIENTS

    private static function formatIngredients(
        array $ingredients
    ): array {

        return array_map(
            static function (array $ingredient): array {

                return [
                    'id' =>
                        (int) $ingredient['id'],

                    'ingredient_id' =>
                        (int) $ingredient['ingredient_id'],

                    'name' =>
                        $ingredient['ingredient_name'],

                    'malayalam_name' =>
                        $ingredient['malayalam_name']
                        ?? null,

                    'category' =>
                        $ingredient['category']
                        ?? null,

                    'quantity' =>
                        $ingredient['quantity']
                        ?? null,

                    'unit' =>
                        $ingredient['unit']
                        ?? null
                ];
            },
            $ingredients
        );
    }


    // FIND RECIPE OR RETURN 404

    private static function findRecipe(
        Recipe $model,
        int $id
    ): array {

        $recipe = $model->getById($id);

        if ($recipe === null) {

            throw new ApiException(
                'Recipe not found.',
                404
            );
        }

        return $recipe;
    }


    // GET ALL RECIPES WITH PAGINATION

    public static function index(
        Request $request,
        array $parameters = []
    ): never {

        AuthMiddleware::requirePermission(
            'recipe.view'
        );

        $pagination =
            $request->getPagination();

        $page = $pagination['page'];

        $limit = $pagination['limit'];

        $model = new Recipe();

        $recipes = $model->getAll();

        $total = count($recipes);

        $totalPages = (int) ceil(
            $total / $limit
        );

        $offset = ($page - 1) * $limit;

        $records = array_slice(
            $recipes,
            $offset,
            $limit
        );

        $records = array_map(
            static fn(array $recipe): array =>
                self::formatRecipe(
                    $recipe,
                    false
                ),
            $records
        );

        Response::paginated(
            $records,
            [
                'page' => $page,

                'limit' => $limit,

                'total_records' => $total,

                'total_pages' => $totalPages,

                'has_next' =>
                    $page < $totalPages,

                'has_previous' =>
                    $page > 1 &&
                    $totalPages > 0
            ],
            'Recipes retrieved successfully.'
        );
    }


    // GET INDIVIDUAL RECIPE

    public static function show(
        Request $request,
        array $parameters = []
    ): never {

        AuthMiddleware::requirePermission(
            'recipe.view'
        );

        $id = self::getRecipeId(
            $parameters
        );

        $model = new Recipe();

        $recipe = self::findRecipe(
            $model,
            $id
        );

        $ingredientModel =
            new RecipeIngredient();

        $ingredients =
            self::formatIngredients(
                $ingredientModel->getByRecipeId($id)
            );

        $result = self::formatRecipe(
            $recipe
        );

        $result['ingredients'] =
            $ingredients;

        $result['ingredient_count'] =
            count($ingredients);

        Response::success(
            $result,
            'Recipe retrieved successfully.'
        );
    }


    // GET INGREDIENTS FOR A RECIPE

    public static function ingredients(
        Request $request,
        array $parameters = []
    ): never {

        AuthMiddleware::requirePermission(
            'ingredient.view'
        );

        $id = self::getRecipeId(
            $parameters
        );

        $recipeModel = new Recipe();

        $recipe = self::findRecipe(
            $recipeModel,
            $id
        );

        $ingredientModel =
            new RecipeIngredient();

        $ingredients =
            self::formatIngredients(
                $ingredientModel->getByRecipeId($id)
            );

        Response::success(
            [
                'recipe_id' => $id,

                'recipe_title' =>
                    $recipe['title'],

                'ingredient_count' =>
                    count($ingredients),

                'ingredients' =>
                    $ingredients
            ],
            'Recipe ingredients retrieved successfully.'
        );
    }


    // CREATE RECIPE - ADMIN ONLY

    public static function store(
        Request $request,
        array $parameters = []
    ): never {

        AuthMiddleware::requireAdmin();

        AuthMiddleware::requirePermission(
            'recipe.create'
        );

        $data = $request->getJsonBody();

        self::validateFields($data);

        self::validateRecipe($data);

        $model = new Recipe();

        $id = $model->create($data);

        $recipe = self::findRecipe(
            $model,
            $id
        );

        Response::created(
            self::formatRecipe($recipe),
            'Recipe created successfully.'
        );
    }


    // UPDATE RECIPE - ADMIN ONLY

    public static function update(
        Request $request,
        array $parameters = []
    ): never {

        AuthMiddleware::requireAdmin();

        AuthMiddleware::requirePermission(
            'recipe.update'
        );

        $id = self::getRecipeId(
            $parameters
        );

        $model = new Recipe();

        $existing = self::findRecipe(
            $model,
            $id
        );

        $data = $request->getJsonBody();

        self::validateFields($data);

        $merged = array_replace(
            $existing,
            $data
        );

        self::validateRecipe($merged);

        $updated = $model->update(
            $id,
            $data
        );

        if (!$updated) {

            // Distinguish missing records
            // from unchanged records.

            self::findRecipe($model, $id);
        }

        $recipe = self::findRecipe(
            $model,
            $id
        );

        Response::success(
            self::formatRecipe($recipe),
            'Recipe updated successfully.'
        );
    }


    // DELETE RECIPE - ADMIN ONLY

    public static function destroy(
        Request $request,
        array $parameters = []
    ): never {

        AuthMiddleware::requireAdmin();

        AuthMiddleware::requirePermission(
            'recipe.delete'
        );

        $id = self::getRecipeId(
            $parameters
        );

        if ($request->getJsonBody() !== []) {

            throw new ApiException(
                'DELETE request must not contain recipe data.',
                422
            );
        }

        $model = new Recipe();

        self::findRecipe(
            $model,
            $id
        );

        if (!$model->delete($id)) {

            throw new ApiException(
                'Recipe not found.',
                404
            );
        }

        Response::success(
            [
                'recipe_id' => $id,

                'deleted' => true
            ],
            'Recipe deleted successfully.'
        );
    }
}
