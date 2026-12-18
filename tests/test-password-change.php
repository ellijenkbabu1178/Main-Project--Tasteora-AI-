<?php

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

// ==========================================
// RETRIEVE PASSWORD HASH FOR TESTING
// ==========================================

function getStoredHash(
    PDO $pdo,
    int $userId
): string {

    $statement = $pdo->prepare(
        "SELECT password
         FROM users
         WHERE id = :id"
    );

    $statement->execute([
        'id' => $userId
    ]);

    $hash = $statement->fetchColumn();

    if (!is_string($hash)) {

        throw new RuntimeException(
            'Password hash not found.'
        );
    }

    return $hash;
}

try {

    $pdo = getDatabaseConnection();

    $userModel = new User();

    $passwordService = new PasswordService();

    $initialCount = $userModel->countUsers();

    // ======================================
    // PHASE 1 - GUEST PROTECTION
    // ======================================

    $results[] =
        '===== PHASE 1: GUEST PROTECTION =====';

    Session::start();

    expectRejected(
        fn() => $passwordService->changePassword([]),
        AuthenticationException::class,
        'Guest cannot change password'
    );

    // ======================================
    // PHASE 2 - CREATE TEMPORARY ACCOUNT
    // ======================================

    $results[] =
        '===== PHASE 2: TEST ACCOUNT =====';

    $email =
        'password-test-' .
        bin2hex(random_bytes(8)) .
        '@example.com';

    $oldPassword =
        bin2hex(random_bytes(24));

    $newPassword =
        bin2hex(random_bytes(24));

    $temporaryId = $userModel->create([
        'name' => 'Temporary Password User',
        'email' => $email,
        'password' => $oldPassword,
        'confirm_password' => $oldPassword
    ]);

    checkTest(
        $temporaryId > 0,
        'Temporary account created'
    );

    $user = $userModel->authenticate([
        'email' => $email,
        'password' => $oldPassword
    ]);

    if ($user === null) {

        throw new RuntimeException(
            'Unable to authenticate test account.'
        );
    }

    Session::login($user);

    checkTest(
        AuthMiddleware::isAuthenticated(),
        'Temporary user authenticated'
    );

    $originalHash = getStoredHash(
        $pdo,
        $temporaryId
    );

    checkTest(
        password_verify(
            $oldPassword,
            $originalHash
        ),
        'Original password hash verified'
    );

    $originalProfile =
        $userModel->getById($temporaryId);

    // ======================================
    // PHASE 3 - CURRENT PASSWORD VALIDATION
    // ======================================

    $results[] =
        '===== PHASE 3: CURRENT PASSWORD =====';

    expectRejected(
        fn() => $passwordService->changePassword([
            'current_password' => 'Wrong Password',
            'new_password' => $newPassword,
            'confirm_password' => $newPassword
        ]),
        AuthorizationException::class,
        'Incorrect current password rejected'
    );

    expectRejected(
        fn() => $passwordService->changePassword([
            'new_password' => $newPassword,
            'confirm_password' => $newPassword
        ]),
        InvalidArgumentException::class,
        'Missing current password rejected'
    );

    expectRejected(
        fn() => $passwordService->changePassword([
            'current_password' => [],
            'new_password' => $newPassword,
            'confirm_password' => $newPassword
        ]),
        InvalidArgumentException::class,
        'Malformed current password rejected'
    );

    // ======================================
    // PHASE 4 - NEW PASSWORD VALIDATION
    // ======================================

    $results[] =
        '===== PHASE 4: NEW PASSWORD =====';

    expectRejected(
        fn() => $passwordService->changePassword([
            'current_password' => $oldPassword,
            'new_password' => 'short',
            'confirm_password' => 'short'
        ]),
        InvalidArgumentException::class,
        'Short password rejected'
    );

    expectRejected(
        fn() => $passwordService->changePassword([
            'current_password' => $oldPassword,
            'new_password' => str_repeat('A', 73),
            'confirm_password' => str_repeat('A', 73)
        ]),
        InvalidArgumentException::class,
        'Oversized password rejected'
    );

    expectRejected(
        fn() => $passwordService->changePassword([
            'current_password' => $oldPassword,
            'new_password' => $newPassword,
            'confirm_password' => 'Different Password'
        ]),
        InvalidArgumentException::class,
        'Mismatched confirmation rejected'
    );

    expectRejected(
        fn() => $passwordService->changePassword([
            'current_password' => $oldPassword,
            'new_password' => $oldPassword,
            'confirm_password' => $oldPassword
        ]),
        InvalidArgumentException::class,
        'Current password reuse rejected'
    );

    expectRejected(
        fn() => $passwordService->changePassword([
            'current_password' => $oldPassword,
            'new_password' => $newPassword
        ]),
        InvalidArgumentException::class,
        'Missing confirmation rejected'
    );

    expectRejected(
        fn() => $passwordService->changePassword([
            'current_password' => $oldPassword,
            'new_password' => [],
            'confirm_password' => []
        ]),
        InvalidArgumentException::class,
        'Malformed new password rejected'
    );

    expectRejected(
        fn() => $passwordService->changePassword([
            'current_password' => $oldPassword,
            'new_password' => str_repeat(' ', 20),
            'confirm_password' => str_repeat(' ', 20)
        ]),
        InvalidArgumentException::class,
        'Whitespace-only password rejected'
    );

    checkTest(
        getStoredHash($pdo, $temporaryId)
            === $originalHash,
        'Rejected operations preserve original hash'
    );

    // ======================================
    // PHASE 5 - UNAUTHORISED FIELD PROTECTION
    // ======================================

    $results[] =
        '===== PHASE 5: SECURITY FIELDS =====';

    expectRejected(
        fn() => $passwordService->changePassword([
            'id' => 999,
            'current_password' => $oldPassword,
            'new_password' => $newPassword,
            'confirm_password' => $newPassword
        ]),
        InvalidArgumentException::class,
        'User ID manipulation rejected'
    );

    expectRejected(
        fn() => $passwordService->changePassword([
            'role' => 'admin',
            'current_password' => $oldPassword,
            'new_password' => $newPassword,
            'confirm_password' => $newPassword
        ]),
        InvalidArgumentException::class,
        'Role manipulation rejected'
    );

    expectRejected(
        fn() => $passwordService->changePassword([
            'email' => 'other@example.com',
            'current_password' => $oldPassword,
            'new_password' => $newPassword,
            'confirm_password' => $newPassword
        ]),
        InvalidArgumentException::class,
        'Email manipulation rejected'
    );

    // ======================================
    // PHASE 6 - SUCCESSFUL PASSWORD CHANGE
    // ======================================

    $results[] =
        '===== PHASE 6: PASSWORD CHANGE =====';

    $oldSessionId = session_id();

    $changed = $passwordService->changePassword([
        'current_password' => $oldPassword,
        'new_password' => $newPassword,
        'confirm_password' => $newPassword
    ]);

    checkTest(
        $changed === true,
        'Password successfully changed'
    );

    $updatedHash = getStoredHash(
        $pdo,
        $temporaryId
    );

    checkTest(
        $updatedHash !== $originalHash,
        'Stored password hash replaced'
    );

    checkTest(
        password_verify(
            $newPassword,
            $updatedHash
        ),
        'New password matches updated hash'
    );

    checkTest(
        !password_verify(
            $oldPassword,
            $updatedHash
        ),
        'Old password no longer matches hash'
    );

    checkTest(
        password_get_info($updatedHash)['algoName']
            === 'bcrypt',
        'New password stored using bcrypt'
    );

    checkTest(
        $updatedHash !== $newPassword,
        'Plaintext password is not stored'
    );

    // ======================================
    // PHASE 7 - SESSION SECURITY
    // ======================================

    $results[] =
        '===== PHASE 7: SESSION SECURITY =====';

    checkTest(
        session_id() !== $oldSessionId,
        'Session ID regenerated'
    );

    checkTest(
        AuthMiddleware::isAuthenticated(),
        'User remains authenticated'
    );

    checkTest(
        AuthMiddleware::getCurrentUserId()
            === $temporaryId,
        'Correct authenticated user preserved'
    );

    checkTest(
        !array_key_exists('password', $_SESSION),
        'Password not stored in session'
    );

    checkTest(
        AuthMiddleware::getCurrentRole() === 'user',
        'Account privileges remain unchanged'
    );

    // ======================================
    // PHASE 8 - LOGIN VERIFICATION
    // ======================================

    $results[] =
        '===== PHASE 8: LOGIN VERIFICATION =====';

    Session::logout();

    checkTest(
        $userModel->authenticate([
            'email' => $email,
            'password' => $oldPassword
        ]) === null,
        'Old password cannot authenticate'
    );

    $authenticatedUser =
        $userModel->authenticate([
            'email' => $email,
            'password' => $newPassword
        ]);

    checkTest(
        $authenticatedUser !== null,
        'New password authenticates successfully'
    );

    if ($authenticatedUser === null) {

        throw new RuntimeException(
            'New password authentication failed.'
        );
    }

    Session::login($authenticatedUser);

    checkTest(
        AuthMiddleware::isAuthenticated(),
        'User can log in with new password'
    );

    checkTest(
        $userModel->getById($temporaryId)
            === $originalProfile,
        'Other account information unchanged'
    );

    // ======================================
    // PHASE 9 - LOGOUT PROTECTION
    // ======================================

    $results[] =
        '===== PHASE 9: LOGOUT PROTECTION =====';

    Session::logout();

    expectRejected(
        fn() => $passwordService->changePassword([
            'current_password' => $newPassword,
            'new_password' => $oldPassword,
            'confirm_password' => $oldPassword
        ]),
        AuthenticationException::class,
        'Logged-out user cannot change password'
    );

} catch (Throwable $e) {

    $failed++;

    $results[] =
        '[ERROR] ' . $e->getMessage();

} finally {

    // ======================================
    // PHASE 10 - CLEANUP
    // ======================================

    $results[] =
        '===== PHASE 10: CLEANUP =====';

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
                'Temporary account removed'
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
// DISPLAY TEST RESULTS
// ==========================================

echo PHP_EOL;

echo "==========================================" . PHP_EOL;
echo "     TASTEORA AI PASSWORD CHANGE TEST     " . PHP_EOL;
echo "==========================================" . PHP_EOL;

foreach ($results as $result) {

    echo $result . PHP_EOL;
}

echo PHP_EOL;

echo "==========================================" . PHP_EOL;
echo "              TEST SUMMARY               " . PHP_EOL;
echo "==========================================" . PHP_EOL;

echo "Total tests: " .
    ($passed + $failed) .
    PHP_EOL;

echo "Passed: " .
    $passed .
    PHP_EOL;

echo "Failed: " .
    $failed .
    PHP_EOL;

if ($failed === 0 && $passed === 36) {

    echo PHP_EOL;

    echo "ALL PASSWORD CHANGE TESTS PASSED!" .
        PHP_EOL;

    exit(0);

} else {

    echo PHP_EOL;

    echo "PASSWORD CHANGE TESTS FAILED OR INCOMPLETE." .
        PHP_EOL;

    exit(1);
}