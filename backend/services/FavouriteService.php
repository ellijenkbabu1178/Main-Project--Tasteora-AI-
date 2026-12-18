<?php

require_once __DIR__ .
    '/../models/Favourite.php';

require_once __DIR__ .
    '/../middleware/AuthMiddleware.php';

require_once __DIR__ .
    '/../validators/FavouriteValidator.php';

// ==========================================
// TASTEORA AI FAVOURITE SERVICE
// ==========================================

class FavouriteService
{
    private Favourite $favourite;

    // ======================================
    // CONSTRUCTOR
    // ======================================

    public function __construct()
    {
        $this->favourite = new Favourite();
    }

    // ======================================
    // GET AUTHORISED USER ID
    // ======================================

    private function getAuthorisedUserId(): int
    {
        $user = AuthMiddleware::requireLogin();

        if (!Permission::hasPermission(
            $user['role'],
            'favourite.manage'
        )) {
            throw new AuthorizationException(
                'Favourite management access denied.'
            );
        }

        return (int) $user['id'];
    }

    // ======================================
    // VALIDATE RECIPE REQUEST
    // ======================================

    private function validateRecipeRequest(
        array $data
    ): int {

        // Only recipe_id is accepted

        foreach ($data as $field => $value) {

            if ($field !== 'recipe_id') {

                throw new InvalidArgumentException(
                    'Unsupported request field: ' .
                    $field
                );
            }
        }

        $recipeId = $data['recipe_id'] ?? null;

        $error =
            FavouriteValidator::validateRecipeId(
                $recipeId
            );

        if ($error !== null) {

            throw new InvalidArgumentException(
                $error
            );
        }

        return (int) $recipeId;
    }

    // ======================================
    // ADD FAVOURITE
    // ======================================

    public function addFavourite(
        array $data
    ): array {

        $userId = $this->getAuthorisedUserId();

        $recipeId =
            $this->validateRecipeRequest($data);

        if (!$this->favourite->recipeExists(
            $recipeId
        )) {
            throw new InvalidArgumentException(
                'Recipe does not exist.'
            );
        }

        $existing =
            $this->favourite->getByUserAndRecipe(
                $userId,
                $recipeId
            );

        // Already saved

        if ($existing !== null) {

            return [
                'action' => 'unchanged',
                'is_favourite' => true,
                'favourite_id' =>
                    (int) $existing['id'],
                'recipe_id' => $recipeId,
                'message' =>
                    'Recipe is already in favourites.',
                'total_favourites' =>
                    $this->favourite->countByUser(
                        $userId
                    )
            ];
        }

        try {

            $favouriteId =
                $this->favourite->create([
                    'user_id' => $userId,
                    'recipe_id' => $recipeId
                ]);

        } catch (InvalidArgumentException $e) {

            // Handle a concurrent duplicate addition

            $existing =
                $this->favourite->getByUserAndRecipe(
                    $userId,
                    $recipeId
                );

            if ($existing === null) {
                throw $e;
            }

            return [
                'action' => 'unchanged',
                'is_favourite' => true,
                'favourite_id' =>
                    (int) $existing['id'],
                'recipe_id' => $recipeId,
                'message' =>
                    'Recipe is already in favourites.',
                'total_favourites' =>
                    $this->favourite->countByUser(
                        $userId
                    )
            ];
        }

        return [
            'action' => 'added',
            'is_favourite' => true,
            'favourite_id' => $favouriteId,
            'recipe_id' => $recipeId,
            'message' =>
                'Recipe added to favourites.',
            'total_favourites' =>
                $this->favourite->countByUser(
                    $userId
                )
        ];
    }

    // ======================================
    // REMOVE FAVOURITE
    // ======================================

    public function removeFavourite(
        array $data
    ): array {

        $userId = $this->getAuthorisedUserId();

        $recipeId =
            $this->validateRecipeRequest($data);

        $removed = $this->favourite->delete(
            $userId,
            $recipeId
        );

        return [
            'action' => $removed
                ? 'removed'
                : 'unchanged',

            'is_favourite' => false,

            'favourite_id' => null,

            'recipe_id' => $recipeId,

            'message' => $removed
                ? 'Recipe removed from favourites.'
                : 'Recipe is not in favourites.',

            'total_favourites' =>
                $this->favourite->countByUser(
                    $userId
                )
        ];
    }

    // ======================================
    // TOGGLE FAVOURITE
    // ======================================

    public function toggleFavourite(
        array $data
    ): array {

        $userId = $this->getAuthorisedUserId();

        $recipeId =
            $this->validateRecipeRequest($data);

        return $this->favourite->toggle(
            $userId,
            $recipeId
        );
    }

    // ======================================
    // GET PERSONAL FAVOURITES
    // ======================================

    public function getFavourites(): array
    {
        $userId = $this->getAuthorisedUserId();

        return $this->favourite->getByUserId(
            $userId
        );
    }

    // ======================================
    // GET SAVED RECIPE IDs
    // ======================================

    public function getFavouriteRecipeIds(): array
    {
        $userId = $this->getAuthorisedUserId();

        return $this->favourite
            ->getFavouriteRecipeIds($userId);
    }

    // ======================================
    // GET INDIVIDUAL FAVOURITE DETAILS
    // ======================================

    public function getFavouriteDetails(
        array $data
    ): ?array {

        $userId = $this->getAuthorisedUserId();

        $recipeId =
            $this->validateRecipeRequest($data);

        return $this->favourite
            ->getDetailedFavourite(
                $userId,
                $recipeId
            );
    }

    // ======================================
    // CHECK FAVOURITE STATUS
    // ======================================

    public function isFavourite(
        array $data
    ): bool {

        $userId = $this->getAuthorisedUserId();

        $recipeId =
            $this->validateRecipeRequest($data);

        return $this->favourite->exists(
            $userId,
            $recipeId
        );
    }

    // ======================================
    // GET FAVOURITE COUNT
    // ======================================

    public function getFavouriteCount(): int
    {
        $userId = $this->getAuthorisedUserId();

        return $this->favourite->countByUser(
            $userId
        );
    }

    // ======================================
    // GET COLLECTION SUMMARY
    // ======================================

    public function getSummary(): array
    {
        $userId = $this->getAuthorisedUserId();

        $recipes =
            $this->favourite->getByUserId(
                $userId
            );

        $recipeIds = array_map(
            fn($recipe) =>
                (int) $recipe['recipe_id'],
            $recipes
        );

        return [
            'user_id' => $userId,

            'total_favourites' =>
                count($recipes),

            'recipe_ids' => $recipeIds,

            'favourites' => $recipes
        ];
    }
}