<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/ErrorHandler.php';
require_once __DIR__ . '/../core/Request.php';
require_once __DIR__ . '/../core/Response.php';

require_once __DIR__ . '/../../models/Ingredient.php';
require_once __DIR__ . '/../../models/RecipeIngredient.php';

require_once __DIR__ . '/../../validators/IngredientValidator.php';
require_once __DIR__ . '/../../middleware/AuthMiddleware.php';

final class IngredientController
{
    private const ALLOWED_FIELDS = [
        'name',
        'malayalam_name',
        'category',
        'description'
    ];

    /*
    |--------------------------------------------------------------------------
    | Helper Methods
    |--------------------------------------------------------------------------
    */

    private static function getIngredientId(
        array $parameters
    ): int {
        return Request::validateInteger(
            $parameters['id'] ?? null
        );
    }

    private static function formatIngredient(
        array $ingredient
    ): array {
        return [
            'id' => (int) $ingredient['id'],
            'name' => $ingredient['name'],
            'malayalam_name' =>
                $ingredient['malayalam_name'] ?? null,
            'category' =>
                $ingredient['category'] ?? null,
            'description' =>
                $ingredient['description'] ?? null
        ];
    }

    private static function findIngredient(
        Ingredient $model,
        int $id
    ): array {
        $ingredient = $model->getById($id);

        if ($ingredient === null) {
            throw new ApiException(
                'Ingredient not found.',
                404
            );
        }

        return $ingredient;
    }

    private static function validateFields(
        array $data
    ): void {
        if ($data === []) {
            throw new ApiException(
                'Ingredient information is required.',
                422
            );
        }

        $unknownFields = array_diff(
            array_keys($data),
            self::ALLOWED_FIELDS
        );

        if ($unknownFields !== []) {
            throw new ApiException(
                'Unsupported ingredient fields.',
                422,
                [
                    'fields' => array_values($unknownFields)
                ]
            );
        }
    }

    private static function validateIngredient(
        array $data
    ): void {
        $errors = IngredientValidator::validate($data);

        if ($errors !== []) {
            throw new ApiException(
                'Ingredient validation failed.',
                422,
                $errors
            );
        }
    }

    private static function requireAdministrator(): void
    {
        AuthMiddleware::requireAdmin();

        AuthMiddleware::requirePermission(
            'ingredient.manage'
        );
    }

    private static function paginate(
        array $records,
        Request $request
    ): array {
        $pagination = $request->getPagination();

        $page = $pagination['page'];
        $limit = $pagination['limit'];

        $total = count($records);
        $totalPages = (int) ceil($total / $limit);

        $offset = ($page - 1) * $limit;

        return [
            'records' => array_slice(
                $records,
                $offset,
                $limit
            ),
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total_records' => $total,
                'total_pages' => $totalPages,
                'has_next' => $page < $totalPages,
                'has_previous' => $page > 1
            ]
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Public Ingredient Listing
    |--------------------------------------------------------------------------
    */

    public static function index(
        Request $request,
        array $parameters = []
    ): void {
        AuthMiddleware::requirePermission(
            'ingredient.view'
        );

        $model = new Ingredient();

        $ingredients = $model->getAll();

        $records = array_map(
            [self::class, 'formatIngredient'],
            $ingredients
        );

        $result = self::paginate(
            $records,
            $request
        );

        Response::paginated(
            $result['records'],
            $result['pagination'],
            'Ingredients retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Individual Ingredient Details
    |--------------------------------------------------------------------------
    */

    public static function show(
        Request $request,
        array $parameters = []
    ): void {
        AuthMiddleware::requirePermission(
            'ingredient.view'
        );

        $id = self::getIngredientId($parameters);

        $model = new Ingredient();

        $ingredient = self::findIngredient(
            $model,
            $id
        );

        $data = self::formatIngredient($ingredient);

        $data['recipe_count'] =
            $model->getUsageCount($id);

        Response::success(
            $data,
            'Ingredient retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Ingredient Search
    |--------------------------------------------------------------------------
    */

    public static function search(
        Request $request,
        array $parameters = []
    ): void {
        AuthMiddleware::requirePermission(
            'ingredient.view'
        );

        $query = $request->getQuery('q', '');

        $category = $request->getQuery(
            'category',
            ''
        );

        if (
            !is_string($query) ||
            mb_strlen($query) > 150
        ) {
            throw new ApiException(
                'Invalid search query.',
                422
            );
        }

        if (
            !is_string($category) ||
            mb_strlen($category) > 100
        ) {
            throw new ApiException(
                'Invalid ingredient category.',
                422
            );
        }

        $query = trim($query);
        $category = trim($category);

        $model = new Ingredient();

        if ($query !== '') {
            $ingredients = $model->search($query);

        } elseif ($category !== '') {
            $ingredients =
                $model->getByCategory($category);

        } else {
            $ingredients = $model->getAll();
        }

        if ($query !== '' && $category !== '') {
            $ingredients = array_values(
                array_filter(
                    $ingredients,
                    static function (
                        array $ingredient
                    ) use ($category): bool {
                        return mb_strtolower(
                            $ingredient['category'] ?? ''
                        ) === mb_strtolower($category);
                    }
                )
            );
        }

        $records = array_map(
            [self::class, 'formatIngredient'],
            $ingredients
        );

        $result = self::paginate(
            $records,
            $request
        );

        Response::paginated(
            $result['records'],
            $result['pagination'],
            'Ingredient search completed successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Ingredient Categories
    |--------------------------------------------------------------------------
    */

    public static function categories(
        Request $request,
        array $parameters = []
    ): void {
        AuthMiddleware::requirePermission(
            'ingredient.view'
        );

        $model = new Ingredient();

        $categories = $model->getCategories();

        Response::success(
            [
                'categories' => $categories,
                'total_categories' => count($categories)
            ],
            'Ingredient categories retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Recipes Using an Ingredient
    |--------------------------------------------------------------------------
    */

    public static function recipes(
        Request $request,
        array $parameters = []
    ): void {
        AuthMiddleware::requirePermission(
            'ingredient.view'
        );

        AuthMiddleware::requirePermission(
            'recipe.view'
        );

        $id = self::getIngredientId($parameters);

        $ingredientModel = new Ingredient();

        self::findIngredient(
            $ingredientModel,
            $id
        );

        $relationshipModel = new RecipeIngredient();

        $recipes = $relationshipModel
            ->getByIngredientId($id);

        $records = array_map(
            static function (array $recipe): array {
                return [
                    'recipe_id' =>
                        (int) $recipe['recipe_id'],
                    'title' =>
                        $recipe['recipe_name'],
                    'description' =>
                        $recipe['description'] ?? null,
                    'difficulty' =>
                        $recipe['difficulty'] ?? null,
                    'category' =>
                        $recipe['category'] ?? null,
                    'dietary_type' =>
                        $recipe['dietary_type'] ?? null,
                    'quantity' =>
                        $recipe['quantity'] ?? null,
                    'unit' =>
                        $recipe['unit'] ?? null
                ];
            },
            $recipes
        );

        $result = self::paginate(
            $records,
            $request
        );

        Response::paginated(
            $result['records'],
            $result['pagination'],
            'Recipes using this ingredient retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Administrator Ingredient Creation
    |--------------------------------------------------------------------------
    */

    public static function store(
        Request $request,
        array $parameters = []
    ): void {
        self::requireAdministrator();

        $data = $request->getJsonBody();

        self::validateFields($data);

        self::validateIngredient($data);

        $model = new Ingredient();

        $name = trim($data['name']);

        if ($model->getByName($name) !== null) {
            throw new ApiException(
                'An ingredient with this name already exists.',
                409
            );
        }

        $data['name'] = $name;

        try {
            $id = $model->create($data);

        } catch (PDOException $exception) {

            if (
                (int) ($exception->errorInfo[1] ?? 0)
                === 1062
            ) {
                throw new ApiException(
                    'An ingredient with this name already exists.',
                    409
                );
            }

            throw $exception;

        } catch (InvalidArgumentException $exception) {

            if ($model->getByName($name) !== null) {
                throw new ApiException(
                    'An ingredient with this name already exists.',
                    409
                );
            }

            throw $exception;
        }

        $ingredient = self::findIngredient(
            $model,
            $id
        );

        $response = self::formatIngredient($ingredient);

        $response['recipe_count'] =
            $model->getUsageCount($id);

        Response::created(
            $response,
            'Ingredient created successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Administrator Ingredient Updating
    |--------------------------------------------------------------------------
    */

    public static function update(
        Request $request,
        array $parameters = []
    ): void {
        self::requireAdministrator();

        $id = self::getIngredientId($parameters);

        $changes = $request->getJsonBody();

        self::validateFields($changes);

        $model = new Ingredient();

        $existing = self::findIngredient(
            $model,
            $id
        );

        $currentData = array_intersect_key(
            $existing,
            array_flip(self::ALLOWED_FIELDS)
        );

        $mergedData = array_replace(
            $currentData,
            $changes
        );

        self::validateIngredient($mergedData);

        $name = trim($mergedData['name']);

        $duplicate = $model->getByName($name);

        if (
            $duplicate !== null &&
            (int) $duplicate['id'] !== $id
        ) {
            throw new ApiException(
                'An ingredient with this name already exists.',
                409
            );
        }

        if (array_key_exists('name', $changes)) {
            $changes['name'] = $name;
        }

        try {

            $model->update($id, $changes);

        } catch (PDOException $exception) {

            if (
                (int) ($exception->errorInfo[1] ?? 0)
                === 1062
            ) {
                throw new ApiException(
                    'An ingredient with this name already exists.',
                    409
                );
            }

            throw $exception;

        } catch (InvalidArgumentException $exception) {

            $duplicate = $model->getByName($name);

            if (
                $duplicate !== null &&
                (int) $duplicate['id'] !== $id
            ) {
                throw new ApiException(
                    'An ingredient with this name already exists.',
                    409
                );
            }

            throw $exception;
        }

        $ingredient = self::findIngredient(
            $model,
            $id
        );

        $response = self::formatIngredient($ingredient);

        $response['recipe_count'] =
            $model->getUsageCount($id);

        Response::success(
            $response,
            'Ingredient updated successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Administrator Ingredient Deletion
    |--------------------------------------------------------------------------
    */

    public static function destroy(
        Request $request,
        array $parameters = []
    ): void {
        self::requireAdministrator();

        $id = self::getIngredientId($parameters);

        $data = $request->getJsonBody();

        if ($data !== []) {
            throw new ApiException(
                'Ingredient deletion does not accept request fields.',
                422
            );
        }

        $model = new Ingredient();

        $ingredient = self::findIngredient(
            $model,
            $id
        );

        $usageCount = $model->getUsageCount($id);

        if ($usageCount > 0) {
            throw new ApiException(
                'Cannot delete an ingredient currently used in recipes.',
                409,
                [
                    'ingredient_id' => $id,
                    'recipe_count' => $usageCount
                ]
            );
        }

        try {

            $deleted = $model->delete($id);

        } catch (PDOException $exception) {

            throw $exception;

        } catch (RuntimeException $exception) {

            $usageCount = $model->getUsageCount($id);

            if ($usageCount > 0) {
                throw new ApiException(
                    'Cannot delete an ingredient currently used in recipes.',
                    409,
                    [
                        'ingredient_id' => $id,
                        'recipe_count' => $usageCount
                    ]
                );
            }

            throw $exception;
        }

        if (!$deleted) {
            throw new ApiException(
                'Ingredient not found.',
                404
            );
        }

        Response::success(
            [
                'ingredient_id' => $id,
                'name' => $ingredient['name'],
                'deleted' => true
            ],
            'Ingredient deleted successfully.'
        );
    }
}