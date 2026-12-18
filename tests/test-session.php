<?php

require_once __DIR__ . '/../backend/config/session.php';

require_once __DIR__ . '/../backend/models/User.php';

$passed = 0;
$failed = 0;

$results = [];

// ==========================================
// TEST RESULT FUNCTION
// ==========================================

function checkTest(
    bool $condition,
    string $message
): void {

    global $passed, $failed, $results;

    if ($condition) {

        $results[] = '[PASS] ' . $message;

        $passed++;

    } else {

        $results[] = '[FAIL] ' . $message;

        $failed++;
    }
}

try {

    // ======================================
    // PHASE 1 - START SESSION
    // ======================================

    Session::start();

    checkTest(
        session_status() === PHP_SESSION_ACTIVE,
        'PHP session started successfully'
    );

    checkTest(
        session_name() === 'TASTEORA_SESSION',
        'Custom session name configured'
    );

    checkTest(
        !Session::isLoggedIn(),
        'Guest is not authenticated'
    );

    checkTest(
        Session::getUserId() === null,
        'Guest has no authenticated user ID'
    );

    // ======================================
    // PHASE 2 - COOKIE SECURITY
    // ======================================

    $cookie = session_get_cookie_params();

    checkTest(
        $cookie['httponly'] === true,
        'HttpOnly cookie enabled'
    );

    checkTest(
        $cookie['samesite'] === 'Lax',
        'SameSite cookie policy configured'
    );

    checkTest(
        $cookie['lifetime'] === 0,
        'Browser-session cookie configured'
    );

    checkTest(
        ini_get('session.use_strict_mode') === '1',
        'Strict session mode enabled'
    );

    checkTest(
        ini_get('session.use_only_cookies') === '1',
        'Cookie-only session IDs enabled'
    );

    checkTest(
        ini_get('session.use_trans_sid') === '0',
        'URL-based session IDs disabled'
    );

    // ======================================
    // PHASE 3 - AUTHENTICATE TEST USER
    // ======================================

    $userModel = new User();

    $user = $userModel->authenticate([
        'email' => 'tasteora.test@example.com',
        'password' =>
            'Tasteora Example Password 2026!'
    ]);

    if ($user === null) {

        throw new RuntimeException(
            'Test account unavailable. Run Step 71 first.'
        );
    }

    checkTest(
        $user !== null,
        'Test user authenticated'
    );

    // ======================================
    // PHASE 4 - LOGIN SESSION
    // ======================================

    $oldSessionId = session_id();

    Session::login($user);

    $newSessionId = session_id();

    checkTest(
        Session::isLoggedIn(),
        'Authenticated session created'
    );

    checkTest(
        $oldSessionId !== $newSessionId,
        'Session ID regenerated after login'
    );

    checkTest(
        Session::getUserId() === (int) $user['id'],
        'Correct authenticated user ID stored'
    );

    checkTest(
        Session::getLoginTime() !== null,
        'Login timestamp stored'
    );

    checkTest(
        isset($_SESSION['last_activity']),
        'Last activity timestamp stored'
    );

    checkTest(
        !isset($_SESSION['password']),
        'Password is not stored in session'
    );

    checkTest(
        !isset($_SESSION['email']),
        'Email is not stored in session'
    );

    checkTest(
        !isset($_SESSION['role']),
        'Role is not stored in session'
    );

    checkTest(
        Session::getRemainingTime() > 0,
        'Authenticated session has remaining time'
    );

    // ======================================
    // PHASE 5 - INACTIVITY EXPIRATION
    // ======================================

    $_SESSION['last_activity'] =
        time() - 1801;

    checkTest(
        !Session::isLoggedIn(),
        'Inactive session automatically expired'
    );

    checkTest(
        Session::getUserId() === null,
        'Expired session user ID removed'
    );

    checkTest(
        empty($_SESSION),
        'Expired session data cleared'
    );

    // ======================================
    // PHASE 6 - MAXIMUM LIFETIME
    // ======================================

    Session::login($user);

    $_SESSION['login_time'] =
        time() - 28801;

    $_SESSION['last_activity'] = time();

    checkTest(
        !Session::isLoggedIn(),
        'Maximum session lifetime enforced'
    );

    checkTest(
        Session::getUserId() === null,
        'Expired authenticated user removed'
    );

    checkTest(
        Session::getRemainingTime() === 0,
        'Expired session has no remaining time'
    );

    // ======================================
    // PHASE 7 - SESSION RECOVERY
    // ======================================

    Session::login($user);

    checkTest(
        Session::isLoggedIn(),
        'User can log in again after expiration'
    );

    checkTest(
        Session::getUserId() === (int) $user['id'],
        'Correct user restored after login'
    );

    // ======================================
    // PHASE 8 - SESSION CLEANUP
    // ======================================

    $_SESSION = [];

    checkTest(
        !Session::isLoggedIn(),
        'Cleared session is unauthenticated'
    );

} catch (Throwable $e) {

    $failed++;

    $results[] =
        '[ERROR] ' . $e->getMessage();

} finally {

    if (
        session_status() === PHP_SESSION_ACTIVE
    ) {

        $_SESSION = [];

        session_destroy();
    }
}

// ==========================================
// DISPLAY TEST RESULTS
// ==========================================

echo PHP_EOL;

echo "==========================================" . PHP_EOL;
echo "       TASTEORA AI SESSION TESTING        " . PHP_EOL;
echo "==========================================" . PHP_EOL;

foreach ($results as $result) {

    echo $result . PHP_EOL;
}

echo PHP_EOL;

echo "==========================================" . PHP_EOL;
echo "              TEST SUMMARY               " . PHP_EOL;
echo "==========================================" . PHP_EOL;

echo "Total tests: "
    . ($passed + $failed)
    . PHP_EOL;

echo "Passed: "
    . $passed
    . PHP_EOL;

echo "Failed: "
    . $failed
    . PHP_EOL;

if ($failed === 0 && $passed === 29) {

    echo PHP_EOL;

    echo "ALL SESSION TESTS PASSED!"
        . PHP_EOL;

    exit(0);

} else {

    echo PHP_EOL;

    echo "SESSION TESTS FAILED OR INCOMPLETE."
        . PHP_EOL;

    exit(1);
}