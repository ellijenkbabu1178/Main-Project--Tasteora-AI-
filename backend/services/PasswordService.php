<?php

require_once __DIR__ .
    '/../config/database.php';

require_once __DIR__ .
    '/../config/session.php';

require_once __DIR__ .
    '/../middleware/AuthMiddleware.php';

require_once __DIR__ .
    '/../validators/UserValidator.php';

// ==========================================
// TASTEORA AI PASSWORD MANAGEMENT SERVICE
// ==========================================

class PasswordService
{
    private PDO $pdo;

    // ======================================
    // CONSTRUCTOR
    // ======================================

    public function __construct()
    {
        $this->pdo = getDatabaseConnection();
    }

    // ======================================
    // CHANGE AUTHENTICATED USER PASSWORD
    // ======================================

    public function changePassword(
        array $data
    ): bool {

        // Verify authenticated user

        $user = AuthMiddleware::requireLogin();

        AuthMiddleware::requirePermission(
            'password.change'
        );

        $userId = (int) $user['id'];

        // ==================================
        // VALIDATE ALLOWED FIELDS
        // ==================================

        $allowedFields = [
            'current_password',
            'new_password',
            'confirm_password'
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
                    'Invalid password change field.'
                );
            }
        }

        // ==================================
        // RETRIEVE PASSWORD INPUTS
        // ==================================

        $currentPassword =
            $data['current_password'] ?? null;

        $newPassword =
            $data['new_password'] ?? null;

        $confirmPassword =
            $data['confirm_password'] ?? null;

        // ==================================
        // VALIDATE CURRENT PASSWORD
        // ==================================

        if (
            !is_string($currentPassword) ||
            $currentPassword === '' ||
            strlen($currentPassword) > 72 ||
            str_contains($currentPassword, "\0")
        ) {

            throw new InvalidArgumentException(
                'A valid current password is required.'
            );
        }

        // ==================================
        // VALIDATE NEW PASSWORD
        // ==================================

        $error = UserValidator::validatePassword(
            $newPassword
        );

        if ($error !== null) {

            throw new InvalidArgumentException(
                $error
            );
        }

        // ==================================
        // VALIDATE PASSWORD CONFIRMATION
        // ==================================

        if (
            !is_string($confirmPassword) ||
            $newPassword !== $confirmPassword
        ) {

            throw new InvalidArgumentException(
                'New passwords do not match.'
            );
        }

        // ==================================
        // RETRIEVE CURRENT PASSWORD HASH
        // ==================================

        $statement = $this->pdo->prepare(
            "SELECT password
             FROM users
             WHERE id = :id
             LIMIT 1"
        );

        $statement->execute([
            'id' => $userId
        ]);

        $account = $statement->fetch();

        if ($account === false) {

            Session::logout();

            throw new AuthenticationException();
        }

        $oldHash = $account['password'];

        // ==================================
        // VERIFY CURRENT PASSWORD
        // ==================================

        if (
            !password_verify(
                $currentPassword,
                $oldHash
            )
        ) {

            throw new AuthorizationException(
                'Current password is incorrect.'
            );
        }

        // ==================================
        // PREVENT CURRENT PASSWORD REUSE
        // ==================================

        if (
            password_verify(
                $newPassword,
                $oldHash
            )
        ) {

            throw new InvalidArgumentException(
                'New password must be different
                 from the current password.'
            );
        }

        // ==================================
        // GENERATE NEW PASSWORD HASH
        // ==================================

        $newHash = password_hash(
            $newPassword,
            PASSWORD_BCRYPT
        );

        // ==================================
        // REPLACE PASSWORD HASH
        // ==================================

        $statement = $this->pdo->prepare(
            "UPDATE users
             SET password = :new_password
             WHERE id = :id
             AND CAST(password AS BINARY) =
                 CAST(:old_password AS BINARY)"
        );

        $statement->execute([
            'new_password' => $newHash,
            'id' => $userId,
            'old_password' => $oldHash
        ]);

        if ($statement->rowCount() !== 1) {

            throw new RuntimeException(
                'Password could not be updated.
                 Please try again.'
            );
        }

        // ==================================
        // REGENERATE AUTHENTICATED SESSION
        // ==================================

        try {

            Session::login([
                'id' => $userId
            ]);

        } catch (Throwable $e) {

            Session::logout();

            throw new RuntimeException(
                'Password changed successfully.
                 Please log in again.',
                0,
                $e
            );
        }

        return true;
    }
}