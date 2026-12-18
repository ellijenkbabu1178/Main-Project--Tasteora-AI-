<?php

require_once __DIR__ .
    '/../backend/config/permissions.php';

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

echo PHP_EOL;

echo "==========================================" . PHP_EOL;
echo "       TASTEORA AI RBAC TESTING           " . PHP_EOL;
echo "==========================================" . PHP_EOL;

try {

    // ======================================
    // PHASE 1 - ROLE VALIDATION
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 1: ROLE VALIDATION ====="
        . PHP_EOL;

    checkTest(
        Permission::isValidRole('guest'),
        'Guest role recognised'
    );

    checkTest(
        Permission::isValidRole('user'),
        'User role recognised'
    );

    checkTest(
        Permission::isValidRole('admin'),
        'Administrator role recognised'
    );

    checkTest(
        !Permission::isValidRole('superadmin'),
        'Unknown role rejected'
    );

    checkTest(
        !Permission::isValidRole(''),
        'Empty role rejected'
    );

    checkTest(
        count(Permission::getRoles()) === 3,
        'Exactly three application roles'
    );

    // ======================================
    // PHASE 2 - GUEST PERMISSIONS
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 2: GUEST PERMISSIONS ====="
        . PHP_EOL;

    checkTest(
        Permission::hasPermission(
            'guest',
            'recipe.view'
        ),
        'Guest can browse recipes'
    );

    checkTest(
        Permission::hasPermission(
            'guest',
            'recipe.search'
        ),
        'Guest can search recipes'
    );

    checkTest(
        Permission::hasPermission(
            'guest',
            'ai.recommend'
        ),
        'Guest can access AI recommendations'
    );

    checkTest(
        !Permission::hasPermission(
            'guest',
            'favourite.manage'
        ),
        'Guest cannot manage favourites'
    );

    checkTest(
        !Permission::hasPermission(
            'guest',
            'submission.create'
        ),
        'Guest cannot submit recipes'
    );

    checkTest(
        !Permission::hasPermission(
            'guest',
            'admin.dashboard'
        ),
        'Guest cannot access admin dashboard'
    );

    checkTest(
        Permission::countPermissions('guest') === 6,
        'Guest has six permissions'
    );

    // ======================================
    // PHASE 3 - USER PERMISSIONS
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 3: USER PERMISSIONS ====="
        . PHP_EOL;

    checkTest(
        Permission::hasPermission(
            'user',
            'recipe.view'
        ),
        'User inherits guest permissions'
    );

    checkTest(
        Permission::hasPermission(
            'user',
            'favourite.manage'
        ),
        'User can manage favourites'
    );

    checkTest(
        Permission::hasPermission(
            'user',
            'review.create'
        ),
        'User can write reviews'
    );

    checkTest(
        Permission::hasPermission(
            'user',
            'submission.create'
        ),
        'User can submit recipes'
    );

    checkTest(
        Permission::hasPermission(
            'user',
            'profile.manage'
        ),
        'User can manage profile'
    );

    checkTest(
        !Permission::hasPermission(
            'user',
            'recipe.delete'
        ),
        'User cannot delete published recipes'
    );

    checkTest(
        !Permission::hasPermission(
            'user',
            'submission.approve'
        ),
        'User cannot approve submissions'
    );

    checkTest(
        !Permission::hasPermission(
            'user',
            'user.manage'
        ),
        'User cannot manage other users'
    );

    checkTest(
        Permission::countPermissions('user') === 13,
        'User has thirteen permissions'
    );

    // ======================================
    // PHASE 4 - ADMIN PERMISSIONS
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 4: ADMIN PERMISSIONS ====="
        . PHP_EOL;

    checkTest(
        Permission::hasPermission(
            'admin',
            'recipe.view'
        ),
        'Admin inherits guest permissions'
    );

    checkTest(
        Permission::hasPermission(
            'admin',
            'favourite.manage'
        ),
        'Admin inherits user permissions'
    );

    checkTest(
        Permission::hasPermission(
            'admin',
            'recipe.create'
        ),
        'Admin can create published recipes'
    );

    checkTest(
        Permission::hasPermission(
            'admin',
            'recipe.update'
        ),
        'Admin can update published recipes'
    );

    checkTest(
        Permission::hasPermission(
            'admin',
            'recipe.delete'
        ),
        'Admin can delete published recipes'
    );

    checkTest(
        Permission::hasPermission(
            'admin',
            'submission.approve'
        ),
        'Admin can approve submissions'
    );

    checkTest(
        Permission::hasPermission(
            'admin',
            'submission.reject'
        ),
        'Admin can reject submissions'
    );

    checkTest(
        Permission::hasPermission(
            'admin',
            'user.manage'
        ),
        'Admin can manage users'
    );

    checkTest(
        Permission::countPermissions('admin') === 21,
        'Admin has twenty-one permissions'
    );

    // ======================================
    // PHASE 5 - MULTIPLE PERMISSIONS
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 5: MULTIPLE PERMISSIONS ====="
        . PHP_EOL;

    checkTest(
        Permission::hasAllPermissions(
            'admin',
            [
                'recipe.create',
                'recipe.update',
                'recipe.delete'
            ]
        ),
        'Admin has all recipe management permissions'
    );

    checkTest(
        !Permission::hasAllPermissions(
            'user',
            [
                'recipe.view',
                'recipe.delete'
            ]
        ),
        'User does not have all required permissions'
    );

    checkTest(
        Permission::hasAnyPermission(
            'user',
            [
                'recipe.delete',
                'recipe.view'
            ]
        ),
        'User has at least one required permission'
    );

    checkTest(
        !Permission::hasAnyPermission(
            'guest',
            [
                'recipe.delete',
                'user.manage'
            ]
        ),
        'Guest has none of the admin permissions'
    );

    checkTest(
        !Permission::hasAllPermissions(
            'admin',
            []
        ),
        'Empty all-permissions request denied'
    );

    checkTest(
        !Permission::hasAnyPermission(
            'admin',
            []
        ),
        'Empty any-permission request denied'
    );

    // ======================================
    // PHASE 6 - SECURITY TESTING
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 6: SECURITY TESTING ====="
        . PHP_EOL;

    checkTest(
        !Permission::hasPermission(
            'superadmin',
            'recipe.delete'
        ),
        'Unknown role receives no privileges'
    );

    checkTest(
        !Permission::hasPermission(
            'admin',
            'unknown.permission'
        ),
        'Unknown permission denied'
    );

    checkTest(
        !Permission::hasPermission(
            'ADMIN',
            'recipe.delete'
        ),
        'Role names are case-sensitive'
    );

    checkTest(
        !Permission::hasAllPermissions(
            'admin',
            [123]
        ),
        'Invalid permission data rejected'
    );

    checkTest(
        !Permission::hasAnyPermission(
            'admin',
            ['recipe.view', 123]
        ),
        'Malformed permission list rejected'
    );

    checkTest(
        Permission::isAdmin('admin'),
        'Administrator correctly identified'
    );

    checkTest(
        !Permission::isAdmin('user'),
        'Regular user is not an administrator'
    );

    checkTest(
        Permission::isRegisteredUser('user'),
        'Registered user correctly identified'
    );

    checkTest(
        Permission::isRegisteredUser('admin'),
        'Admin is also a registered user'
    );

    checkTest(
        !Permission::isRegisteredUser('guest'),
        'Guest is not a registered user'
    );

    // ======================================
    // PHASE 7 - PERMISSION INTEGRITY
    // ======================================

    echo PHP_EOL;
    echo "===== PHASE 7: PERMISSION INTEGRITY ====="
        . PHP_EOL;

    $adminPermissions =
        Permission::getPermissions('admin');

    checkTest(
        count($adminPermissions) ===
        count(array_unique($adminPermissions)),
        'No duplicate administrator permissions'
    );

    checkTest(
        empty(
            array_diff(
                Permission::getPermissions('guest'),
                Permission::getPermissions('user')
            )
        ),
        'User inherits all guest permissions'
    );

    checkTest(
        empty(
            array_diff(
                Permission::getPermissions('user'),
                Permission::getPermissions('admin')
            )
        ),
        'Admin inherits all user permissions'
    );

    checkTest(
        Permission::getPermissions('invalid') === [],
        'Invalid role receives empty permission list'
    );

} catch (Throwable $e) {

    $failed++;

    echo "[ERROR] " .
        $e->getMessage() .
        PHP_EOL;
}

// ==========================================
// FINAL TEST SUMMARY
// ==========================================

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

if ($failed === 0 && $passed === 51) {

    echo PHP_EOL;

    echo "ALL RBAC TESTS PASSED!" .
        PHP_EOL;

    exit(0);

} else {

    echo PHP_EOL;

    echo "RBAC TESTS FAILED OR INCOMPLETE." .
        PHP_EOL;

    exit(1);
}