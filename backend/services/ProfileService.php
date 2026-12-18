<?php

require_once __DIR__ .
    '/../middleware/AuthMiddleware.php';

require_once __DIR__ .
    '/../models/User.php';

require_once __DIR__ .
    '/../validators/UserValidator.php';

// ==========================================
// TASTEORA AI PROFILE MANAGEMENT SERVICE
// ==========================================

class ProfileService
{
    private User $userModel;

    // ======================================
    // CONSTRUCTOR
    // ======================================

    public function __construct()
    {
        $this->userModel = new User();
    }

    // ======================================
    // GET CURRENT USER PROFILE
    // ======================================

    public function getProfile(): array
    {
        $user = AuthMiddleware::requireLogin();

        AuthMiddleware::requirePermission(
            'profile.manage'
        );

        return $this->formatProfile($user);
    }

    // ======================================
    // UPDATE CURRENT USER PROFILE
    // ======================================

    public function updateProfile(
        array $data
    ): array {

        $user = AuthMiddleware::requireLogin();

        AuthMiddleware::requirePermission(
            'profile.manage'
        );

        $userId = (int) $user['id'];

        // Only these input fields are permitted.

        $allowedFields = [
            'name',
            'email',
            'current_password'
        ];

        foreach ($data as $field => $value) {

            if (
                !in_array(
                    $field,
                    $allowedFields,
                    true
                )
            ) {

                throw new InvalidArgumentException(
                    'This profile field cannot be updated.'
                );
            }
        }

        $updates = [];

        // ==================================
        // VALIDATE NAME
        // ==================================

        if (array_key_exists('name', $data)) {

            $error = UserValidator::validateName(
                $data['name']
            );

            if ($error !== null) {

                throw new InvalidArgumentException(
                    $error
                );
            }

            $updates['name'] = trim(
                $data['name']
            );
        }

        // ==================================
        // VALIDATE EMAIL
        // ==================================

        if (array_key_exists('email', $data)) {

            $error = UserValidator::validateEmail(
                $data['email']
            );

            if ($error !== null) {

                throw new InvalidArgumentException(
                    $error
                );
            }

            $updates['email'] =
                UserValidator::normaliseEmail(
                    $data['email']
                );
        }

        // ==================================
        // CHECK UPDATE DATA
        // ==================================

        if (empty($updates)) {

            throw new InvalidArgumentException(
                'No profile information provided.'
            );
        }

        // ==================================
        // REQUIRE PASSWORD FOR EMAIL CHANGE
        // ==================================

        $emailChanged =
            isset($updates['email']) &&
            $updates['email'] !== $user['email'];

        if ($emailChanged) {

            $authenticatedUser =
                $this->userModel->authenticate([
                    'email' => $user['email'],
                    'password' =>
                        $data['current_password'] ?? ''
                ]);

            if (
                $authenticatedUser === null ||
                (int) $authenticatedUser['id']
                    !== $userId
            ) {

                throw new AuthorizationException(
                    'Current password is incorrect.'
                );
            }
        }

        // ==================================
        // UPDATE AUTHENTICATED USER ONLY
        // ==================================

        $updated = $this->userModel->update(
            $userId,
            $updates
        );

        if (!$updated) {

            throw new RuntimeException(
                'Unable to update profile.'
            );
        }

        // ==================================
        // RETRIEVE UPDATED PROFILE
        // ==================================

        $updatedUser =
            $this->userModel->getById($userId);

        if ($updatedUser === null) {

            throw new RuntimeException(
                'Updated profile could not be retrieved.'
            );
        }

        return $this->formatProfile(
            $updatedUser
        );
    }

    // ======================================
    // GET ACCOUNT INFORMATION
    // ======================================

    public function getAccountInformation(): array
    {
        $user = AuthMiddleware::requireLogin();

        AuthMiddleware::requirePermission(
            'profile.manage'
        );

        return [
            'id' => (int) $user['id'],

            'name' => $user['name'],

            'email' => $user['email'],

            'role' => $user['role'],

            'member_since' => $user['created_at'],

            'permissions' =>
                Permission::getPermissions(
                    $user['role']
                ),

            'session' => [

                'login_time' =>
                    Session::getLoginTime(),

                'remaining_seconds' =>
                    Session::getRemainingTime()
            ]
        ];
    }

    // ======================================
    // FORMAT SAFE PROFILE RESPONSE
    // ======================================

    private function formatProfile(
        array $user
    ): array {

        return [
            'id' => (int) $user['id'],

            'name' => $user['name'],

            'email' => $user['email'],

            'role' => $user['role'],

            'created_at' => $user['created_at']
        ];
    }
}