<?php

require_once __DIR__ .
    '/../backend/services/ProfileService.php';

$passed = 0;
$failed = 0;
$results = [];

$temporaryIds = [];
$userModel = null;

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

    $initialCount = $userModel->countUsers();

    // ======================================
    // PHASE 1 - GUEST PROTECTION
    // ======================================

    $results[] =
        '===== PHASE 1: GUEST PROTECTION =====';

    Session::start();

    expectRejected(
        fn() => $profileService->getProfile(),
        AuthenticationException::class,
        'Guest cannot retrieve profile'
    );

    expectRejected(
        fn() => $profileService->updateProfile([
            'name' => 'Unauthorised User'
        ]),
        AuthenticationException::class,
        'Guest cannot update profile'
    );

    expectRejected(
        fn() => $profileService
            ->getAccountInformation(),
        AuthenticationException::class,
        'Guest cannot access account information'
    );

    // ======================================
    // PHASE 2 - CREATE TEST ACCOUNTS
    // ======================================

    $results[] =
        '===== PHASE 2: TEST ACCOUNTS =====';

    $password = bin2hex(random_bytes(24));

    $emailOne =
        'profile-one-' .
        bin2hex(random_bytes(8)) .
        '@example.com';

    $emailTwo =
        'profile-two-' .
        bin2hex(random_bytes(8)) .
        '@example.com';

    $userOneId = $userModel->create([
        'name' => 'Temporary Profile One',
        'email' => $emailOne,
        'password' => $password,
        'confirm_password' => $password
    ]);

    $temporaryIds[] = $userOneId;

    $userTwoId = $userModel->create([
        'name' => 'Temporary Profile Two',
        'email' => $emailTwo,
        'password' => $password,
        'confirm_password' => $password
    ]);

    $temporaryIds[] = $userTwoId;

    checkTest(
        $userOneId !== $userTwoId,
        'Two separate test accounts created'
    );

    $originalUserTwo =
        $userModel->getById($userTwoId);

    $user = $userModel->authenticate([
        'email' => $emailOne,
        'password' => $password
    ]);

    if ($user === null) {

        throw new RuntimeException(
            'Unable to authenticate test user.'
        );
    }

    Session::login($user);

    // ======================================
    // PHASE 3 - RETRIEVE PROFILE
    // ======================================

    $results[] =
        '===== PHASE 3: RETRIEVE PROFILE =====';

    $profile = $profileService->getProfile();

    checkTest(
        $profile['id'] === $userOneId,
        'Correct authenticated profile returned'
    );

    checkTest(
        $profile['name'] ===
            'Temporary Profile One',
        'Correct profile name returned'
    );

    checkTest(
        $profile['email'] === $emailOne,
        'Correct profile email returned'
    );

    checkTest(
        $profile['role'] === 'user',
        'Correct account role returned'
    );

    checkTest(
        !array_key_exists('password', $profile),
        'Password hash not exposed'
    );

    // ======================================
    // PHASE 4 - UPDATE NAME
    // ======================================

    $results[] =
        '===== PHASE 4: UPDATE NAME =====';

    $profile = $profileService->updateProfile([
        'name' => '  Updated Profile Name  '
    ]);

    checkTest(
        $profile['name'] === 'Updated Profile Name',
        'Profile name successfully updated'
    );

    checkTest(
        $profile['email'] === $emailOne,
        'Email preserved during name update'
    );

    checkTest(
        $profile['role'] === 'user',
        'Role preserved during name update'
    );

    checkTest(
        $userModel->getById($userOneId)['name']
            === 'Updated Profile Name',
        'Updated name stored in database'
    );

    // ======================================
    // PHASE 5 - EMAIL CHANGE PROTECTION
    // ======================================

    $results[] =
        '===== PHASE 5: EMAIL CHANGE =====';

    $newEmail =
        'profile-updated-' .
        bin2hex(random_bytes(8)) .
        '@example.com';

    expectRejected(
        fn() => $profileService->updateProfile([
            'email' => $newEmail
        ]),
        AuthorizationException::class,
        'Email change requires current password'
    );

    expectRejected(
        fn() => $profileService->updateProfile([
            'email' => $newEmail,
            'current_password' => 'Wrong Password'
        ]),
        AuthorizationException::class,
        'Incorrect current password rejected'
    );

    checkTest(
        $profileService->getProfile()['email']
            === $emailOne,
        'Rejected email changes preserve account'
    );

    $profile = $profileService->updateProfile([
        'email' => '  ' .
            strtoupper($newEmail) . '  ',

        'current_password' => $password
    ]);

    checkTest(
        $profile['email'] === $newEmail,
        'Email successfully updated and normalised'
    );

    checkTest(
        !$userModel->emailExists($emailOne),
        'Old email no longer registered'
    );

    checkTest(
        $userModel->emailExists($newEmail),
        'New email registered'
    );

    checkTest(
        $userModel->authenticate([
            'email' => $newEmail,
            'password' => $password
        ]) !== null,
        'Existing password works with new email'
    );

    checkTest(
        $userModel->authenticate([
            'email' => $emailOne,
            'password' => $password
        ]) === null,
        'Old email cannot authenticate'
    );

    checkTest(
        AuthMiddleware::getCurrentUserId()
            === $userOneId,
        'Session preserved after email change'
    );

    // ======================================
    // PHASE 6 - INVALID PROFILE UPDATES
    // ======================================

    $results[] =
        '===== PHASE 6: INPUT VALIDATION =====';

    expectRejected(
        fn() => $profileService->updateProfile([
            'name' => ''
        ]),
        InvalidArgumentException::class,
        'Empty name rejected'
    );

    expectRejected(
        fn() => $profileService->updateProfile([
            'name' => str_repeat('A', 101)
        ]),
        InvalidArgumentException::class,
        'Oversized name rejected'
    );

    expectRejected(
        fn() => $profileService->updateProfile([
            'email' => 'invalid-email'
        ]),
        InvalidArgumentException::class,
        'Invalid email rejected'
    );

    expectRejected(
        fn() => $profileService->updateProfile([
            'email' => $emailTwo,
            'current_password' => $password
        ]),
        InvalidArgumentException::class,
        'Duplicate email rejected'
    );

    expectRejected(
        fn() => $profileService->updateProfile([]),
        InvalidArgumentException::class,
        'Empty update rejected'
    );

    expectRejected(
        fn() => $profileService->updateProfile([
            'name' => ['Invalid']
        ]),
        InvalidArgumentException::class,
        'Malformed name rejected'
    );

    // ======================================
    // PHASE 7 - SECURITY PROTECTION
    // ======================================

    $results[] =
        '===== PHASE 7: SECURITY =====';

    expectRejected(
        fn() => $profileService->updateProfile([
            'role' => 'admin'
        ]),
        InvalidArgumentException::class,
        'Unauthorised role change rejected'
    );

    expectRejected(
        fn() => $profileService->updateProfile([
            'id' => $userTwoId,
            'name' => 'Modified Other User'
        ]),
        InvalidArgumentException::class,
        'User ID manipulation rejected'
    );

    expectRejected(
        fn() => $profileService->updateProfile([
            'password' => 'Unauthorised Password'
        ]),
        InvalidArgumentException::class,
        'Direct password modification rejected'
    );

    expectRejected(
        fn() => $profileService->updateProfile([
            'created_at' => '2000-01-01 00:00:00'
        ]),
        InvalidArgumentException::class,
        'Registration timestamp modification rejected'
    );

    checkTest(
        $userModel->getById($userTwoId)
            === $originalUserTwo,
        'Other user account remains unchanged'
    );

    checkTest(
        $profileService->getProfile()['role']
            === 'user',
        'Authenticated user remains regular user'
    );

    checkTest(
        $profileService->getProfile()['email']
            === $newEmail,
        'Valid email preserved after rejected updates'
    );

    // ======================================
    // PHASE 8 - ACCOUNT INFORMATION
    // ======================================

    $results[] =
        '===== PHASE 8: ACCOUNT INFORMATION =====';

    $account =
        $profileService->getAccountInformation();

    checkTest(
        $account['id'] === $userOneId,
        'Correct account information returned'
    );

    checkTest(
        !empty($account['member_since']),
        'Membership timestamp available'
    );

    checkTest(
        count($account['permissions']) === 13,
        'Correct user permissions returned'
    );

    checkTest(
        $account['session']['remaining_seconds'] > 0,
        'Session lifetime information available'
    );

    checkTest(
        !array_key_exists('password', $account),
        'Account information excludes password'
    );

    // ======================================
    // PHASE 9 - LOGOUT PROTECTION
    // ======================================

    $results[] =
        '===== PHASE 9: LOGOUT PROTECTION =====';

    Session::logout();

    expectRejected(
        fn() => $profileService->getProfile(),
        AuthenticationException::class,
        'Profile access denied after logout'
    );

    expectRejected(
        fn() => $profileService->updateProfile([
            'name' => 'Logged Out User'
        ]),
        AuthenticationException::class,
        'Profile update denied after logout'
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

    if ($userModel !== null) {

        foreach ($temporaryIds as $id) {

            try {

                $userModel->delete($id);

                checkTest(
                    $userModel->getById($id) === null,
                    'Temporary account removed'
                );

            } catch (Throwable $e) {

                $failed++;

                $results[] =
                    '[CLEANUP ERROR] ' .
                    $e->getMessage();
            }
        }

        try {

            if (isset($initialCount)) {

                checkTest(
                    $userModel->countUsers()
                        === $initialCount,
                    'Original user count preserved'
                );
            }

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
echo "       TASTEORA AI PROFILE TESTING        " . PHP_EOL;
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

if ($failed === 0 && $passed === 45) {

    echo PHP_EOL;

    echo "ALL PROFILE TESTS PASSED!" .
        PHP_EOL;

    exit(0);

} else {

    echo PHP_EOL;

    echo "PROFILE TESTS FAILED OR INCOMPLETE." .
        PHP_EOL;

    exit(1);
}