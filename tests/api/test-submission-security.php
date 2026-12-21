<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../../backend/config/database.php';

const API_BASE = 'http://tasteora.local/api/v1';

$passed = 0;
$failed = 0;

$pdo = null;
$baseline = null;

$temporaryUsers = [];
$cookieFiles = [];
$temporaryRecipes = [];

$token = bin2hex(random_bytes(12));

$tables = [
    'users',
    'recipes',
    'ingredients',
    'recipe_ingredients',
    'favourites',
    'ratings_reviews',
    'recipe_submissions'
];

/*
|--------------------------------------------------------------------------
| Assertion helper
|--------------------------------------------------------------------------
*/

function check(
    string $label,
    bool $condition
): void {

    global $passed, $failed;

    echo ($condition ? '[PASS] ' : '[FAIL] ')
        . $label . PHP_EOL;

    if ($condition) {
        $passed++;
    } else {
        $failed++;
    }
}

/*
|--------------------------------------------------------------------------
| Database snapshot
|--------------------------------------------------------------------------
*/

function getTableCounts(
    PDO $pdo,
    array $tables
): array {

    $counts = [];

    foreach ($tables as $table) {

        $counts[$table] = (int) $pdo
            ->query(
                "SELECT COUNT(*) FROM `{$table}`"
            )
            ->fetchColumn();
    }

    return $counts;
}

/*
|--------------------------------------------------------------------------
| Independent browser session
|--------------------------------------------------------------------------
*/

function createCookieFile(): string
{
    global $cookieFiles;

    $file = tempnam(
        sys_get_temp_dir(),
        'tasteora_security_'
    );

    if ($file === false) {

        throw new RuntimeException(
            'Cookie file creation failed.'
        );
    }

    $cookieFiles[] = $file;

    return $file;
}

/*
|--------------------------------------------------------------------------
| HTTP request helper
|--------------------------------------------------------------------------
*/

function request(
    string $method,
    string $path,
    string $cookieFile,
    ?array $body = null,
    ?string $csrfToken = null,
    array $extraHeaders = [],
    ?string $rawBody = null,
    string $contentType = 'application/json'
): array {

    $headers = [
        'Accept: application/json'
    ];

    if (
        $body !== null ||
        $rawBody !== null
    ) {

        $headers[] =
            'Content-Type: ' . $contentType;
    }

    if ($csrfToken !== null) {

        $headers[] =
            'X-CSRF-Token: ' . $csrfToken;
    }

    $headers = array_merge(
        $headers,
        $extraHeaders
    );

    $curl = curl_init(
        API_BASE . $path
    );

    if ($curl === false) {

        throw new RuntimeException(
            'cURL initialisation failed.'
        );
    }

    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_PROXY => ''
    ]);

    if ($rawBody !== null) {

        curl_setopt(
            $curl,
            CURLOPT_POSTFIELDS,
            $rawBody
        );

    } elseif ($body !== null) {

        curl_setopt(
            $curl,
            CURLOPT_POSTFIELDS,

            json_encode(
                (object) $body,
                JSON_THROW_ON_ERROR |
                JSON_UNESCAPED_UNICODE
            )
        );
    }

    try {

        $response = curl_exec($curl);

        if ($response === false) {

            throw new RuntimeException(
                'HTTP request failed: ' .
                curl_error($curl)
            );
        }

        $status = (int) curl_getinfo(
            $curl,
            CURLINFO_HTTP_CODE
        );

        $json = json_decode(
            $response,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if (!is_array($json)) {

            throw new RuntimeException(
                'Invalid API response.'
            );
        }

        return [
            'status' => $status,
            'json' => $json
        ];

    } finally {

        curl_setopt(
            $curl,
            CURLOPT_COOKIELIST,
            'FLUSH'
        );

        unset($curl);
    }
}

/*
|--------------------------------------------------------------------------
| HTTP status assertion
|--------------------------------------------------------------------------
*/

function expectStatus(
    string $label,
    array $response,
    int $expected
): void {

    check(
        "{$label}: HTTP {$expected}",

        $response['status'] === $expected
    );

    if ($response['status'] !== $expected) {

        echo "Received HTTP: "
            . $response['status']
            . PHP_EOL;
    }

    check(
        "{$label}: response success flag correct",

        ($response['json']['success'] ?? null)
            === ($expected < 400)
    );
}

/*
|--------------------------------------------------------------------------
| Obtain CSRF token
|--------------------------------------------------------------------------
*/

function getCsrfToken(
    string $cookieFile
): string {

    $response = request(
        'GET',
        '/csrf-token',
        $cookieFile
    );

    $csrf = $response['json']['data']
        ['csrf_token'] ?? null;

    if (
        $response['status'] !== 200 ||
        !is_string($csrf) ||
        !preg_match('/^[a-f0-9]{64}$/D', $csrf)
    ) {

        throw new RuntimeException(
            'Unable to obtain CSRF token.'
        );
    }

    return $csrf;
}

/*
|--------------------------------------------------------------------------
| Create temporary account
|--------------------------------------------------------------------------
*/

function createUser(
    PDO $pdo,
    string $email,
    string $name,
    string $role = 'user'
): array {

    $password =
        'Tasteora!' .
        bin2hex(random_bytes(20));

    $statement = $pdo->prepare(
        "INSERT INTO users
            (name, email, password, role)
         VALUES
            (:name, :email, :password, :role)"
    );

    $statement->execute([
        'name' => $name,
        'email' => $email,
        'password' => password_hash(
            $password,
            PASSWORD_BCRYPT
        ),
        'role' => $role
    ]);

    return [
        'id' => (int) $pdo->lastInsertId(),
        'email' => $email,
        'password' => $password,
        'role' => $role
    ];
}

/*
|--------------------------------------------------------------------------
| Authenticate through HTTP
|--------------------------------------------------------------------------
*/

function login(
    array $user,
    string $cookieFile
): string {

    $csrf = getCsrfToken($cookieFile);

    $response = request(
        'POST',
        '/auth/login',
        $cookieFile,
        [
            'email' => $user['email'],
            'password' => $user['password']
        ],
        $csrf
    );

    if (
        $response['status'] !== 200 ||

        ($response['json']['success'] ?? false)
            !== true
    ) {

        throw new RuntimeException(
            'Temporary user login failed.'
        );
    }

    $me = request(
        'GET',
        '/auth/me',
        $cookieFile
    );

    if (
        $me['status'] !== 200 ||

        (int) (
            $me['json']['data']['user']['id']
            ?? 0
        ) !== $user['id']
    ) {

        throw new RuntimeException(
            'Authenticated identity mismatch.'
        );
    }

    return getCsrfToken($cookieFile);
}

/*
|--------------------------------------------------------------------------
| Valid recipe submission
|--------------------------------------------------------------------------
*/

function submissionData(
    string $title
): array {

    return [
        'title' => $title,

        'description' =>
            'Temporary security test recipe.',

        'ingredients' => [
            [
                'name' => 'Coconut',
                'quantity' => '1',
                'unit' => 'cup'
            ],
            [
                'name' => 'Rice Flour',
                'quantity' => '2',
                'unit' => 'cups'
            ]
        ],

        'instructions' =>
            'Prepare and cook the ingredients.',

        'prep_time' => 15,
        'cooking_time' => 20,
        'servings' => 4,
        'difficulty' => 'Easy',
        'region' => 'Kerala',
        'category' => 'Breakfast',
        'dietary_type' => 'Vegan'
    ];
}

/*
|--------------------------------------------------------------------------
| Retrieve submission directly from database
|--------------------------------------------------------------------------
*/

function getSubmission(
    PDO $pdo,
    int $id
): ?array {

    $statement = $pdo->prepare(
        "SELECT *
         FROM recipe_submissions
         WHERE id = :id"
    );

    $statement->execute([
        'id' => $id
    ]);

    $record = $statement->fetch(
        PDO::FETCH_ASSOC
    );

    return $record === false
        ? null
        : $record;
}

/*
|--------------------------------------------------------------------------
| Verify response privacy
|--------------------------------------------------------------------------
*/

function containsField(
    array $data,
    string $field
): bool {

    foreach ($data as $key => $value) {

        if ($key === $field) {
            return true;
        }

        if (
            is_array($value) &&
            containsField($value, $field)
        ) {

            return true;
        }
    }

    return false;
}

function checkPrivacy(
    string $label,
    array $data
): void {

    foreach ([
        'password',
        'password_hash',
        'session_id',
        'admin_notes',
        'stack_trace',
        'sql'
    ] as $field) {

        check(
            "{$label} excludes {$field}",

            !containsField($data, $field)
        );
    }
}

/*
|--------------------------------------------------------------------------
| Verify denied operation preserves records
|--------------------------------------------------------------------------
*/

function checkDeniedMutation(
    PDO $pdo,
    string $label,
    callable $operation,
    int $expectedStatus,
    int $submissionId,
    array $tables
): void {

    $before = getSubmission(
        $pdo,
        $submissionId
    );

    $counts = getTableCounts(
        $pdo,
        $tables
    );

    expectStatus(
        $label,
        $operation(),
        $expectedStatus
    );

    check(
        "{$label}: submission unchanged",

        getSubmission(
            $pdo,
            $submissionId
        ) === $before
    );

    check(
        "{$label}: table counts unchanged",

        getTableCounts(
            $pdo,
            $tables
        ) === $counts
    );
}

/*
|--------------------------------------------------------------------------
| Start security tests
|--------------------------------------------------------------------------
*/

echo "========================================\n";
echo "TASTEORA AI\n";
echo "SUBMISSION API SECURITY TESTS\n";
echo "========================================\n";

try {

    if (!extension_loaded('curl')) {

        throw new RuntimeException(
            'PHP cURL extension is unavailable.'
        );
    }

    $pdo = getDatabaseConnection();

    if (
        $pdo->query(
            'SELECT DATABASE()'
        )->fetchColumn() !== 'tasteora_ai'
    ) {

        throw new RuntimeException(
            'Unexpected database selected.'
        );
    }

    $baseline = getTableCounts(
        $pdo,
        $tables
    );

    /*
    |--------------------------------------------------------------------------
    | 1. Independent HTTP sessions
    |--------------------------------------------------------------------------
    */

    $guestCookie = createCookieFile();
    $cookieA = createCookieFile();
    $cookieB = createCookieFile();
    $adminCookie = createCookieFile();

    expectStatus(
        'API health check',

        request(
            'GET',
            '/health',
            $guestCookie
        ),

        200
    );

    /*
    |--------------------------------------------------------------------------
    | 2. Guest access protection
    |--------------------------------------------------------------------------
    */

    echo "\nGUEST ACCESS TESTS\n";

    $guestPaths = [
        '/submissions',
        '/submissions/pending',
        '/submissions/approved',
        '/submissions/rejected',
        '/submissions/statistics',
        '/submissions/dashboard',
        '/submissions/1',
        '/submissions/1/feedback',
        '/submissions/1/actions'
    ];

    foreach ($guestPaths as $path) {

        expectStatus(
            "Guest GET {$path}",

            request(
                'GET',
                $path,
                $guestCookie
            ),

            401
        );
    }

    $guestCsrf = getCsrfToken(
        $guestCookie
    );

    expectStatus(
        'Guest cannot submit recipe',

        request(
            'POST',
            '/submissions',
            $guestCookie,

            submissionData(
                "Temporary Guest {$token}"
            ),

            $guestCsrf
        ),

        401
    );

    /*
    |--------------------------------------------------------------------------
    | 3. Temporary authenticated accounts
    |--------------------------------------------------------------------------
    */

    $userA = createUser(
        $pdo,
        "submission.security.a.{$token}@example.com",
        'Security Test User A'
    );

    $temporaryUsers[] = $userA;

    $userB = createUser(
        $pdo,
        "submission.security.b.{$token}@example.com",
        'Security Test User B'
    );

    $temporaryUsers[] = $userB;

    $admin = createUser(
        $pdo,
        "submission.security.admin.{$token}@example.com",
        'Security Test Administrator',
        'admin'
    );

    $temporaryUsers[] = $admin;

    $csrfA = login(
        $userA,
        $cookieA
    );

    $csrfB = login(
        $userB,
        $cookieB
    );

    $csrfAdmin = login(
        $admin,
        $adminCookie
    );

    check(
        'Independent CSRF tokens generated',

        count(array_unique([
            $csrfA,
            $csrfB,
            $csrfAdmin
        ])) === 3
    );

    /*
    |--------------------------------------------------------------------------
    | 4. Create valid submission
    |--------------------------------------------------------------------------
    */

    $payload = submissionData(
        "Temporary Security Pending {$token}"
    );

    $created = request(
        'POST',
        '/submissions',
        $cookieA,
        $payload,
        $csrfA
    );

    expectStatus(
        'Authenticated recipe submission',
        $created,
        201
    );

    $submissionId = (int) (
        $created['json']['data']
            ['submission_id'] ?? 0
    );

    if ($submissionId <= 0) {

        throw new RuntimeException(
            'Created submission ID missing.'
        );
    }

    $record = getSubmission(
        $pdo,
        $submissionId
    );

    check(
        'Submission belongs to authenticated user',

        (int) ($record['user_id'] ?? 0)
            === $userA['id']
    );

    check(
        'New submission status is Pending',

        ($record['status'] ?? null)
            === 'Pending'
    );

    $path = "/submissions/{$submissionId}";

    /*
    |--------------------------------------------------------------------------
    | 5. Ownership protection
    |--------------------------------------------------------------------------
    */

    echo "\nOWNERSHIP SECURITY TESTS\n";

    foreach ([
        $path,
        $path . '/feedback',
        $path . '/actions'
    ] as $privatePath) {

        expectStatus(
            "Owner can access {$privatePath}",

            request(
                'GET',
                $privatePath,
                $cookieA
            ),

            200
        );

        expectStatus(
            "Other user cannot access {$privatePath}",

            request(
                'GET',
                $privatePath,
                $cookieB
            ),

            404
        );

        expectStatus(
            "Admin personal API cannot access {$privatePath}",

            request(
                'GET',
                $privatePath,
                $adminCookie
            ),

            404
        );
    }

    checkDeniedMutation(
        $pdo,
        'User B cannot edit User A submission',

        fn() => request(
            'PATCH',
            $path,
            $cookieB,
            ['title' => 'Unauthorised modification'],
            $csrfB
        ),

        404,
        $submissionId,
        $tables
    );

    checkDeniedMutation(
        $pdo,
        'User B cannot withdraw User A submission',

        fn() => request(
            'DELETE',
            $path,
            $cookieB,
            null,
            $csrfB
        ),

        404,
        $submissionId,
        $tables
    );

    checkDeniedMutation(
        $pdo,
        'Admin cannot edit through personal API',

        fn() => request(
            'PATCH',
            $path,
            $adminCookie,
            ['title' => 'Unauthorised admin edit'],
            $csrfAdmin
        ),

        404,
        $submissionId,
        $tables
    );

    checkDeniedMutation(
        $pdo,
        'Admin cannot withdraw another user submission',

        fn() => request(
            'DELETE',
            $path,
            $adminCookie,
            null,
            $csrfAdmin
        ),

        404,
        $submissionId,
        $tables
    );

    /*
    |--------------------------------------------------------------------------
    | 6. CSRF protection
    |--------------------------------------------------------------------------
    */

    echo "\nCSRF SECURITY TESTS\n";

    $invalidTokens = [
        'Missing token' => null,
        'Malformed token' => 'invalid-token',
        'Random token' => bin2hex(random_bytes(32)),
        'Other user token' => $csrfB
    ];

    foreach ($invalidTokens as $label => $invalid) {

        checkDeniedMutation(
            $pdo,
            "{$label} blocks update",

            fn() => request(
                'PATCH',
                $path,
                $cookieA,
                ['title' => 'Blocked CSRF update'],
                $invalid
            ),

            403,
            $submissionId,
            $tables
        );

        checkDeniedMutation(
            $pdo,
            "{$label} blocks withdrawal",

            fn() => request(
                'DELETE',
                $path,
                $cookieA,
                null,
                $invalid
            ),

            403,
            $submissionId,
            $tables
        );

        $before = getTableCounts(
            $pdo,
            $tables
        );

        expectStatus(
            "{$label} blocks submission creation",

            request(
                'POST',
                '/submissions',
                $cookieA,
                $payload,
                $invalid
            ),

            403
        );

        check(
            "{$label}: no new database records",

            getTableCounts(
                $pdo,
                $tables
            ) === $before
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 7. Cross-origin request protection
    |--------------------------------------------------------------------------
    */

    echo "\nORIGIN SECURITY TESTS\n";

    checkDeniedMutation(
        $pdo,
        'Untrusted origin blocked',

        fn() => request(
            'PATCH',
            $path,
            $cookieA,
            ['title' => 'Cross-origin modification'],
            $csrfA,
            ['Origin: https://untrusted.example']
        ),

        403,
        $submissionId,
        $tables
    );

    /*
    |--------------------------------------------------------------------------
    | 8. Protected field injection
    |--------------------------------------------------------------------------
    */

    echo "\nPROTECTED FIELD TESTS\n";

    $protectedFields = [
        'id' => 999999,
        'user_id' => $userB['id'],
        'status' => 'Approved',
        'reviewed_by' => $admin['id'],
        'reviewed_at' => '2026-12-21 12:00:00',
        'rejection_reason' => 'Injected reason',
        'published_recipe_id' => 1,
        'submitted_at' => '2026-01-01 12:00:00',
        'role' => 'admin',
        'workflow_status' => 'Approved',
        'admin_notes' => 'Injected private note'
    ];

    foreach ($protectedFields as $field => $value) {

        $before = getTableCounts(
            $pdo,
            $tables
        );

        expectStatus(
            "Creation rejects protected field {$field}",

            request(
                'POST',
                '/submissions',
                $cookieA,

                array_merge(
                    $payload,
                    [$field => $value]
                ),

                $csrfA
            ),

            422
        );

        check(
            "Protected field {$field}: no new records",

            getTableCounts(
                $pdo,
                $tables
            ) === $before
        );

        checkDeniedMutation(
            $pdo,
            "Update rejects protected field {$field}",

            fn() => request(
                'PATCH',
                $path,
                $cookieA,
                [$field => $value],
                $csrfA
            ),

            422,
            $submissionId,
            $tables
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 9. Invalid input protection
    |--------------------------------------------------------------------------
    */

    echo "\nINPUT VALIDATION TESTS\n";

    $invalidPayloads = [
        'Empty title' => ['title' => ''],
        'Invalid difficulty' => ['difficulty' => 'Unknown'],
        'Negative preparation time' => ['prep_time' => -5],
        'Invalid servings' => ['servings' => 0],
        'Empty ingredients' => ['ingredients' => []],
        'Invalid dietary type' => ['dietary_type' => 'Unknown'],
        'Image path traversal' => ['image' => '../private.php'],
        'Oversized title' => ['title' => str_repeat('A', 201)]
    ];

    foreach ($invalidPayloads as $label => $invalid) {

        checkDeniedMutation(
            $pdo,
            $label,

            fn() => request(
                'PATCH',
                $path,
                $cookieA,
                $invalid,
                $csrfA
            ),

            422,
            $submissionId,
            $tables
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 10. Malformed HTTP requests
    |--------------------------------------------------------------------------
    */

    echo "\nREQUEST FORMAT SECURITY TESTS\n";

    checkDeniedMutation(
        $pdo,
        'Malformed JSON rejected',

        fn() => request(
            'PATCH',
            $path,
            $cookieA,
            null,
            $csrfA,
            [],
            '{"title":'
        ),

        400,
        $submissionId,
        $tables
    );

    checkDeniedMutation(
        $pdo,
        'Unsupported content type rejected',

        fn() => request(
            'PATCH',
            $path,
            $cookieA,
            null,
            $csrfA,
            [],
            'title=Invalid',
            'text/plain'
        ),

        415,
        $submissionId,
        $tables
    );

    expectStatus(
        'Unsupported PUT method rejected',

        request(
            'PUT',
            $path,
            $cookieA,
            ['title' => 'Invalid method'],
            $csrfA
        ),

        405
    );

    /*
    |--------------------------------------------------------------------------
    | 11. Invalid identifier protection
    |--------------------------------------------------------------------------
    */

    echo "\nIDENTIFIER SECURITY TESTS\n";

    foreach ([
        '0',
        '-1',
        'abc',
        '2147483648',
        '1%20OR%201%3D1'
    ] as $invalidId) {

        expectStatus(
            "Invalid submission ID {$invalidId}",

            request(
                'GET',
                "/submissions/{$invalidId}",
                $cookieA
            ),

            422
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 12. Valid update still works
    |--------------------------------------------------------------------------
    */

    $updatedTitle =
        "Temporary Security Updated {$token}";

    expectStatus(
        'Valid authenticated update succeeds',

        request(
            'PATCH',
            $path,
            $cookieA,
            ['title' => $updatedTitle],
            $csrfA
        ),

        200
    );

    $updated = getSubmission(
        $pdo,
        $submissionId
    );

    check(
        'Valid title update saved',

        ($updated['title'] ?? null)
            === $updatedTitle
    );

    check(
        'Valid update preserves ownership',

        (int) ($updated['user_id'] ?? 0)
            === $userA['id']
    );

    /*
    |--------------------------------------------------------------------------
    | 13. Rejected submission restrictions
    |--------------------------------------------------------------------------
    */

    echo "\nMODERATION STATUS SECURITY TESTS\n";

    $statement = $pdo->prepare(
        "UPDATE recipe_submissions

         SET status = 'Rejected',
             reviewed_by = :reviewer,
             reviewed_at = NOW(),
             rejection_reason = :reason

         WHERE id = :id
           AND user_id = :owner
           AND status = 'Pending'"
    );

    $statement->execute([
        'reviewer' => $admin['id'],
        'reason' => 'Temporary security review.',
        'id' => $submissionId,
        'owner' => $userA['id']
    ]);

    if ($statement->rowCount() !== 1) {

        throw new RuntimeException(
            'Rejected fixture creation failed.'
        );
    }

    checkDeniedMutation(
        $pdo,
        'Owner cannot edit rejected submission',

        fn() => request(
            'PATCH',
            $path,
            $cookieA,
            ['title' => 'Blocked rejected edit'],
            $csrfA
        ),

        409,
        $submissionId,
        $tables
    );

    checkDeniedMutation(
        $pdo,
        'Owner cannot withdraw rejected submission',

        fn() => request(
            'DELETE',
            $path,
            $cookieA,
            null,
            $csrfA
        ),

        409,
        $submissionId,
        $tables
    );

    /*
    |--------------------------------------------------------------------------
    | 14. Approved submission restrictions
    |--------------------------------------------------------------------------
    */

    $approvedResponse = request(
        'POST',
        '/submissions',
        $cookieA,

        submissionData(
            "Temporary Security Approved {$token}"
        ),

        $csrfA
    );

    expectStatus(
        'Approved test fixture submission created',
        $approvedResponse,
        201
    );

    $approvedId = (int) (
        $approvedResponse['json']['data']
            ['submission_id'] ?? 0
    );

    if ($approvedId <= 0) {

        throw new RuntimeException(
            'Approved fixture ID missing.'
        );
    }

    $recipeTitle =
        "Temporary Security Published {$token}";

    $pdo->beginTransaction();

    try {

        $statement = $pdo->prepare(
            "INSERT INTO recipes
                (title, instructions, created_by)
             VALUES
                (:title, :instructions, :owner)"
        );

        $statement->execute([
            'title' => $recipeTitle,
            'instructions' =>
                'Temporary test instructions.',
            'owner' => $userA['id']
        ]);

        $recipeId = (int) $pdo->lastInsertId();

        $statement = $pdo->prepare(
            "UPDATE recipe_submissions

             SET status = 'Approved',
                 reviewed_by = :reviewer,
                 reviewed_at = NOW(),
                 published_recipe_id = :recipe

             WHERE id = :id
               AND user_id = :owner
               AND status = 'Pending'"
        );

        $statement->execute([
            'reviewer' => $admin['id'],
            'recipe' => $recipeId,
            'id' => $approvedId,
            'owner' => $userA['id']
        ]);

        if ($statement->rowCount() !== 1) {

            throw new RuntimeException(
                'Approved fixture update failed.'
            );
        }

        $pdo->commit();

        $temporaryRecipes[] = [
            'id' => $recipeId,
            'title' => $recipeTitle
        ];

    } catch (Throwable $exception) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $exception;
    }

    $approvedPath =
        "/submissions/{$approvedId}";

    checkDeniedMutation(
        $pdo,
        'Owner cannot edit approved submission',

        fn() => request(
            'PATCH',
            $approvedPath,
            $cookieA,
            ['title' => 'Blocked approved edit'],
            $csrfA
        ),

        409,
        $approvedId,
        $tables
    );

    checkDeniedMutation(
        $pdo,
        'Owner cannot withdraw approved submission',

        fn() => request(
            'DELETE',
            $approvedPath,
            $cookieA,
            null,
            $csrfA
        ),

        409,
        $approvedId,
        $tables
    );

    /*
    |--------------------------------------------------------------------------
    | 15. Response privacy
    |--------------------------------------------------------------------------
    */

    echo "\nRESPONSE PRIVACY TESTS\n";

    foreach ([
        '/submissions',
        '/submissions/dashboard',
        '/submissions/statistics',
        $path,
        $path . '/feedback',
        $path . '/actions'
    ] as $privatePath) {

        $response = request(
            'GET',
            $privatePath,
            $cookieA
        );

        expectStatus(
            "Owner GET {$privatePath}",
            $response,
            200
        );

        checkPrivacy(
            $privatePath,
            $response['json']
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 16. Personal list isolation
    |--------------------------------------------------------------------------
    */

    echo "\nPERSONAL LIST ISOLATION TESTS\n";

    foreach ([
        'User B' => $cookieB,
        'Administrator' => $adminCookie
    ] as $label => $cookie) {

        $response = request(
            'GET',
            '/submissions',
            $cookie
        );

        expectStatus(
            "{$label} personal submission list",
            $response,
            200
        );

        $records =
            $response['json']['data']
                ['records'] ?? null;

        check(
            "{$label} cannot see User A submissions",

            is_array($records) &&
            $records === []
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 17. Logout protection
    |--------------------------------------------------------------------------
    */

    echo "\nLOGOUT SECURITY TESTS\n";

    expectStatus(
        'User A logout succeeds',

        request(
            'POST',
            '/auth/logout',
            $cookieA,
            [],
            $csrfA
        ),

        200
    );

    expectStatus(
        'Logged-out user cannot access submissions',

        request(
            'GET',
            '/submissions',
            $cookieA
        ),

        401
    );

    expectStatus(
        'Logged-out user cannot access feedback',

        request(
            'GET',
            $path . '/feedback',
            $cookieA
        ),

        401
    );

    checkDeniedMutation(
        $pdo,
        'Old CSRF token cannot modify submission',

        fn() => request(
            'PATCH',
            $path,
            $cookieA,
            ['title' => 'Logged-out modification'],
            $csrfA
        ),

        403,
        $submissionId,
        $tables
    );

} catch (Throwable $exception) {

    check(
        'Security test execution completed',
        false
    );

    echo "Exception: "
        . get_class($exception)
        . PHP_EOL;

    echo "Message: "
        . $exception->getMessage()
        . PHP_EOL;

} finally {

    /*
    |--------------------------------------------------------------------------
    | 18. Temporary data cleanup
    |--------------------------------------------------------------------------
    */

    echo "\nTEMPORARY DATA CLEANUP\n";

    if ($pdo instanceof PDO) {

        foreach ($temporaryUsers as $user) {

            try {

                $statement = $pdo->prepare(
                    "DELETE FROM users
                     WHERE id = :id
                       AND email = :email"
                );

                $statement->execute([
                    'id' => $user['id'],
                    'email' => $user['email']
                ]);

                check(
                    "Temporary user {$user['id']} removed",

                    $statement->rowCount() === 1
                );

            } catch (Throwable $exception) {

                check(
                    'Temporary user cleanup',
                    false
                );
            }
        }

        foreach ($temporaryRecipes as $recipe) {

            try {

                $statement = $pdo->prepare(
                    "DELETE FROM recipes
                     WHERE id = :id
                       AND title = :title"
                );

                $statement->execute([
                    'id' => $recipe['id'],
                    'title' => $recipe['title']
                ]);

                check(
                    "Temporary recipe {$recipe['id']} removed",

                    $statement->rowCount() === 1
                );

            } catch (Throwable $exception) {

                check(
                    'Temporary recipe cleanup',
                    false
                );
            }
        }

        if ($baseline !== null) {

            try {

                $final = getTableCounts(
                    $pdo,
                    $tables
                );

                foreach ($tables as $table) {

                    check(
                        "{$table} restored to baseline",

                        $final[$table]
                            === $baseline[$table]
                    );
                }

            } catch (Throwable $exception) {

                check(
                    'Final database verification',
                    false
                );
            }
        }
    }

    foreach ($cookieFiles as $file) {

        if (is_file($file)) {

            check(
                'Temporary cookie file removed',
                unlink($file)
            );
        }
    }
}

/*
|--------------------------------------------------------------------------
| Final security report
|--------------------------------------------------------------------------
*/

echo "\n========================================\n";
echo "SUBMISSION API SECURITY RESULTS\n";
echo "========================================\n";

echo "Total tests : "
    . ($passed + $failed)
    . PHP_EOL;

echo "Passed      : {$passed}\n";
echo "Failed      : {$failed}\n";

echo "Status      : "
    . ($failed === 0 ? 'PASSED' : 'FAILED')
    . PHP_EOL;

echo "========================================\n";

exit($failed === 0 ? 0 : 1);
