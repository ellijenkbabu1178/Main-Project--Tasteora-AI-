<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/ErrorHandler.php';

require_once __DIR__ .
    '/../middleware/CsrfMiddleware.php';

require_once __DIR__ . '/../../models/User.php';

require_once __DIR__ .
    '/../../validators/UserValidator.php';

require_once __DIR__ .
    '/../../middleware/AuthMiddleware.php';

require_once __DIR__ .
    '/../../services/ProfileService.php';

require_once __DIR__ .
    '/../../services/PasswordService.php';


final class AuthController
{
    // VALIDATE ALLOWED REQUEST FIELDS

    private static function validateFields(
        array $data,
        array $allowed
    ): void {

        $unknown = array_diff(
            array_keys($data),
            $allowed
        );

        if ($unknown !== []) {

            throw new ApiException(
                'Unsupported request fields.',
                422
            );
        }
    }


    // REQUIRE GUEST

    private static function requireGuest(): void
    {
        if (AuthMiddleware::isAuthenticated()) {

            throw new ApiException(
                'You are already logged in.',
                409
            );
        }
    }


    // PUBLIC USER INFORMATION

    private static function publicUser(
        array $user
    ): array {

        return [
            'id' => (int) $user['id'],

            'name' => $user['name'],

            'email' => $user['email'],

            'role' => $user['role'],

            'created_at' => $user['created_at']
                ?? null
        ];
    }


    // REGISTER NEW USER

    public static function register(
        Request $request,
        array $parameters = []
    ): never {

        self::requireGuest();

        $data = $request->getJsonBody();

        self::validateFields(
            $data,
            [
                'name',
                'email',
                'password',
                'confirm_password'
            ]
        );

        $errors =
            UserValidator::validateRegistration(
                $data
            );

        if ($errors !== []) {

            throw new ApiException(
                'Registration validation failed.',
                422,
                $errors
            );
        }

        $model = new User();

        $email = UserValidator::normaliseEmail(
            $data['email']
        );

        if ($model->emailExists($email)) {

            throw new ApiException(
                'Unable to register with the supplied email.',
                409
            );
        }

        try {

            $userId = $model->create($data);

        } catch (InvalidArgumentException $e) {

            if ($model->emailExists($email)) {

                throw new ApiException(
                    'Unable to register with the supplied email.',
                    409
                );
            }

            throw $e;
        }

        $user = $model->getById($userId);

        if ($user === null) {

            throw new RuntimeException(
                'Created user could not be retrieved.'
            );
        }

        Response::created(
            [
                'user' => self::publicUser($user),

                'authenticated' => false
            ],
            'Registration successful. Please log in.'
        );
    }


    // LOGIN

    public static function login(
        Request $request,
        array $parameters = []
    ): never {

        self::requireGuest();

        $data = $request->getJsonBody();

        self::validateFields(
            $data,
            ['email', 'password']
        );

        $errors = UserValidator::validateLogin(
            $data
        );

        if ($errors !== []) {

            throw new ApiException(
                'Login validation failed.',
                422,
                $errors
            );
        }

        $model = new User();

        $user = $model->authenticate($data);

        if ($user === null) {

            throw new ApiException(
                'Invalid email or password.',
                401
            );
        }

        Session::login($user);

        // Invalidate the pre-login CSRF token.

        $csrfToken =
            CsrfMiddleware::rotateToken();

        Response::success(
            [
                'authenticated' => true,

                'user' => self::publicUser($user),

                'csrf_token' => $csrfToken,

                'permissions' =>
                    AuthMiddleware::getCurrentPermissions()
            ],
            'Login successful.'
        );
    }


    // LOGOUT

    public static function logout(
        Request $request,
        array $parameters = []
    ): never {

        AuthMiddleware::requireLogin();

        self::validateFields(
            $request->getJsonBody(),
            []
        );

        Session::logout();

        Response::success(
            [
                'authenticated' => false
            ],
            'Logout successful.'
        );
    }


    // CURRENT AUTHENTICATED USER

    public static function me(
        Request $request,
        array $parameters = []
    ): never {

        $user = AuthMiddleware::requireLogin();

        Response::success(
            [
                'authenticated' => true,

                'user' => self::publicUser($user),

                'permissions' =>
                    AuthMiddleware::getCurrentPermissions()
            ],
            'Current user retrieved successfully.'
        );
    }


    // AUTHENTICATION STATUS

    public static function status(
        Request $request,
        array $parameters = []
    ): never {

        $user = AuthMiddleware::getCurrentUser();

        Response::success(
            [
                'authenticated' => $user !== null,

                'role' => $user['role'] ?? 'guest',

                'user' => $user !== null
                    ? self::publicUser($user)
                    : null
            ],
            'Authentication status retrieved.'
        );
    }


    // GET PROFILE

    public static function getProfile(
        Request $request,
        array $parameters = []
    ): never {

        AuthMiddleware::requirePermission(
            'profile.manage'
        );

        $user = AuthMiddleware::requireLogin();

        Response::success(
            [
                'user' => self::publicUser($user)
            ],
            'Profile retrieved successfully.'
        );
    }


    // UPDATE PROFILE

    public static function updateProfile(
        Request $request,
        array $parameters = []
    ): never {

        AuthMiddleware::requirePermission(
            'profile.manage'
        );

        $data = $request->getJsonBody();

        self::validateFields(
            $data,
            [
                'name',
                'email',
                'current_password'
            ]
        );

        if (
            !array_key_exists('name', $data) &&
            !array_key_exists('email', $data)
        ) {

            throw new ApiException(
                'Provide a name or email to update.',
                422
            );
        }

        $errors = [];

        if (array_key_exists('name', $data)) {

            $error = UserValidator::validateName(
                $data['name']
            );

            if ($error !== null) {
                $errors['name'] = $error;
            }
        }

        if (array_key_exists('email', $data)) {

            $error = UserValidator::validateEmail(
                $data['email']
            );

            if ($error !== null) {
                $errors['email'] = $error;
            }
        }

        if ($errors !== []) {

            throw new ApiException(
                'Profile validation failed.',
                422,
                $errors
            );
        }

        $service = new ProfileService();

        $service->updateProfile($data);

        $user = AuthMiddleware::requireLogin();

        Response::success(
            [
                'user' => self::publicUser($user)
            ],
            'Profile updated successfully.'
        );
    }


    // CHANGE PASSWORD

    public static function changePassword(
        Request $request,
        array $parameters = []
    ): never {

        AuthMiddleware::requirePermission(
            'password.change'
        );

        $data = $request->getJsonBody();

        self::validateFields(
            $data,
            [
                'current_password',
                'new_password',
                'confirm_password'
            ]
        );

        $errors = $request->requireFields(
            [
                'current_password',
                'new_password',
                'confirm_password'
            ]
        );

        if ($errors !== []) {

            throw new ApiException(
                'Password validation failed.',
                422,
                $errors
            );
        }

        $passwordError =
            UserValidator::validatePassword(
                $data['new_password']
            );

        if ($passwordError !== null) {

            throw new ApiException(
                'Password validation failed.',
                422,
                [
                    'new_password' => $passwordError
                ]
            );
        }

        if (
            $data['new_password'] !==
            $data['confirm_password']
        ) {

            throw new ApiException(
                'Password confirmation does not match.',
                422
            );
        }

        $service = new PasswordService();

        $service->changePassword($data);

        $csrfToken =
            CsrfMiddleware::rotateToken();

        Response::success(
            [
                'password_changed' => true,

                'csrf_token' => $csrfToken
            ],
            'Password changed successfully.'
        );
    }
}
