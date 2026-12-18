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
    // PHASE 1 - AUTHENTICATE TEST USER
    // ======================================

    $results[] =
        '===== PHASE 1: AUTHENTICATION =====';

    $userModel = new User();

    $initialCount = $userModel->countUsers();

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

    Session::login($user);

    checkTest(
        Session::isLoggedIn(),
        'Authenticated session created'
    );

    checkTest(
        Session::getUserId() === (int) $user['id'],
        'Correct user ID stored'
    );

    $oldSessionId = session_id();

    checkTest(
        $oldSessionId !== '',
        'Authenticated session ID exists'
    );

    // ======================================
    // PHASE 2 - LOGOUT
    // ======================================

    $results[] =
        '===== PHASE 2: LOGOUT =====';

    $cookieName = session_name();

    // Simulate incoming browser cookie

    $_COOKIE[$cookieName] = $oldSessionId;

    Session::logout();

    checkTest(
        session_status() === PHP_SESSION_NONE,
        'PHP session destroyed'
    );

    checkTest(
        empty($_SESSION),
        'Session variables cleared'
    );

    checkTest(
        !isset($_COOKIE[$cookieName]),
        'Session cookie removed from request'
    );

    checkTest(
        session_id() === '',
        'Current session identifier cleared'
    );

    // ======================================
    // PHASE 3 - OLD SESSION REUSE
    // ======================================

    $results[] =
        '===== PHASE 3: SESSION REUSE =====';

    // Attempt to reopen the destroyed session

    session_id($oldSessionId);

    Session::start();

    checkTest(
        session_id() !== $oldSessionId,
        'Destroyed session ID rejected'
    );

    checkTest(
        !Session::isLoggedIn(),
        'Old session cannot restore authentication'
    );

    checkTest(
        Session::getUserId() === null,
        'Old session has no authenticated user'
    );

    checkTest(
        Session::getLoginTime() === null,
        'Old login timestamp unavailable'
    );

    checkTest(
        Session::getRemainingTime() === 0,
        'Guest has no authenticated session lifetime'
    );

    // ======================================
    // PHASE 4 - REPEATED LOGOUT
    // ======================================

    $results[] =
        '===== PHASE 4: REPEATED LOGOUT =====';

    Session::logout();

    Session::logout();

    checkTest(
        session_status() === PHP_SESSION_NONE,
        'Repeated logout handled safely'
    );

    checkTest(
        !Session::isLoggedIn(),
        'Guest remains unauthenticated'
    );

    // ======================================
    // PHASE 5 - LOGIN AGAIN
    // ======================================

    $results[] =
        '===== PHASE 5: LOGIN AGAIN =====';

    $user = $userModel->authenticate([
        'email' => 'tasteora.test@example.com',
        'password' =>
            'Tasteora Example Password 2026!'
    ]);

    if ($user === null) {

        throw new RuntimeException(
            'Unable to authenticate test user again.'
        );
    }

    Session::login($user);

    checkTest(
        Session::isLoggedIn(),
        'User can log in again after logout'
    );

    checkTest(
        session_id() !== $oldSessionId,
        'New authenticated session ID generated'
    );

    checkTest(
        Session::getUserId() === (int) $user['id'],
        'Correct user restored'
    );

    // ======================================
    // PHASE 6 - DATABASE VERIFICATION
    // ======================================

    $results[] =
        '===== PHASE 6: DATABASE VERIFICATION =====';

    checkTest(
        $userModel->countUsers() === $initialCount,
        'Logout does not change user count'
    );

    checkTest(
        $userModel->getById(
            (int) $user['id']
        ) !== null,
        'User account preserved after logout'
    );

    Session::logout();

    checkTest(
        session_status() === PHP_SESSION_NONE,
        'Final session cleanup successful'
    );

} catch (Throwable $e) {

    $failed++;

    $results[] =
        '[ERROR] ' . $e->getMessage();

} finally {

    if (
        session_status() === PHP_SESSION_ACTIVE
    ) {

        try {

            Session::logout();

        } catch (Throwable $e) {

            $failed++;

            $results[] =
                '[CLEANUP ERROR] ' .
                $e->getMessage();
        }
    }
}

// ==========================================
// DISPLAY RESULTS
// ==========================================

echo PHP_EOL;

echo "==========================================" . PHP_EOL;
echo "        TASTEORA AI LOGOUT TESTING        " . PHP_EOL;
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

if ($failed === 0 && $passed === 21) {

    echo PHP_EOL;

    echo "ALL LOGOUT TESTS PASSED!"
        . PHP_EOL;

    exit(0);

} else {

    echo PHP_EOL;

    echo "LOGOUT TESTS FAILED OR INCOMPLETE."
        . PHP_EOL;

    exit(1);
}