<?php

require_once __DIR__ .
    '/../backend/middleware/AuthMiddleware.php';

require_once __DIR__ .
    '/../backend/config/database.php';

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
// EXPECT ACCESS DENIAL
// ==========================================

function expectDenied(
    callable $operation,
    int $expectedCode,
    string $message
): void {

    try {

        $operation();

        checkTest(false, $message);

    } catch (
        AuthenticationException |
        AuthorizationException $e
    ) {

        checkTest(
            $e->getCode() === $expectedCode,
            $message
        );
    }
}

try {

    $userModel = new User();

    $pdo = getDatabaseConnection();

    $initialCount = $userModel->countUsers();

    // ======================================
    // PHASE 1 - GUEST ACCESS
    // ======================================

    $results[] =
        '===== PHASE 1: GUEST ACCESS =====';

    Session::start();

    checkTest(
        !AuthMiddleware::isAuthenticated(),
        'Guest is not authenticated'
    );

    checkTest(
        AuthMiddleware::getCurrentRole() === 'guest',
        'Guest role correctly identified'
    );

    checkTest(
        AuthMiddleware::getCurrentUser() === null,
        'Guest has no user account'
    );

    checkTest(
        AuthMiddleware::hasPermission('recipe.view'),
        'Guest can browse recipes'
    );

    expectDenied(
        fn() => AuthMiddleware::requireLogin(),
        401,
        'Guest login requirement enforced'
    );

    expectDenied(
        fn() => AuthMiddleware::requireAdmin(),
        401,
        'Guest administrator access denied'
    );

    expectDenied(
        fn() => AuthMiddleware::requirePermission(
            'favourite.manage'
        ),
        401,
        'Guest favourite access denied'
    );

    // ======================================
    // PHASE 2 - CREATE TEMPORARY USERS
    // ======================================

    $results[] =
        '===== PHASE 2: TEST ACCOUNTS =====';

    $testPassword =
        bin2hex(random_bytes(24));

    $regularEmail =
        'middleware-user-' .
        bin2hex(random_bytes(8)) .
        '@example.com';

    $adminEmail =
        'middleware-admin-' .
        bin2hex(random_bytes(8)) .
        '@example.com';

    $regularId = $userModel->create([
        'name' => 'Temporary Middleware User',
        'email' => $regularEmail,
        'password' => $testPassword,
        'confirm_password' => $testPassword
    ]);

    $temporaryIds[] = $regularId;

    $adminId = $userModel->create([
        'name' => 'Temporary Middleware Admin',
        'email' => $adminEmail,
        'password' => $testPassword,
        'confirm_password' => $testPassword
    ]);

    $temporaryIds[] = $adminId;

    // Assign admin role for local testing only.

    $statement = $pdo->prepare(
        "UPDATE users
         SET role = :role
         WHERE id = :id"
    );

    $statement->execute([
        'role' => 'admin',
        'id' => $adminId
    ]);

    checkTest(
        $regularId !== $adminId,
        'Separate test accounts created'
    );

    checkTest(
        $userModel->getById($adminId)['role']
            === 'admin',
        'Temporary admin role assigned'
    );

    // ======================================
    // PHASE 3 - REGISTERED USER ACCESS
    // ======================================

    $results[] =
        '===== PHASE 3: REGISTERED USER =====';

    $regularUser = $userModel->authenticate([
        'email' => $regularEmail,
        'password' => $testPassword
    ]);

    if ($regularUser === null) {

        throw new RuntimeException(
            'Unable to authenticate test user.'
        );
    }

    Session::login($regularUser);

    checkTest(
        AuthMiddleware::isAuthenticated(),
        'Registered user authenticated'
    );

    checkTest(
        AuthMiddleware::getCurrentUserId()
            === $regularId,
        'Correct user ID retrieved'
    );

    checkTest(
        AuthMiddleware::getCurrentRole() === 'user',
        'Registered user role identified'
    );

    checkTest(
        !AuthMiddleware::isAdmin(),
        'Regular user is not an administrator'
    );

    checkTest(
        AuthMiddleware::hasPermission(
            'favourite.manage'
        ),
        'Registered user can manage favourites'
    );

    checkTest(
        AuthMiddleware::hasPermission(
            'submission.create'
        ),
        'Registered user can submit recipes'
    );

    checkTest(
        (int) AuthMiddleware::requireLogin()['id']
            === $regularId,
        'Login requirement successfully satisfied'
    );

    expectDenied(
        fn() => AuthMiddleware::requireAdmin(),
        403,
        'Regular user cannot access admin dashboard'
    );

    expectDenied(
        fn() => AuthMiddleware::requirePermission(
            'recipe.delete'
        ),
        403,
        'Regular user cannot delete published recipes'
    );

    // ======================================
    // PHASE 4 - OWNERSHIP PROTECTION
    // ======================================

    $results[] =
        '===== PHASE 4: OWNERSHIP =====';

    checkTest(
        AuthMiddleware::isOwner($regularId),
        'Own resource correctly recognised'
    );

    checkTest(
        !AuthMiddleware::isOwner($adminId),
        'Another user resource correctly identified'
    );

    checkTest(
        (int) AuthMiddleware::requireOwner(
            $regularId
        )['id'] === $regularId,
        'User can access own resource'
    );

    expectDenied(
        fn() => AuthMiddleware::requireOwner(
            $adminId
        ),
        403,
        'User cannot access another user resource'
    );

    expectDenied(
        fn() => AuthMiddleware::requireOwnerOrAdmin(
            $adminId
        ),
        403,
        'Regular user cannot bypass ownership'
    );

    expectDenied(
        fn() => AuthMiddleware::requireOwner(0),
        403,
        'Invalid resource owner rejected'
    );

    // ======================================
    // PHASE 5 - MULTIPLE PERMISSIONS
    // ======================================

    $results[] =
        '===== PHASE 5: MULTIPLE PERMISSIONS =====';

    AuthMiddleware::requireAllPermissions([
        'recipe.view',
        'favourite.manage'
    ]);

    checkTest(
        true,
        'All permitted actions accepted'
    );

    expectDenied(
        fn() => AuthMiddleware::requireAllPermissions([
            'recipe.view',
            'recipe.delete'
        ]),
        403,
        'Restricted permission combination denied'
    );

    AuthMiddleware::requireAnyPermission([
        'recipe.delete',
        'recipe.view'
    ]);

    checkTest(
        true,
        'At least one permitted action accepted'
    );

    expectDenied(
        fn() => AuthMiddleware::requireAnyPermission([
            'recipe.delete',
            'user.manage'
        ]),
        403,
        'Entirely restricted actions denied'
    );

    // ======================================
    // PHASE 6 - ADMINISTRATOR ACCESS
    // ======================================

    $results[] =
        '===== PHASE 6: ADMIN ACCESS =====';

    Session::logout();

    $adminUser = $userModel->authenticate([
        'email' => $adminEmail,
        'password' => $testPassword
    ]);

    if ($adminUser === null) {

        throw new RuntimeException(
            'Unable to authenticate test admin.'
        );
    }

    Session::login($adminUser);

    checkTest(
        AuthMiddleware::isAuthenticated(),
        'Administrator authenticated'
    );

    checkTest(
        AuthMiddleware::isAdmin(),
        'Administrator correctly identified'
    );

    checkTest(
        AuthMiddleware::getCurrentRole() === 'admin',
        'Administrator role retrieved'
    );

    checkTest(
        (int) AuthMiddleware::requireAdmin()['id']
            === $adminId,
        'Administrator access granted'
    );

    checkTest(
        AuthMiddleware::hasPermission(
            'recipe.delete'
        ),
        'Administrator can delete recipes'
    );

    checkTest(
        AuthMiddleware::hasPermission(
            'submission.approve'
        ),
        'Administrator can approve submissions'
    );

    checkTest(
        count(
            AuthMiddleware::getCurrentPermissions()
        ) === 21,
        'Administrator has all 21 permissions'
    );

    checkTest(
        (int) AuthMiddleware::requireOwnerOrAdmin(
            $regularId
        )['id'] === $adminId,
        'Explicit admin ownership override works'
    );

    expectDenied(
        fn() => AuthMiddleware::requireOwner(
            $regularId
        ),
        403,
        'Strict ownership applies even to admins'
    );

    // ======================================
    // PHASE 7 - LIVE ROLE CHANGES
    // ======================================

    $results[] =
        '===== PHASE 7: LIVE ROLE CHANGES =====';

    // Demote the temporary administrator.

    $statement->execute([
        'role' => 'user',
        'id' => $adminId
    ]);

    checkTest(
        AuthMiddleware::getCurrentRole() === 'user',
        'Role change immediately recognised'
    );

    checkTest(
        !AuthMiddleware::isAdmin(),
        'Previous admin privileges removed'
    );

    expectDenied(
        fn() => AuthMiddleware::requireAdmin(),
        403,
        'Demoted administrator denied access'
    );

    // Restore the temporary administrator.

    $statement->execute([
        'role' => 'admin',
        'id' => $adminId
    ]);

    checkTest(
        AuthMiddleware::isAdmin(),
        'Restored administrator role recognised'
    );

    // ======================================
    // PHASE 8 - DELETED ACCOUNT PROTECTION
    // ======================================

    $results[] =
        '===== PHASE 8: DELETED ACCOUNT =====';

    checkTest(
        $userModel->delete($adminId),
        'Temporary authenticated account deleted'
    );

    checkTest(
        !AuthMiddleware::isAuthenticated(),
        'Deleted account loses authentication'
    );

    checkTest(
        AuthMiddleware::getCurrentRole() === 'guest',
        'Deleted account returns to guest state'
    );

    expectDenied(
        fn() => AuthMiddleware::requireAdmin(),
        401,
        'Deleted account cannot access admin features'
    );

    // ======================================
    // PHASE 9 - SESSION CLEANUP
    // ======================================

    $results[] =
        '===== PHASE 9: SESSION CLEANUP =====';

    Session::logout();

    checkTest(
        !AuthMiddleware::isAuthenticated(),
        'Logout removes authentication'
    );

    checkTest(
        AuthMiddleware::getCurrentUserId() === null,
        'Logged-out user has no authenticated ID'
    );

} catch (Throwable $e) {

    $failed++;

    $results[] =
        '[ERROR] ' . $e->getMessage();

} finally {

    // ======================================
    // REMOVE TEMPORARY TEST ACCOUNTS
    // ======================================

    $results[] =
        '===== PHASE 10: DATABASE CLEANUP =====';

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

                if (
                    $userModel->getById($id) !== null
                ) {

                    $userModel->delete($id);
                }

            } catch (Throwable $e) {

                $failed++;

                $results[] =
                    '[ACCOUNT CLEANUP ERROR] ' .
                    $e->getMessage();
            }
        }

        try {

            if (isset($initialCount)) {

                checkTest(
                    $userModel->countUsers()
                        === $initialCount,
                    'Original database user count preserved'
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
echo "     TASTEORA AI AUTH MIDDLEWARE TEST      " . PHP_EOL;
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

if ($failed === 0 && $passed === 48) {

    echo PHP_EOL;

    echo "ALL AUTH MIDDLEWARE TESTS PASSED!" .
        PHP_EOL;

    exit(0);

} else {

    echo PHP_EOL;

    echo "AUTH MIDDLEWARE TESTS FAILED OR INCOMPLETE." .
        PHP_EOL;

    exit(1);
}