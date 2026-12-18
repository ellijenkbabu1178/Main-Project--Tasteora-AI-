<?php

// ==========================================
// TASTEORA AI ROLE-BASED ACCESS CONTROL
// ==========================================

class Permission
{
    // ======================================
    // APPLICATION ROLES
    // ======================================

    public const GUEST = 'guest';

    public const USER = 'user';

    public const ADMIN = 'admin';

    // ======================================
    // GUEST PERMISSIONS
    // ======================================

    private const GUEST_PERMISSIONS = [

        'recipe.view',

        'recipe.search',

        'ingredient.view',

        'ai.recommend',

        'ai.substitute',

        'heritage.view'
    ];

    // ======================================
    // REGISTERED USER PERMISSIONS
    // ======================================

    private const USER_PERMISSIONS = [

        'ai.chat',

        'favourite.manage',

        'rating.create',

        'review.create',

        'submission.create',

        'profile.manage',

        'password.change'
    ];

    // ======================================
    // ADMINISTRATOR PERMISSIONS
    // ======================================

    private const ADMIN_PERMISSIONS = [

        'recipe.create',

        'recipe.update',

        'recipe.delete',

        'ingredient.manage',

        'submission.approve',

        'submission.reject',

        'user.manage',

        'admin.dashboard'
    ];

    // ======================================
    // GET ALL AVAILABLE ROLES
    // ======================================

    public static function getRoles(): array
    {
        return [
            self::GUEST,
            self::USER,
            self::ADMIN
        ];
    }

    // ======================================
    // VALIDATE ROLE
    // ======================================

    public static function isValidRole(
        string $role
    ): bool {

        return in_array(
            $role,
            self::getRoles(),
            true
        );
    }

    // ======================================
    // GET PERMISSIONS FOR ROLE
    // ======================================

    public static function getPermissions(
        string $role
    ): array {

        return match ($role) {

            self::GUEST =>
                self::GUEST_PERMISSIONS,

            self::USER =>
                array_merge(
                    self::GUEST_PERMISSIONS,
                    self::USER_PERMISSIONS
                ),

            self::ADMIN =>
                array_merge(
                    self::GUEST_PERMISSIONS,
                    self::USER_PERMISSIONS,
                    self::ADMIN_PERMISSIONS
                ),

            default => []
        };
    }

    // ======================================
    // CHECK SINGLE PERMISSION
    // ======================================

    public static function hasPermission(
        string $role,
        string $permission
    ): bool {

        if (!self::isValidRole($role)) {

            return false;
        }

        return in_array(
            $permission,
            self::getPermissions($role),
            true
        );
    }

    // ======================================
    // CHECK ALL REQUIRED PERMISSIONS
    // ======================================

    public static function hasAllPermissions(
        string $role,
        array $permissions
    ): bool {

        if (
            !self::isValidRole($role) ||
            empty($permissions)
        ) {

            return false;
        }

        foreach ($permissions as $permission) {

            if (
                !is_string($permission) ||
                !self::hasPermission(
                    $role,
                    $permission
                )
            ) {

                return false;
            }
        }

        return true;
    }

    // ======================================
    // CHECK ANY REQUIRED PERMISSION
    // ======================================

    public static function hasAnyPermission(
        string $role,
        array $permissions
    ): bool {

        if (
            !self::isValidRole($role) ||
            empty($permissions)
        ) {

            return false;
        }

        foreach ($permissions as $permission) {

            if (!is_string($permission)) {

                return false;
            }
        }

        foreach ($permissions as $permission) {

            if (
                self::hasPermission(
                    $role,
                    $permission
                )
            ) {

                return true;
            }
        }

        return false;
    }

    // ======================================
    // CHECK REGISTERED USER ROLE
    // ======================================

    public static function isRegisteredUser(
        string $role
    ): bool {

        return in_array(
            $role,
            [
                self::USER,
                self::ADMIN
            ],
            true
        );
    }

    // ======================================
    // CHECK ADMINISTRATOR ROLE
    // ======================================

    public static function isAdmin(
        string $role
    ): bool {

        return $role === self::ADMIN;
    }

    // ======================================
    // COUNT ROLE PERMISSIONS
    // ======================================

    public static function countPermissions(
        string $role
    ): int {

        return count(
            self::getPermissions($role)
        );
    }
}