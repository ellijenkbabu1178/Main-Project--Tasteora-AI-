<?php

require_once __DIR__ . '/../backend/models/User.php';
require_once __DIR__ . '/../backend/config/database.php';

$passed = 0;
$failed = 0;

$temporaryUserId = null;
$userModel = null;

// ==========================================
// TEST RESULT FUNCTION
// ==========================================

function checkTest(
    bool $condition,
    string $message
): void {

    global $passed, $failed;

    if ($condition) {

        echo "[PASS] " . $message . PHP_EOL;
        $passed++;

    } else {

        echo "[FAIL] " . $message . PHP_EOL;
        $failed++;
    }
}

echo PHP_EOL;
echo "==========================================" . PHP_EOL;
echo "        TASTEORA AI LOGIN TESTING         " . PHP_EOL;
echo "==========================================" . PHP_EOL;

try {

    $userModel = new User();

    $pdo = getDatabaseConnection();

    $initialCount = $userModel->countUsers();

    // Fictional development credentials only.

    $testEmail = 'tasteora.test@example.com';

    $testPassword =
        'Tasteora Example Password 2026!';

    $existingUser = $userModel->getByEmail(
        $testEmail
    );

    if ($existingUser === null) {

        throw new RuntimeException(
            'Run Step 71 registration testing first.'
        );
    }

    // ======================================
    // PHASE 1 - SUCCESSFUL LOGIN
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 1: SUCCESSFUL LOGIN ====="
        . PHP_EOL;

    $user = $userModel->authenticate([
        'email' => $testEmail,
        'password' => $testPassword
    ]);

    checkTest(
        $user !== null,
        'Correct credentials accepted'
    );

    checkTest(
        $user !== null &&
        (int) $user['id'] ===
        (int) $existingUser['id'],
        'Correct user ID returned'
    );

    checkTest(
        ($user['email'] ?? null) === $testEmail,
        'Correct email returned'
    );

    checkTest(
        ($user['role'] ?? null) === 'user',
        'Correct user role returned'
    );

    checkTest(
        $user !== null &&
        !array_key_exists('password', $user),
        'Password hash excluded from login response'
    );

    // ======================================
    // PHASE 2 - EMAIL NORMALISATION
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 2: EMAIL NORMALISATION ====="
        . PHP_EOL;

    checkTest(
        $userModel->authenticate([
            'email' => strtoupper($testEmail),
            'password' => $testPassword
        ]) !== null,
        'Uppercase email accepted'
    );

    checkTest(
        $userModel->authenticate([
            'email' => '  ' . $testEmail . '  ',
            'password' => $testPassword
        ]) !== null,
        'Email whitespace normalisation works'
    );

    // ======================================
    // PHASE 3 - FAILED LOGIN ATTEMPTS
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 3: FAILED LOGIN ====="
        . PHP_EOL;

    checkTest(
        $userModel->authenticate([
            'email' => $testEmail,
            'password' => 'Incorrect Password'
        ]) === null,
        'Incorrect password rejected'
    );

    checkTest(
        $userModel->authenticate([
            'email' => bin2hex(random_bytes(16))
                . '@example.com',
            'password' => $testPassword
        ]) === null,
        'Nonexistent account rejected'
    );

    checkTest(
        $userModel->authenticate([
            'email' => $testEmail,
            'password' => ''
        ]) === null,
        'Empty password rejected'
    );

    checkTest(
        $userModel->authenticate([
            'email' => '',
            'password' => $testPassword
        ]) === null,
        'Empty email rejected'
    );

    checkTest(
        $userModel->authenticate([
            'email' => 'invalid-email',
            'password' => $testPassword
        ]) === null,
        'Invalid email format rejected'
    );

    checkTest(
        $userModel->authenticate([]) === null,
        'Missing login information rejected'
    );

    checkTest(
        $userModel->authenticate([
            'email' => $testEmail,
            'password' => strtolower($testPassword)
        ]) === null,
        'Password remains case-sensitive'
    );

    checkTest(
        $userModel->authenticate([
            'email' => $testEmail,
            'password' => $testPassword . ' '
        ]) === null,
        'Modified password rejected'
    );

    checkTest(
        $userModel->authenticate([
            'email' => $testEmail,
            'password' => str_repeat('A', 73)
        ]) === null,
        'Oversized password rejected'
    );

    // ======================================
    // PHASE 4 - MALFORMED INPUT PROTECTION
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 4: INPUT PROTECTION ====="
        . PHP_EOL;

    checkTest(
        $userModel->authenticate([
            'email' => ['invalid'],
            'password' => $testPassword
        ]) === null,
        'Array email rejected'
    );

    checkTest(
        $userModel->authenticate([
            'email' => $testEmail,
            'password' => ['invalid']
        ]) === null,
        'Array password rejected'
    );

    checkTest(
        $userModel->authenticate([
            'email' => "' OR 1=1 --",
            'password' => $testPassword
        ]) === null,
        'SQL-like email input rejected'
    );

    checkTest(
        $userModel->authenticate([
            'email' => $testEmail,
            'password' => "' OR 1=1 --"
        ]) === null,
        'SQL-like password input rejected'
    );

    // ======================================
    // PHASE 5 - PASSWORD REHASHING
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 5: PASSWORD REHASHING ====="
        . PHP_EOL;

    $temporaryEmail =
        'rehash-' .
        bin2hex(random_bytes(16)) .
        '@example.com';

    $temporaryPassword =
        bin2hex(random_bytes(24));

    $temporaryUserId = $userModel->create([
        'name' => 'Temporary Rehash Test',
        'email' => $temporaryEmail,
        'password' => $temporaryPassword,
        'confirm_password' => $temporaryPassword
    ]);

    // Simulate an outdated password hash.
    // This is for local testing only.

    $oldHash = password_hash(
        $temporaryPassword,
        PASSWORD_BCRYPT,
        ['cost' => 4]
    );

    $statement = $pdo->prepare(
        "UPDATE users
         SET password = :password
         WHERE id = :id"
    );

    $statement->execute([
        'password' => $oldHash,
        'id' => $temporaryUserId
    ]);

    checkTest(
        password_needs_rehash(
            $oldHash,
            PASSWORD_BCRYPT
        ),
        'Outdated password hash detected'
    );

    $authenticatedUser =
        $userModel->authenticate([
            'email' => $temporaryEmail,
            'password' => $temporaryPassword
        ]);

    checkTest(
        $authenticatedUser !== null,
        'Login with outdated hash succeeds'
    );

    $statement = $pdo->prepare(
        "SELECT password
         FROM users
         WHERE id = :id"
    );

    $statement->execute([
        'id' => $temporaryUserId
    ]);

    $newHash = $statement->fetchColumn();

    checkTest(
        is_string($newHash) &&
        $newHash !== $oldHash,
        'Password hash automatically upgraded'
    );

    checkTest(
        is_string($newHash) &&
        !password_needs_rehash(
            $newHash,
            PASSWORD_BCRYPT
        ),
        'Updated hash meets current settings'
    );

    checkTest(
        is_string($newHash) &&
        password_verify(
            $temporaryPassword,
            $newHash
        ),
        'Original password remains valid'
    );

    checkTest(
        $authenticatedUser !== null &&
        !array_key_exists(
            'password',
            $authenticatedUser
        ),
        'Upgraded hash is not exposed'
    );

} catch (Throwable $e) {

    $failed++;

    echo "[ERROR] "
        . $e->getMessage()
        . PHP_EOL;

} finally {

    // ======================================
    // PHASE 6 - CLEANUP
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 6: CLEANUP ====="
        . PHP_EOL;

    try {

        if (
            $temporaryUserId !== null &&
            $userModel !== null
        ) {

            checkTest(
                $userModel->delete(
                    $temporaryUserId
                ),
                'Temporary test account removed'
            );

            checkTest(
                $userModel->getById(
                    $temporaryUserId
                ) === null,
                'Temporary account no longer exists'
            );
        }

        if (
            $userModel !== null &&
            isset($initialCount)
        ) {

            checkTest(
                $userModel->countUsers()
                    === $initialCount,
                'Original user count preserved'
            );
        }

        if (
            $userModel !== null &&
            isset($existingUser) &&
            $existingUser !== null
        ) {

            checkTest(
                $userModel->getById(
                    (int) $existingUser['id']
                ) !== null,
                'Original test user preserved'
            );
        }

    } catch (Throwable $e) {

        $failed++;

        echo "[CLEANUP ERROR] "
            . $e->getMessage()
            . PHP_EOL;
    }
}

// ==========================================
// FINAL TEST SUMMARY
// ==========================================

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

if ($failed === 0 && $passed === 30) {

    echo PHP_EOL;
    echo "ALL USER LOGIN TESTS PASSED!"
        . PHP_EOL;

    exit(0);

} else {

    echo PHP_EOL;
    echo "USER LOGIN TESTS FAILED OR INCOMPLETE."
        . PHP_EOL;

    exit(1);
}
