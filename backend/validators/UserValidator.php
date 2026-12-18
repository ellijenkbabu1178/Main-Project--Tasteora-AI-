<?php

class UserValidator
{
    // ==========================================
    // REGISTRATION VALIDATION
    // ==========================================

    public static function validateRegistration(
        array $data
    ): array {

        $errors = [];

        // Validate name

        $nameError = self::validateName(
            $data['name'] ?? null
        );

        if ($nameError !== null) {

            $errors['name'] = $nameError;
        }

        // Validate email

        $emailError = self::validateEmail(
            $data['email'] ?? null
        );

        if ($emailError !== null) {

            $errors['email'] = $emailError;
        }

        // Validate password

        $passwordError = self::validatePassword(
            $data['password'] ?? null
        );

        if ($passwordError !== null) {

            $errors['password'] = $passwordError;
        }

        // Validate password confirmation

        if (
            !isset($data['confirm_password']) ||
            !is_string($data['confirm_password']) ||
            $data['confirm_password'] === ''
        ) {

            $errors['confirm_password'] =
                'Password confirmation is required.';

        } elseif (
            $data['confirm_password'] !==
            ($data['password'] ?? null)
        ) {

            $errors['confirm_password'] =
                'Passwords do not match.';
        }

        // Prevent unauthorised role assignment

        if (array_key_exists('role', $data)) {

            $errors['role'] =
                'User role cannot be assigned during registration.';
        }

        return $errors;
    }

    // ==========================================
    // LOGIN VALIDATION
    // ==========================================

    public static function validateLogin(
        array $data
    ): array {

        $errors = [];

        $emailError = self::validateEmail(
            $data['email'] ?? null
        );

        if ($emailError !== null) {

            $errors['email'] = $emailError;
        }

        $password = $data['password'] ?? null;

        if (
            !is_string($password) ||
            $password === ''
        ) {

            $errors['password'] =
                'Password is required.';

        } elseif (
            strlen($password) > 72 ||
            str_contains($password, "\0")
        ) {

            $errors['password'] =
                'Invalid password format.';
        }

        return $errors;
    }

    // ==========================================
    // NAME VALIDATION
    // ==========================================

    public static function validateName(
        mixed $name
    ): ?string {

        if (
            !is_string($name) ||
            trim($name) === ''
        ) {

            return 'Name is required.';
        }

        if (!mb_check_encoding($name, 'UTF-8')) {

            return 'Name contains invalid characters.';
        }

        $name = trim($name);

        if (mb_strlen($name, 'UTF-8') < 2) {

            return 'Name must contain at least 2 characters.';
        }

        if (mb_strlen($name, 'UTF-8') > 100) {

            return 'Name cannot exceed 100 characters.';
        }

        if (preg_match('/\p{Cc}/u', $name)) {

            return 'Name contains invalid control characters.';
        }

        return null;
    }

    // ==========================================
    // EMAIL VALIDATION
    // ==========================================

    public static function validateEmail(
        mixed $email
    ): ?string {

        if (
            !is_string($email) ||
            trim($email) === ''
        ) {

            return 'Email address is required.';
        }

        $email = trim($email);

        if (strlen($email) > 150) {

            return 'Email cannot exceed 150 characters.';
        }

        if (
            filter_var(
                $email,
                FILTER_VALIDATE_EMAIL
            ) === false
        ) {

            return 'Please enter a valid email address.';
        }

        return null;
    }

    // ==========================================
    // PASSWORD VALIDATION
    // ==========================================

    public static function validatePassword(
        mixed $password
    ): ?string {

        if (
            !is_string($password) ||
            $password === ''
        ) {

            return 'Password is required.';
        }

        if (
            !mb_check_encoding($password, 'UTF-8') ||
            str_contains($password, "\0")
        ) {

            return 'Password contains invalid characters.';
        }

        if (mb_strlen($password, 'UTF-8') < 15) {

            return 'Password must contain at least 15 characters.';
        }

        if (strlen($password) > 72) {

            return 'Password cannot exceed 72 bytes.';
        }

        if (preg_match('/^\s+$/u', $password)) {

            return 'Password cannot contain only whitespace.';
        }

        return null;
    }

    // ==========================================
    // NORMALISE EMAIL
    // ==========================================

    public static function normaliseEmail(
        string $email
    ): string {

        return strtolower(trim($email));
    }
}