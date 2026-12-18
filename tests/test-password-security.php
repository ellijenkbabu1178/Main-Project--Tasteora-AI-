<?php

require_once __DIR__ . '/../backend/validators/UserValidator.php';

// ==========================================
// PASSWORD SECURITY TESTING
// ==========================================

$passed = 0;
$failed = 0;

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
echo "     TASTEORA AI PASSWORD SECURITY        " . PHP_EOL;
echo "==========================================" . PHP_EOL;

try {

    // ======================================
    // PHASE 1 - PASSWORD VALIDATION
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 1: PASSWORD VALIDATION ====="
        . PHP_EOL;

    // Fictional password for testing only

    $password = 'Tasteora Example Password 2026!';

    checkTest(
        UserValidator::validatePassword($password) === null,
        'Valid password accepted'
    );

    checkTest(
        UserValidator::validatePassword('') !== null,
        'Empty password rejected'
    );

    checkTest(
        UserValidator::validatePassword('Short123') !== null,
        'Short password rejected'
    );

    checkTest(
        UserValidator::validatePassword(
            str_repeat('A', 73)
        ) !== null,
        'Password exceeding 72 bytes rejected'
    );

    checkTest(
        UserValidator::validatePassword(
            str_repeat('A', 72)
        ) === null,
        'Password containing exactly 72 bytes accepted'
    );

    checkTest(
        UserValidator::validatePassword(
            str_repeat(' ', 20)
        ) !== null,
        'Whitespace-only password rejected'
    );

    checkTest(
        UserValidator::validatePassword(
            "Example Password 2026\0"
        ) !== null,
        'Null byte password rejected'
    );

    checkTest(
        UserValidator::validatePassword(123456789) !== null,
        'Non-string password rejected'
    );

    checkTest(
        UserValidator::validatePassword(
            'കേരളം Example Password'
        ) === null,
        'Unicode password accepted'
    );

    // ======================================
    // PHASE 2 - PASSWORD HASHING
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 2: PASSWORD HASHING ====="
        . PHP_EOL;

    $hash1 = password_hash(
        $password,
        PASSWORD_BCRYPT
    );

    $hash2 = password_hash(
        $password,
        PASSWORD_BCRYPT
    );

    checkTest(
        $hash1 !== $password,
        'Password is not stored as plaintext'
    );

    checkTest(
        strlen($hash1) === 60,
        'bcrypt hash contains 60 characters'
    );

    checkTest(
        $hash1 !== $hash2,
        'Same password generates different hashes'
    );

    $hashInfo = password_get_info($hash1);

    checkTest(
        $hashInfo['algoName'] === 'bcrypt',
        'bcrypt algorithm confirmed'
    );

    checkTest(
        strlen($hash1) <= 255,
        'Password hash fits database column'
    );

    echo "Hash algorithm: "
        . $hashInfo['algoName']
        . PHP_EOL;

    echo "Hash cost: "
        . $hashInfo['options']['cost']
        . PHP_EOL;

    // ======================================
    // PHASE 3 - PASSWORD VERIFICATION
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 3: PASSWORD VERIFICATION ====="
        . PHP_EOL;

    checkTest(
        password_verify($password, $hash1),
        'Correct password accepted'
    );

    checkTest(
        password_verify($password, $hash2),
        'Correct password matches second hash'
    );

    checkTest(
        !password_verify('IncorrectPassword', $hash1),
        'Incorrect password rejected'
    );

    checkTest(
        !password_verify('', $hash1),
        'Empty password rejected during verification'
    );

    checkTest(
        !password_verify(
            strtolower($password),
            $hash1
        ),
        'Password verification is case-sensitive'
    );

    checkTest(
        !password_verify(
            $password . ' ',
            $hash1
        ),
        'Modified password rejected'
    );

    checkTest(
        !password_verify($password, 'invalid-hash'),
        'Invalid hash rejected'
    );

    // ======================================
    // PHASE 4 - PASSWORD REHASHING
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 4: PASSWORD REHASHING ====="
        . PHP_EOL;

    checkTest(
        !password_needs_rehash(
            $hash1,
            PASSWORD_BCRYPT
        ),
        'Current hash does not require rehashing'
    );

    // Low-cost hash for testing only.
    // Never use this cost for real user accounts.

    $oldHash = password_hash(
        $password,
        PASSWORD_BCRYPT,
        ['cost' => 4]
    );

    checkTest(
        password_needs_rehash(
            $oldHash,
            PASSWORD_BCRYPT
        ),
        'Outdated low-cost hash requires rehashing'
    );

    // ======================================
    // PHASE 5 - REGISTRATION VALIDATION
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 5: REGISTRATION VALIDATION ====="
        . PHP_EOL;

    $validUser = [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => $password,
        'confirm_password' => $password
    ];

    checkTest(
        empty(
            UserValidator::validateRegistration(
                $validUser
            )
        ),
        'Valid registration data accepted'
    );

    $invalidUser = $validUser;

    $invalidUser['confirm_password'] =
        'Different Password 2026';

    $errors = UserValidator::validateRegistration(
        $invalidUser
    );

    checkTest(
        isset($errors['confirm_password']),
        'Mismatched password confirmation rejected'
    );

    $invalidUser = $validUser;

    $invalidUser['role'] = 'admin';

    $errors = UserValidator::validateRegistration(
        $invalidUser
    );

    checkTest(
        isset($errors['role']),
        'Unauthorised admin registration rejected'
    );

    $invalidUser = $validUser;

    $invalidUser['email'] = 'invalid-email';

    $errors = UserValidator::validateRegistration(
        $invalidUser
    );

    checkTest(
        isset($errors['email']),
        'Invalid email rejected'
    );

    $invalidUser = $validUser;

    $invalidUser['name'] = '';

    $errors = UserValidator::validateRegistration(
        $invalidUser
    );

    checkTest(
        isset($errors['name']),
        'Empty name rejected'
    );

    // ======================================
    // PHASE 6 - LOGIN VALIDATION
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 6: LOGIN VALIDATION ====="
        . PHP_EOL;

    checkTest(
        empty(
            UserValidator::validateLogin([
                'email' => 'test@example.com',
                'password' => $password
            ])
        ),
        'Valid login input accepted'
    );

    $errors = UserValidator::validateLogin([
        'email' => 'test@example.com',
        'password' => ''
    ]);

    checkTest(
        isset($errors['password']),
        'Empty login password rejected'
    );

    $errors = UserValidator::validateLogin([
        'email' => 'invalid-email',
        'password' => $password
    ]);

    checkTest(
        isset($errors['email']),
        'Invalid login email rejected'
    );

    checkTest(
        UserValidator::normaliseEmail(
            '  TEST@EXAMPLE.COM  '
        ) === 'test@example.com',
        'Email normalisation successful'
    );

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
    echo "ALL PASSWORD SECURITY TESTS PASSED!"
        . PHP_EOL;

    exit(0);

} else {

    echo PHP_EOL;
    echo "PASSWORD SECURITY TESTS FAILED."
        . PHP_EOL;

    exit(1);
}