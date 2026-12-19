<?php

declare(strict_types=1);

require_once __DIR__ .
    '/../core/ErrorHandler.php';

require_once __DIR__ .
    '/../../config/session.php';

final class CsrfMiddleware
{
    private const SESSION_KEY = 'csrf_token';

    private const TOKEN_BYTES = 32;

    private const HEADER_NAME = 'X-CSRF-Token';

    private const SAFE_METHODS = [
        'GET',
        'HEAD',
        'OPTIONS'
    ];


    // GENERATE SECURE TOKEN

    public static function generateToken(): string
    {
        return bin2hex(
            random_bytes(self::TOKEN_BYTES)
        );
    }


    // CHECK TOKEN FORMAT

    public static function isValidFormat(
        mixed $token
    ): bool {

        return is_string($token) &&
            preg_match(
                '/^[a-f0-9]{64}$/D',
                $token
            ) === 1;
    }


    // GET OR CREATE SESSION TOKEN

    public static function getToken(): string
    {
        Session::start();

        $token = $_SESSION[self::SESSION_KEY]
            ?? null;

        if (!self::isValidFormat($token)) {

            $token = self::generateToken();

            $_SESSION[self::SESSION_KEY] = $token;
        }

        return $token;
    }


    // ROTATE EXISTING TOKEN

    public static function rotateToken(): string
    {
        Session::start();

        $token = self::generateToken();

        $_SESSION[self::SESSION_KEY] = $token;

        return $token;
    }


    // REMOVE SESSION TOKEN

    public static function clearToken(): void
    {
        Session::start();

        unset($_SESSION[self::SESSION_KEY]);
    }


    // CHECK IF METHOD REQUIRES PROTECTION

    public static function requiresProtection(
        string $method
    ): bool {

        return !in_array(
            strtoupper($method),
            self::SAFE_METHODS,
            true
        );
    }


    // COMPARE TOKENS SECURELY

    public static function tokensMatch(
        mixed $expected,
        mixed $provided
    ): bool {

        if (
            !self::isValidFormat($expected) ||
            !self::isValidFormat($provided)
        ) {
            return false;
        }

        return hash_equals(
            $expected,
            $provided
        );
    }


    // VALIDATE TOKEN AGAINST SESSION

    public static function validateToken(
        mixed $provided
    ): bool {

        Session::start();

        $expected = $_SESSION[self::SESSION_KEY]
            ?? null;

        return self::tokensMatch(
            $expected,
            $provided
        );
    }


    // VERIFY INCOMING REQUEST

    public static function verify(
        Request $request,
        array $parameters = []
    ): void {

        if (
            !self::requiresProtection(
                $request->getMethod()
            )
        ) {
            return;
        }

        $provided = $request->getHeader(
            self::HEADER_NAME
        );

        if (
            !self::validateToken($provided)
        ) {

            throw new ApiException(
                'Invalid or missing CSRF token.',
                403
            );
        }
    }
}
