<?php

require_once __DIR__ . '/../config/session.php';

require_once __DIR__ . '/../config/permissions.php';

require_once __DIR__ . '/../models/User.php';

// ==========================================
// AUTHENTICATION EXCEPTION
// ==========================================

class AuthenticationException extends RuntimeException
{
    public function __construct(
        string $message = 'Authentication required.'
    ) {
        parent::__construct($message, 401);
    }
}

// ==========================================
// AUTHORISATION EXCEPTION
// ==========================================

class AuthorizationException extends RuntimeException
{
    public function __construct(
        string $message = 'Access denied.'
    ) {
        parent::__construct($message, 403);
    }
}

// ==========================================
// TASTEORA AI AUTHENTICATION MIDDLEWARE
// ==========================================

class AuthMiddleware
{
    // ======================================
    // GET CURRENT AUTHENTICATED USER
    // ======================================

    public static function getCurrentUser(): ?array
    {
        $userId = Session::getUserId();

        if ($userId === null) {

            return null;
        }

        $userModel = new User();

        $user = $userModel->getById($userId);

        // Reject deleted or invalid accounts

        if (
            $user === null ||
            !Permission::isRegisteredUser(
                $user['role'] ?? ''
            )
        ) {

            Session::logout();

            return null;
        }

        return $user;
    }

    // ======================================
    // CHECK AUTHENTICATION
    // ======================================

    public static function isAuthenticated(): bool
    {
        return self::getCurrentUser() !== null;
    }

    // ======================================
    // GET CURRENT USER ID
    // ======================================

    public static function getCurrentUserId(): ?int
    {
        $user = self::getCurrentUser();

        return $user === null
            ? null
            : (int) $user['id'];
    }

    // ======================================
    // GET CURRENT USER ROLE
    // ======================================

    public static function getCurrentRole(): string
    {
        $user = self::getCurrentUser();

        return $user === null
            ? Permission::GUEST
            : $user['role'];
    }

    // ======================================
    // CHECK ADMINISTRATOR STATUS
    // ======================================

    public static function isAdmin(): bool
    {
        return Permission::isAdmin(
            self::getCurrentRole()
        );
    }

    // ======================================
    // REQUIRE AUTHENTICATION
    // ======================================

    public static function requireLogin(): array
    {
        $user = self::getCurrentUser();

        if ($user === null) {

            throw new AuthenticationException();
        }

        return $user;
    }

    // ======================================
    // REQUIRE ADMINISTRATOR PRIVILEGES
    // ======================================

    public static function requireAdmin(): array
    {
        $user = self::requireLogin();

        if (
            !Permission::isAdmin($user['role'])
        ) {

            throw new AuthorizationException(
                'Administrator access required.'
            );
        }

        return $user;
    }

    // ======================================
    // CHECK SINGLE PERMISSION
    // ======================================

    public static function hasPermission(
        string $permission
    ): bool {

        return Permission::hasPermission(
            self::getCurrentRole(),
            $permission
        );
    }

    // ======================================
    // REQUIRE SINGLE PERMISSION
    // ======================================

    public static function requirePermission(
        string $permission
    ): void {

        $role = self::getCurrentRole();

        if (
            Permission::hasPermission(
                $role,
                $permission
            )
        ) {

            return;
        }

        if ($role === Permission::GUEST) {

            throw new AuthenticationException();
        }

        throw new AuthorizationException();
    }

    // ======================================
    // REQUIRE ALL PERMISSIONS
    // ======================================

    public static function requireAllPermissions(
        array $permissions
    ): void {

        $role = self::getCurrentRole();

        if (
            Permission::hasAllPermissions(
                $role,
                $permissions
            )
        ) {

            return;
        }

        if ($role === Permission::GUEST) {

            throw new AuthenticationException();
        }

        throw new AuthorizationException();
    }

    // ======================================
    // REQUIRE ANY PERMISSION
    // ======================================

    public static function requireAnyPermission(
        array $permissions
    ): void {

        $role = self::getCurrentRole();

        if (
            Permission::hasAnyPermission(
                $role,
                $permissions
            )
        ) {

            return;
        }

        if ($role === Permission::GUEST) {

            throw new AuthenticationException();
        }

        throw new AuthorizationException();
    }

    // ======================================
    // CHECK RESOURCE OWNERSHIP
    // ======================================

    public static function isOwner(
        int $ownerId
    ): bool {

        $userId = self::getCurrentUserId();

        return $ownerId > 0 &&
               $userId !== null &&
               $userId === $ownerId;
    }

    // ======================================
    // REQUIRE RESOURCE OWNERSHIP
    // ======================================

    public static function requireOwner(
        int $ownerId
    ): array {

        $user = self::requireLogin();

        if (
            $ownerId <= 0 ||
            (int) $user['id'] !== $ownerId
        ) {

            throw new AuthorizationException(
                'You do not own this resource.'
            );
        }

        return $user;
    }

    // ======================================
    // REQUIRE OWNER OR ADMINISTRATOR
    // ======================================

    public static function requireOwnerOrAdmin(
        int $ownerId
    ): array {

        $user = self::requireLogin();

        if ($ownerId <= 0) {

            throw new AuthorizationException(
                'Invalid resource owner.'
            );
        }

        if (
            (int) $user['id'] === $ownerId ||
            Permission::isAdmin($user['role'])
        ) {

            return $user;
        }

        throw new AuthorizationException(
            'You cannot access this resource.'
        );
    }

    // ======================================
    // GET CURRENT USER PERMISSIONS
    // ======================================

    public static function getCurrentPermissions(): array
    {
        return Permission::getPermissions(
            self::getCurrentRole()
        );
    }
}