<?php

// ==========================================
// TASTEORA AI SESSION CONFIGURATION
// ==========================================

class Session
{
    private const SESSION_NAME =
        'TASTEORA_SESSION';

    private const IDLE_TIMEOUT = 1800;

    private const MAX_LIFETIME = 28800;

    // ======================================
    // START SESSION
    // ======================================

    public static function start(): void
    {
        if (
            session_status() === PHP_SESSION_ACTIVE
        ) {

            self::checkExpiration();

            return;
        }

        if (headers_sent()) {

            throw new RuntimeException(
                'Session must start before HTML output.'
            );
        }

        // Detect HTTPS

        $isHttps =
            !empty($_SERVER['HTTPS']) &&
            strtolower($_SERVER['HTTPS']) !== 'off';

        // Secure PHP session settings

        ini_set('session.use_strict_mode', '1');

        ini_set('session.use_only_cookies', '1');

        ini_set('session.use_trans_sid', '0');

        ini_set(
            'session.gc_maxlifetime',
            (string) self::MAX_LIFETIME
        );

        session_name(self::SESSION_NAME);

        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);

        if (!session_start()) {

            throw new RuntimeException(
                'Unable to start session.'
            );
        }

        self::checkExpiration();
    }

    // ======================================
    // CHECK SESSION EXPIRATION
    // ======================================

    private static function checkExpiration(): void
    {
        if (!isset($_SESSION['user_id'])) {

            return;
        }

        $currentTime = time();

        $lastActivity =
            $_SESSION['last_activity'] ?? 0;

        $loginTime =
            $_SESSION['login_time'] ?? 0;

        $idleExpired =
            ($currentTime - $lastActivity)
            >= self::IDLE_TIMEOUT;

        $lifetimeExpired =
            ($currentTime - $loginTime)
            >= self::MAX_LIFETIME;

        if ($idleExpired || $lifetimeExpired) {

            $_SESSION = [];

            if (!session_regenerate_id(true)) {

                throw new RuntimeException(
                    'Unable to regenerate session.'
                );
            }

            return;
        }

        $_SESSION['last_activity'] =
            $currentTime;
    }

    // ======================================
    // CREATE AUTHENTICATED SESSION
    // ======================================

    public static function login(
        array $user
    ): void {

        $userId = filter_var(
            $user['id'] ?? null,
            FILTER_VALIDATE_INT,
            [
                'options' => [
                    'min_range' => 1
                ]
            ]
        );

        if ($userId === false) {

            throw new InvalidArgumentException(
                'Invalid authenticated user.'
            );
        }

        self::start();

        $_SESSION = [];

        if (!session_regenerate_id(true)) {

            throw new RuntimeException(
                'Unable to regenerate session.'
            );
        }

        $currentTime = time();

        $_SESSION['user_id'] = $userId;

        $_SESSION['login_time'] = $currentTime;

        $_SESSION['last_activity'] =
            $currentTime;
    }

    // ======================================
    // CHECK LOGIN STATUS
    // ======================================

    public static function isLoggedIn(): bool
    {
        self::start();

        return isset($_SESSION['user_id']) &&
               is_int($_SESSION['user_id']) &&
               $_SESSION['user_id'] > 0;
    }

    // ======================================
    // GET AUTHENTICATED USER ID
    // ======================================

    public static function getUserId(): ?int
    {
        if (!self::isLoggedIn()) {

            return null;
        }

        return $_SESSION['user_id'];
    }

    // ======================================
    // GET LOGIN TIME
    // ======================================

    public static function getLoginTime(): ?int
    {
        if (!self::isLoggedIn()) {

            return null;
        }

        return $_SESSION['login_time'];
    }

    // ======================================
    // GET SESSION TIME REMAINING
    // ======================================

    public static function getRemainingTime(): int
    {
        if (!self::isLoggedIn()) {

            return 0;
        }

        $currentTime = time();

        $idleRemaining =
            self::IDLE_TIMEOUT -
            ($currentTime -
            $_SESSION['last_activity']);

        $lifetimeRemaining =
            self::MAX_LIFETIME -
            ($currentTime -
            $_SESSION['login_time']);

        return max(
            0,
            min(
                $idleRemaining,
                $lifetimeRemaining
            )
        );
    }

    // ======================================
    // SECURE USER LOGOUT
    // ======================================

    public static function logout(): void
    {
        if (headers_sent()) {

            throw new RuntimeException(
                'Logout must occur before HTML output.'
            );
        }

        self::start();

        // Remove all session variables

        $_SESSION = [];

        $cookieName = session_name();

        $cookieRemoved = true;

        // Remove the browser session cookie

        if (ini_get('session.use_cookies')) {

            $params = session_get_cookie_params();

            $cookieRemoved = setcookie(
                $cookieName,
                '',
                [
                    'expires' => time() - 3600,
                    'path' => $params['path'],
                    'domain' => $params['domain'],
                    'secure' => $params['secure'],
                    'httponly' => $params['httponly'],
                    'samesite' => $params['samesite']
                ]
            );
        }

        // Destroy server-side session data

        $destroyed = session_destroy();

        // Remove the cookie from current request data

        unset($_COOKIE[$cookieName]);

        // Clear the current session identifier

        if ($destroyed) {

            session_id('');
        }

        if (!$destroyed || !$cookieRemoved) {

            throw new RuntimeException(
                'Unable to complete logout.'
            );
        }
    }
}