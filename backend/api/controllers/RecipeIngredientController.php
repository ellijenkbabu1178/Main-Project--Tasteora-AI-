<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/ErrorHandler.php';
require_once __DIR__ . '/../core/Request.php';
require_once __DIR__ . '/../core/Response.php';

require_once __DIR__ . '/../../models/Recipe.php';
require_once __DIR__ . '/../../models/Ingredient.php';
require_once __DIR__ . '/../../models/RecipeIngredient.php';

require_once __DIR__ . '/../../validators/RecipeIngredientValidator.php';
require_once __DIR__ . '/../../middleware/AuthMiddleware.php';

final class RecipeIngredientController
{
    private const CREATE_FIELDS = [
        'ingredient_id',
        'quantity',
        'unit'
    ];

    private const UPDATE_FIELDS = [
        'quantity',
        'unit'
    ];

    /*
    |--------------------------------------------------------------------------
    | Administrator Permission
    |--------------------------------------------------------------------------
    */

    private static function requireAdministrator(): void
    {
        AuthMiddleware::requireAdmin();

        AuthMiddleware::requirePermission(
            'recipe.update'
        );

        AuthMiddleware::requirePermission(
            'ingredient.manage'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Recipe ID
    |--------------------------------------------------------------------------
    */

    private static function getRecipeId(
        array $parameters
    ): int {
        return Request::validateInteger(
            $parameters['id'] ?? null
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Ingredient ID
    |--------------------------------------------------------------------------
    */

    private static function getIngredientId(
        array $parameters
    ): int {
        return Request::validateInteger(
            $parameters['ingredientId'] ?? null
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Verify Recipe
    |--------------------------------------------------------------------------
    */

    private static function requireRecipe(
        int $recipeId
    ): array {
        $model = new Recipe();

        $recipe = $model->getById($recipeId);

        if ($recipe === null) {
            throw new ApiException(
                'Recipe not found.',
                404
            );
        }

        return $recipe;
    }

    /*
    |--------------------------------------------------------------------------
    | Verify Ingredient
    |--------------------------------------------------------------------------
    */

    private static function requireIngredient(
        int $ingredientId
    ): array {
        $model = new Ingredient();

        $ingredient = $model->getById(
            $ingredientId
        );

        if ($ingredient === null) {
            throw new ApiException(
                'Ingredient not found.',
                404
            );
        }

        return $ingredient;
    }

    /*
    |--------------------------------------------------------------------------
    | Validate Allowed Fields
    |--------------------------------------------------------------------------
    */

    private static function validateFields(
        array $data,
        array $allowedFields
    ): void {
        if ($data === []) {
            throw new ApiException(
                'Relationship information is required.',
                422
            );
        }

        $unknownFields = array_diff(
            array_keys($data),
            $allowedFields
        );

        if ($unknownFields !== []) {
            throw new ApiException(
                'Unsupported relationship fields.',
                422,
                [
                    'fields' => array_values(
                        $unknownFields
                    )
                ]
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Validate Relationship Data
    |--------------------------------------------------------------------------
    */

    private static function validateRelationship(
        array $data
    ): void {
        $errors = RecipeIngredientValidator::validate(
            $data
        );

        if ($errors !== []) {
            throw new ApiException(
                'Recipe ingredient validation failed.',
                422,
                $errors
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Find Relationship
    |--------------------------------------------------------------------------
    */

    private static function findRelationship(
        RecipeIngredient $model,
        int $recipeId,
        int $ingredientId
    ): array {
        $relationship = $model
            ->getByRecipeAndIngredient(
                $recipeId,
                $ingredientId
            );

        if ($relationship === null) {
            throw new ApiException(
                'Recipe ingredient relationship not found.',
                404
            );
        }

        return $relationship;
    }

    /*
    |--------------------------------------------------------------------------
    | Format API Response
    |--------------------------------------------------------------------------
    */

    private static function formatRelationship(
        array $relationship
    ): array {
        $ingredientId = (int)
            $relationship['ingredient_id'];

        $ingredient = self::requireIngredient(
            $ingredientId
        );

        return [
            'id' => (int) $relationship['id'],

            'recipe_id' =>
                (int) $relationship['recipe_id'],

            'ingredient_id' => $ingredientId,

            'ingredient_name' =>
                $ingredient['name'],

            'malayalam_name' =>
                $ingredient['malayalam_name'] ?? null,

            'category' =>
                $ingredient['category'] ?? null,

            'quantity' =>
                $relationship['quantity'] ?? null,

            'unit' =>
                $relationship['unit'] ?? null
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Add Ingredient to Recipe
    |--------------------------------------------------------------------------
    */

    public static function store(
        Request $request,
        array $parameters = []
    ): void {
        self::requireAdministrator();

        $recipeId = self::getRecipeId(
            $parameters
        );

        $data = $request->getJsonBody();

        self::validateFields(
            $data,
            self::CREATE_FIELDS
        );

        $ingredientId = Request::validateInteger(
            $data['ingredient_id'] ?? null
        );

        $relationshipData = [
            'recipe_id' => $recipeId,
            'ingredient_id' => $ingredientId,
            'quantity' => $data['quantity'] ?? null,
            'unit' => $data['unit'] ?? null
        ];

        self::validateRelationship(
            $relationshipData
        );

        self::requireRecipe($recipeId);

        self::requireIngredient($ingredientId);

        $model = new RecipeIngredient();

        $existing = $model
            ->getByRecipeAndIngredient(
                $recipeId,
                $ingredientId
            );

        if ($existing !== null) {
            throw new ApiException(
                'This ingredient already exists in the recipe.',
                409
            );
        }

        try {

            $model->create($relationshipData);

        } catch (PDOException $exception) {

            $errorCode = (int)
                ($exception->errorInfo[1] ?? 0);

            if ($errorCode === 1062) {
                throw new ApiException(
                    'This ingredient already exists in the recipe.',
                    409
                );
            }

            if ($errorCode === 1452) {
                throw new ApiException(
                    'Recipe or ingredient is no longer available.',
                    409
                );
            }

            throw $exception;

        } catch (InvalidArgumentException $exception) {

            $existing = $model
                ->getByRecipeAndIngredient(
                    $recipeId,
                    $ingredientId
                );

            if ($existing !== null) {
                throw new ApiException(
                    'This ingredient already exists in the recipe.',
                    409
                );
            }

            throw $exception;
        }

        $relationship = self::findRelationship(
            $model,
            $recipeId,
            $ingredientId
        );

        Response::created(
            self::formatRelationship(
                $relationship
            ),
            'Ingredient added to recipe successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Update Recipe Ingredient
    |--------------------------------------------------------------------------
    */

    public static function update(
        Request $request,
        array $parameters = []
    ): void {
        self::requireAdministrator();

        $recipeId = self::getRecipeId(
            $parameters
        );

        $ingredientId = self::getIngredientId(
            $parameters
        );

        $changes = $request->getJsonBody();

        self::validateFields(
            $changes,
            self::UPDATE_FIELDS
        );

        self::requireRecipe($recipeId);

        self::requireIngredient($ingredientId);

        $model = new RecipeIngredient();

        $existing = self::findRelationship(
            $model,
            $recipeId,
            $ingredientId
        );

        $currentData = [
            'recipe_id' => $recipeId,
            'ingredient_id' => $ingredientId,
            'quantity' => $existing['quantity'],
            'unit' => $existing['unit']
        ];

        $mergedData = array_replace(
            $currentData,
            $changes
        );

        self::validateRelationship(
            $mergedData
        );

        $relationshipId = (int) $existing['id'];

        $updated = $model->update(
            $relationshipId,
            $changes
        );

        if (!$updated) {
            throw new ApiException(
                'Recipe ingredient relationship not found.',
                404
            );
        }

        $relationship = self::findRelationship(
            $model,
            $recipeId,
            $ingredientId
        );

        Response::success(
            self::formatRelationship(
                $relationship
            ),
            'Recipe ingredient updated successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Remove Ingredient from Recipe
    |--------------------------------------------------------------------------
    */

    public static function destroy(
        Request $request,
        array $parameters = []
    ): void {
        self::requireAdministrator();

        $recipeId = self::getRecipeId(
            $parameters
        );

        $ingredientId = self::getIngredientId(
            $parameters
        );

        $data = $request->getJsonBody();

        if ($data !== []) {
            throw new ApiException(
                'Relationship deletion does not accept request fields.',
                422
            );
        }

        self::requireRecipe($recipeId);

        self::requireIngredient($ingredientId);

        $model = new RecipeIngredient();

        $relationship = self::findRelationship(
            $model,
            $recipeId,
            $ingredientId
        );

        $relationshipId = (int)
            $relationship['id'];

        $deleted = $model->delete(
            $relationshipId
        );

        if (!$deleted) {
            throw new ApiException(
                'Recipe ingredient relationship not found.',
                404
            );
        }

        Response::success(
            [
                'relationship_id' =>
                    $relationshipId,

                'recipe_id' =>
                    $recipeId,

                'ingredient_id' =>
                    $ingredientId,

                'deleted' => true
            ],
            'Ingredient removed from recipe successfully.'
        );
    }
}
