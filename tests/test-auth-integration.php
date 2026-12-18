<?php

require_once __DIR__ .
    '/../backend/services/ProfileService.php';

require_once __DIR__ .
    '/../backend/services/PasswordService.php';

$passed = 0;
$failed = 0;
$results = [];

$userModel = null;
$temporaryId = null;

// ==========================================
// TEST RESULT FUNCTION
// ==========================================

function checkTest(
    bool $condition,
    string $message
): void {

    global $passed, $failed, $results;

    if ($condition) {

        $passed++;
        $results[] = '[PASS] ' . $message;

    } else {

        $failed++;
        $results[] = '[FAIL] ' . $message;
    }
}

// ==========================================
// EXPECT REJECTED OPERATION
// ==========================================

function expectRejected(
    callable $operation,
    string $expectedException,
    string $message
): void {

    try {

        $operation();

        checkTest(false, $message);

    } catch (Throwable $e) {

        checkTest(
            $e instanceof $expectedException,
            $message
        );
    }
}

try {

    $userModel = new User();

    $profileService = new ProfileService();

    $passwordService = new PasswordService();

    $initialCount = $userModel->countUsers();

    $email =
        'integration-test-' .
        bin2hex(random_bytes(8)) .
        '@example.com';

    $newEmail =
        'integration-updated-' .
        bin2hex(random_bytes(8)) .
        '@example.com';

    $password = bin2hex(random_bytes(24));

    $newPassword = bin2hex(random_bytes(24));

    // ======================================
    // PHASE 1 - GUEST ACCESS
    // ======================================

    $results[] = '===== GUEST ACCESS =====';

    Session::start();

    checkTest(
        !AuthMiddleware::isAuthenticated(),
        'Visitor starts as guest'
    );

    checkTest(
        AuthMiddleware::hasPermission('recipe.view'),
        'Guest can browse recipes'
    );

    expectRejected(
        fn() => $profileService->getProfile(),
        AuthenticationException::class,
        'Guest cannot access personal profile'
    );

    expectRejected(
        fn() => AuthMiddleware::requireAdmin(),
        AuthenticationException::class,
        'Guest cannot access admin features'
    );

    // ======================================
    // PHASE 2 - REGISTRATION SECURITY
    // ======================================

    $results[] = '===== REGISTRATION =====';

    expectRejected(
        fn() => $userModel->create([
            'name' => 'Integration Test User',
            'email' => $email,
            'password' => $password,
            'confirm_password' => $password,
            'role' => 'admin'
        ]),
        InvalidArgumentException::class,
        'Registration privilege escalation blocked'
    );

    $temporaryId = $userModel->create([
        'name' => 'Integration Test User',
        'email' => $email,
        'password' => $password,
        'confirm_password' => $password
    ]);

    checkTest(
        $temporaryId > 0,
        'New user successfully registered'
    );

    $registeredUser =
        $userModel->getById($temporaryId);

    checkTest(
        $registeredUser['role'] === 'user',
        'New account receives regular user role'
    );

    checkTest(
        !array_key_exists(
            'password',
            $registeredUser
        ),
        'Registration response excludes password hash'
    );

    expectRejected(
        fn() => $userModel->create([
            'name' => 'Duplicate User',
            'email' => $email,
            'password' => $password,
            'confirm_password' => $password
        ]),
        InvalidArgumentException::class,
        'Duplicate registration rejected'
    );

    // ======================================
    // PHASE 3 - LOGIN SECURITY
    // ======================================

    $results[] = '===== LOGIN =====';

    checkTest(
        $userModel->authenticate([
            'email' => $email,
            'password' => 'Incorrect Password'
        ]) === null,
        'Incorrect credentials rejected'
    );

    checkTest(
        $userModel->authenticate([
            'email' => "' OR 1=1 --",
            'password' => $password
        ]) === null,
        'SQL injection-style login input rejected'
    );

    $user = $userModel->authenticate([
        'email' => $email,
        'password' => $password
    ]);

    if ($user === null) {

        throw new RuntimeException(
            'Valid login unexpectedly failed.'
        );
    }

    checkTest(
        $user !== null,
        'Valid credentials accepted'
    );

    $guestSessionId = session_id();

    Session::login($user);

    checkTest(
        session_id() !== $guestSessionId,
        'Session ID regenerated after login'
    );

    checkTest(
        AuthMiddleware::getCurrentUserId()
            === $temporaryId,
        'Correct user authenticated'
    );

    // ======================================
    // PHASE 4 - AUTHORISATION
    // ======================================

    $results[] = '===== AUTHORISATION =====';

    checkTest(
        AuthMiddleware::hasPermission(
            'favourite.manage'
        ),
        'Registered user receives user permissions'
    );

    expectRejected(
        fn() => AuthMiddleware::requirePermission(
            'recipe.delete'
        ),
        AuthorizationException::class,
        'Unauthorised recipe deletion blocked'
    );

    expectRejected(
        fn() => AuthMiddleware::requireAdmin(),
        AuthorizationException::class,
        'Administrator access blocked'
    );

    checkTest(
        AuthMiddleware::isOwner($temporaryId),
        'Own account correctly recognised'
    );

    expectRejected(
        fn() => AuthMiddleware::requireOwner(
            $temporaryId + 1
        ),
        AuthorizationException::class,
        'Nonmatching resource ownership rejected'
    );

    // ======================================
    // PHASE 5 - PROFILE MANAGEMENT
    // ======================================

    $results[] = '===== PROFILE MANAGEMENT =====';

    $profile = $profileService->getProfile();

    checkTest(
        $profile['id'] === $temporaryId,
        'Correct personal profile retrieved'
    );

    $profile = $profileService->updateProfile([
        'name' => 'Updated Integration User'
    ]);

    checkTest(
        $profile['name'] ===
            'Updated Integration User',
        'Personal name successfully updated'
    );

    expectRejected(
        fn() => $profileService->updateProfile([
            'role' => 'admin'
        ]),
        InvalidArgumentException::class,
        'Profile role escalation blocked'
    );

    expectRejected(
        fn() => $profileService->updateProfile([
            'id' => $temporaryId + 1,
            'name' => 'Unauthorised Change'
        ]),
        InvalidArgumentException::class,
        'Profile ID manipulation blocked'
    );

    expectRejected(
        fn() => $profileService->updateProfile([
            'email' => $newEmail
        ]),
        AuthorizationException::class,
        'Email change without password blocked'
    );

    $profile = $profileService->updateProfile([
        'email' => $newEmail,
        'current_password' => $password
    ]);

    checkTest(
        $profile['email'] === $newEmail,
        'Verified email change successful'
    );

    // ======================================
    // PHASE 6 - PASSWORD CHANGE
    // ======================================

    $results[] = '===== PASSWORD CHANGE =====';

    expectRejected(
        fn() => $passwordService->changePassword([
            'current_password' => 'Wrong Password',
            'new_password' => $newPassword,
            'confirm_password' => $newPassword
        ]),
        AuthorizationException::class,
        'Incorrect current password rejected'
    );

    $oldSessionId = session_id();

    checkTest(
        $passwordService->changePassword([
            'current_password' => $password,
            'new_password' => $newPassword,
            'confirm_password' => $newPassword
        ]),
        'Password successfully changed'
    );

    checkTest(
        session_id() !== $oldSessionId,
        'Session ID regenerated after password change'
    );

    checkTest(
        $userModel->authenticate([
            'email' => $newEmail,
            'password' => $password
        ]) === null,
        'Old password no longer authenticates'
    );

    checkTest(
        $userModel->authenticate([
            'email' => $newEmail,
            'password' => $newPassword
        ]) !== null,
        'New password authenticates successfully'
    );

    // ======================================
    // PHASE 7 - SESSION EXPIRATION
    // ======================================

    $results[] = '===== SESSION EXPIRATION =====';

    $_SESSION['last_activity'] = time() - 1801;

    checkTest(
        !AuthMiddleware::isAuthenticated(),
        'Inactive session automatically expires'
    );

    expectRejected(
        fn() => $profileService->getProfile(),
        AuthenticationException::class,
        'Expired session cannot access profile'
    );

    $user = $userModel->authenticate([
        'email' => $newEmail,
        'password' => $newPassword
    ]);

    if ($user === null) {

        throw new RuntimeException(
            'Session recovery login failed.'
        );
    }

    Session::login($user);

    checkTest(
        AuthMiddleware::isAuthenticated(),
        'User can authenticate again after expiration'
    );

    // ======================================
    // PHASE 8 - LOGOUT
    // ======================================

    $results[] = '===== LOGOUT =====';

    $authenticatedSessionId = session_id();

    Session::logout();

    checkTest(
        session_status() === PHP_SESSION_NONE,
        'Authenticated session destroyed'
    );

    // Attempt to reuse the destroyed session.

    session_id($authenticatedSessionId);

    Session::start();

    checkTest(
        session_id() !== $authenticatedSessionId,
        'Destroyed session identifier rejected'
    );

    checkTest(
        !AuthMiddleware::isAuthenticated(),
        'Destroyed session cannot restore login'
    );

    expectRejected(
        fn() => $profileService->updateProfile([
            'name' => 'Unauthorised Update'
        ]),
        AuthenticationException::class,
        'Profile modification blocked after logout'
    );

    checkTest(
        $userModel->getById($temporaryId) !== null,
        'Account remains intact after logout'
    );

} catch (Throwable $e) {

    $failed++;

    $results[] =
        '[ERROR] ' . $e->getMessage();

} finally {

    // ======================================
    // PHASE 9 - CLEANUP
    // ======================================

    $results[] = '===== CLEANUP =====';

    try {

        if (
            session_status() === PHP_SESSION_ACTIVE
        ) {

            Session::logout();
        }

    } catch (Throwable $e) {

        $failed++;

        $results[] =
            '[SESSION CLEANUP ERROR] ' .
            $e->getMessage();
    }

    if (
        $userModel !== null &&
        $temporaryId !== null
    ) {

        try {

            $userModel->delete($temporaryId);

            checkTest(
                $userModel->getById($temporaryId)
                    === null,
                'Temporary integration account removed'
            );

        } catch (Throwable $e) {

            $failed++;

            $results[] =
                '[CLEANUP ERROR] ' .
                $e->getMessage();
        }
    }

    if (
        $userModel !== null &&
        isset($initialCount)
    ) {

        try {

            checkTest(
                $userModel->countUsers()
                    === $initialCount,
                'Original database user count preserved'
            );

        } catch (Throwable $e) {

            $failed++;

            $results[] =
                '[VERIFICATION ERROR] ' .
                $e->getMessage();
        }
    }
}

// ==========================================
// DISPLAY RESULTS
// ==========================================

echo PHP_EOL;

echo "==========================================" . PHP_EOL;
echo "   TASTEORA AI AUTH INTEGRATION TEST      " . PHP_EOL;
echo "==========================================" . PHP_EOL;

foreach ($results as $result) {

    echo $result . PHP_EOL;
}

echo PHP_EOL;

echo "==========================================" . PHP_EOL;
echo "              TEST SUMMARY               " . PHP_EOL;
echo "==========================================" . PHP_EOL;

echo "Total tests: " .
    ($passed + $failed) . PHP_EOL;

echo "Passed: " . $passed . PHP_EOL;

echo "Failed: " . $failed . PHP_EOL;

if ($failed === 0 && $passed === 40) {

    echo PHP_EOL;
    echo "ALL AUTH INTEGRATION TESTS PASSED!" .
        PHP_EOL;

    exit(0);

}

echo PHP_EOL;
echo "AUTH INTEGRATION TESTS FAILED OR INCOMPLETE." .
    PHP_EOL;

exit(1);