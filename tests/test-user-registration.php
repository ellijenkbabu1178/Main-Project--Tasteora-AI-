<?php

require_once __DIR__ . '/../backend/models/User.php';
require_once __DIR__ . '/../backend/config/database.php';

// ==========================================
// USER REGISTRATION TESTING
// ==========================================

$passed = 0;
$failed = 0;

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

// ==========================================
// EXPECT VALIDATION FAILURE
// ==========================================

function expectRejected(
    callable $operation,
    string $message
): void {

    try {

        $operation();

        checkTest(false, $message);

    } catch (InvalidArgumentException $e) {

        checkTest(true, $message);
    }
}

// ==========================================
// START TESTING
// ==========================================

echo PHP_EOL;
echo "==========================================" . PHP_EOL;
echo "      TASTEORA AI USER REGISTRATION       " . PHP_EOL;
echo "==========================================" . PHP_EOL;

try {

    $userModel = new User();

    $pdo = getDatabaseConnection();

    $initialCount = $userModel->countUsers();

    echo "Initial users: "
        . $initialCount
        . PHP_EOL;

    // ======================================
    // PHASE 1 - PREPARE TEST USER
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 1: USER REGISTRATION ====="
        . PHP_EOL;

    // Fictional development account only

    $testEmail = 'tasteora.test@example.com';

    $testPassword = 'Tasteora Example Password 2026!';

    $userData = [

        'name' => 'Tasteora Test User',

        'email' => $testEmail,

        'password' => $testPassword,

        'confirm_password' => $testPassword
    ];

    // ======================================
    // CREATE OR REUSE TEST USER
    // ======================================

    $existingUser = $userModel->getByEmail(
        $testEmail
    );

    $newUserCreated = false;

    if ($existingUser === null) {

        $userId = $userModel->create(
            $userData
        );

        $newUserCreated = true;

        echo "New test user created." . PHP_EOL;

    } else {

        $userId = (int) $existingUser['id'];

        echo "Existing test user reused."
            . PHP_EOL;
    }

    checkTest(
        $userId > 0,
        'Valid user ID returned'
    );

    echo "Test user ID: "
        . $userId
        . PHP_EOL;

    // ======================================
    // PHASE 2 - VERIFY USER INFORMATION
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 2: USER INFORMATION ====="
        . PHP_EOL;

    $user = $userModel->getById($userId);

    if ($user === null) {

        throw new RuntimeException(
            'Test user could not be retrieved.'
        );
    }

    checkTest(
        $user !== null,
        'User successfully retrieved by ID'
    );

    checkTest(
        $user['name'] === 'Tasteora Test User',
        'User name stored correctly'
    );

    checkTest(
        $user['email'] === $testEmail,
        'Email stored correctly'
    );

    checkTest(
        $user['role'] === 'user',
        'Default user role assigned'
    );

    checkTest(
        !empty($user['created_at']),
        'Registration timestamp generated'
    );

    checkTest(
        !array_key_exists('password', $user),
        'Password hash excluded from user response'
    );

    // ======================================
    // PHASE 3 - VERIFY PASSWORD STORAGE
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 3: PASSWORD STORAGE ====="
        . PHP_EOL;

    // Direct database access is used only
    // to inspect password storage during testing.

    $statement = $pdo->prepare(
        "SELECT password
         FROM users
         WHERE id = :id"
    );

    $statement->execute([
        'id' => $userId
    ]);

    $storedHash = $statement->fetchColumn();

    if (!is_string($storedHash)) {

        throw new RuntimeException(
            'Stored password hash not found.'
        );
    }

    checkTest(
        $storedHash !== $testPassword,
        'Plaintext password is not stored'
    );

    checkTest(
        strlen($storedHash) === 60,
        'Stored bcrypt hash has correct length'
    );

    $hashInfo = password_get_info(
        $storedHash
    );

    checkTest(
        $hashInfo['algoName'] === 'bcrypt',
        'Stored password uses bcrypt'
    );

    checkTest(
        password_verify(
            $testPassword,
            $storedHash
        ),
        'Correct password matches stored hash'
    );

    checkTest(
        !password_verify(
            'Incorrect Password 2026',
            $storedHash
        ),
        'Incorrect password rejected'
    );

    // ======================================
    // PHASE 4 - EMAIL LOOKUP
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 4: EMAIL LOOKUP ====="
        . PHP_EOL;

    $emailUser = $userModel->getByEmail(
        $testEmail
    );

    checkTest(
        $emailUser !== null &&
        (int) $emailUser['id'] === $userId,
        'User retrieved by email'
    );

    checkTest(
        $userModel->emailExists($testEmail),
        'Existing email detected'
    );

    checkTest(
        $userModel->emailExists(
            strtoupper($testEmail)
        ),
        'Case-insensitive email lookup works'
    );

    checkTest(
        $userModel->emailExists(
            '  ' . $testEmail . '  '
        ),
        'Email whitespace normalisation works'
    );

    checkTest(
        !$userModel->emailExists(
            bin2hex(random_bytes(8))
            . '@example.com'
        ),
        'Nonexistent email correctly identified'
    );

    // ======================================
    // PHASE 5 - DUPLICATE PREVENTION
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 5: DUPLICATE PREVENTION ====="
        . PHP_EOL;

    expectRejected(
        function () use ($userModel, $userData) {

            $userModel->create($userData);
        },
        'Duplicate email registration rejected'
    );

    $duplicateUser = $userData;

    $duplicateUser['email'] =
        strtoupper($testEmail);

    expectRejected(
        function () use (
            $userModel,
            $duplicateUser
        ) {

            $userModel->create($duplicateUser);
        },
        'Uppercase duplicate email rejected'
    );

    $duplicateUser['email'] =
        '  ' . $testEmail . '  ';

    expectRejected(
        function () use (
            $userModel,
            $duplicateUser
        ) {

            $userModel->create($duplicateUser);
        },
        'Whitespace duplicate email rejected'
    );

    // ======================================
    // PHASE 6 - INVALID REGISTRATION
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 6: INVALID REGISTRATION ====="
        . PHP_EOL;

    $invalidUser = $userData;

    $invalidUser['email'] =
        'invalid-email';

    expectRejected(
        function () use (
            $userModel,
            $invalidUser
        ) {

            $userModel->create($invalidUser);
        },
        'Invalid email registration rejected'
    );

    $invalidUser = $userData;

    $invalidUser['email'] =
        bin2hex(random_bytes(8))
        . '@example.com';

    $invalidUser['name'] = '';

    expectRejected(
        function () use (
            $userModel,
            $invalidUser
        ) {

            $userModel->create($invalidUser);
        },
        'Empty name registration rejected'
    );

    $invalidUser = $userData;

    $invalidUser['email'] =
        bin2hex(random_bytes(8))
        . '@example.com';

    $invalidUser['password'] = 'Short123';

    $invalidUser['confirm_password'] =
        'Short123';

    expectRejected(
        function () use (
            $userModel,
            $invalidUser
        ) {

            $userModel->create($invalidUser);
        },
        'Weak password registration rejected'
    );

    $invalidUser = $userData;

    $invalidUser['email'] =
        bin2hex(random_bytes(8))
        . '@example.com';

    $invalidUser['confirm_password'] =
        'Different Password 2026';

    expectRejected(
        function () use (
            $userModel,
            $invalidUser
        ) {

            $userModel->create($invalidUser);
        },
        'Mismatched password confirmation rejected'
    );

    // ======================================
    // PHASE 7 - ADMIN ROLE PROTECTION
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 7: ROLE PROTECTION ====="
        . PHP_EOL;

    $adminAttempt = $userData;

    $adminAttempt['email'] =
        bin2hex(random_bytes(8))
        . '@example.com';

    $adminAttempt['role'] = 'admin';

    expectRejected(
        function () use (
            $userModel,
            $adminAttempt
        ) {

            $userModel->create($adminAttempt);
        },
        'Unauthorised admin registration rejected'
    );

    checkTest(
        !$userModel->emailExists(
            $adminAttempt['email']
        ),
        'Unauthorised administrator was not created'
    );

    // ======================================
    // PHASE 8 - FINAL DATABASE VERIFICATION
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 8: DATABASE VERIFICATION ====="
        . PHP_EOL;

    $finalCount = $userModel->countUsers();

    $expectedCount = $initialCount
        + ($newUserCreated ? 1 : 0);

    checkTest(
        $finalCount === $expectedCount,
        'No unexpected user accounts created'
    );

    $allUsers = $userModel->getAll();

    $hashExposed = false;

    foreach ($allUsers as $record) {

        if (array_key_exists('password', $record)) {

            $hashExposed = true;

            break;
        }
    }

    checkTest(
        !$hashExposed,
        'User listing does not expose password hashes'
    );

    checkTest(
        $userModel->getById(0) === null,
        'Invalid user ID returns null'
    );

    echo PHP_EOL;
    echo "Initial users: "
        . $initialCount
        . PHP_EOL;

    echo "Final users: "
        . $finalCount
        . PHP_EOL;

    echo "Test account retained for login testing."
        . PHP_EOL;

} catch (Throwable $e) {

    $failed++;

    echo "[ERROR] "
        . $e->getMessage()
        . PHP_EOL;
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

if ($failed === 0) {

    echo PHP_EOL;
    echo "ALL USER REGISTRATION TESTS PASSED!"
        . PHP_EOL;

    exit(0);

} else {

    echo PHP_EOL;
    echo "USER REGISTRATION TESTS FAILED."
        . PHP_EOL;

    exit(1);
}