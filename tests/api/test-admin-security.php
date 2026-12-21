<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__, 2);

require_once $root . '/backend/config/database.php';
require_once $root . '/backend/models/RecipeSubmission.php';

$baseUrl = 'http://tasteora.local/api/v1';

$passed = 0;
$failed = 0;

$pdo = null;
$baseline = null;

$temporaryUsers = [];
$temporarySubmissions = [];
$cookieFiles = [];

function check(string $label, bool $condition): void
{
    global $passed, $failed;

    if ($condition) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

function getTableCounts(PDO $pdo): array
{
    $tables = [
        'users',
        'recipes',
        'ingredients',
        'recipe_ingredients',
        'favourites',
        'ratings_reviews',
        'recipe_submissions'
    ];

    $counts = [];

    foreach ($tables as $table) {
        $counts[$table] = (int) $pdo
            ->query("SELECT COUNT(*) FROM `{$table}`")
            ->fetchColumn();
    }

    return $counts;
}

function createCookieFile(): string
{
    global $cookieFiles;

    $file = tempnam(
        sys_get_temp_dir(),
        'tasteora_admin_'
    );

    if ($file === false) {
        throw new RuntimeException(
            'Unable to create temporary cookie file.'
        );
    }

    $cookieFiles[] = $file;

    return $file;
}

function request(
    string $method,
    string $path,
    string $cookieFile,
    ?array $body = null,
    ?string $csrfToken = null,
    string $origin = 'http://tasteora.local',
    ?string $rawBody = null,
    string $contentType = 'application/json'
): array {

    global $baseUrl;

    $headers = [
        'Accept: application/json',
        'Origin: ' . $origin
    ];

    if ($body !== null || $rawBody !== null) {
        $headers[] = 'Content-Type: ' . $contentType;
    }

    if ($csrfToken !== null) {
        $headers[] = 'X-CSRF-Token: ' . $csrfToken;
    }

    $curl = curl_init($baseUrl . $path);

    if ($curl === false) {
        throw new RuntimeException(
            'Unable to initialise HTTP request.'
        );
    }

    $options = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_FOLLOWLOCATION => false
    ];

    if ($rawBody !== null) {
        $options[CURLOPT_POSTFIELDS] = $rawBody;
    } elseif ($body !== null) {
        $options[CURLOPT_POSTFIELDS] = json_encode(
            (object) $body,
            JSON_THROW_ON_ERROR
        );
    }

    curl_setopt_array($curl, $options);

    $response = curl_exec($curl);

    $status = (int) curl_getinfo(
        $curl,
        CURLINFO_HTTP_CODE
    );

    $responseType = curl_getinfo(
        $curl,
        CURLINFO_CONTENT_TYPE
    );

    $error = curl_error($curl);

    unset($curl);

    if ($response === false) {
        throw new RuntimeException(
            'HTTP request failed: ' . $error
        );
    }

    $decoded = json_decode($response, true);

    return [
        'status' => $status,
        'content_type' => $responseType,
        'json' => is_array($decoded)
            ? $decoded
            : null
    ];
}

function verifyResponse(
    string $label,
    array $response,
    int $expectedStatus
): void {

    check(
        "{$label}: HTTP {$expectedStatus}",
        $response['status'] === $expectedStatus
    );

    if ($response['status'] !== $expectedStatus) {
        echo '  Actual HTTP status: '
            . $response['status']
            . PHP_EOL;
    }

    check(
        "{$label}: JSON response",
        is_array($response['json'])
        && str_contains(
            (string) $response['content_type'],
            'application/json'
        )
    );

    check(
        "{$label}: correct success flag",
        ($response['json']['success'] ?? null)
            === ($expectedStatus < 400)
    );
}

function createTemporaryUser(
    PDO $pdo,
    string $role
): array {

    global $temporaryUsers;

    $email = 'admin.security.'
        . bin2hex(random_bytes(12))
        . '@example.com';

    $password = bin2hex(random_bytes(24));

    $statement = $pdo->prepare(
        'INSERT INTO users
            (name, email, password, role)
         VALUES
            (:name, :email, :password, :role)'
    );

    $statement->execute([
        'name' => 'Admin Security Test ' . $role,
        'email' => $email,
        'password' => password_hash(
            $password,
            PASSWORD_BCRYPT
        ),
        'role' => $role
    ]);

    $id = (int) $pdo->lastInsertId();

    $temporaryUsers[] = $id;

    return [
        'id' => $id,
        'email' => $email,
        'password' => $password
    ];
}

function getCsrfToken(string $cookieFile): string
{
    $response = request(
        'GET',
        '/csrf-token',
        $cookieFile
    );

    $token = $response['json']['data']['csrf_token']
        ?? $response['json']['data']['token']
        ?? null;

    if (
        $response['status'] !== 200
        || !is_string($token)
        || !preg_match('/^[a-f0-9]{64}$/D', $token)
    ) {
        throw new RuntimeException(
            'Unable to retrieve a valid CSRF token.'
        );
    }

    return $token;
}

function login(
    array $account,
    string $cookieFile
): string {

    $token = getCsrfToken($cookieFile);

    $response = request(
        'POST',
        '/auth/login',
        $cookieFile,
        [
            'email' => $account['email'],
            'password' => $account['password']
        ],
        $token
    );

    if (
        $response['status'] !== 200
        || ($response['json']['success'] ?? false) !== true
    ) {
        throw new RuntimeException(
            'Temporary account login failed. HTTP '
            . $response['status']
        );
    }

    // Login rotates the CSRF token.
    return getCsrfToken($cookieFile);
}

function verifyPrivacy(
    string $label,
    array $response
): void {

    $protected = [
        'password',
        'password_hash',
        'session_id',
        'csrf_token',
        'database_password',
        'stack_trace'
    ];

    $found = [];

    $iterator = new RecursiveIteratorIterator(
        new RecursiveArrayIterator($response),
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($iterator as $key => $value) {
        if (in_array($key, $protected, true)) {
            $found[] = $key;
        }
    }

    check(
        "{$label}: no protected credentials",
        $found === []
    );
}

echo str_repeat('=', 65) . PHP_EOL;
echo "TASTEORA AI\n";
echo "ADMINISTRATOR API SECURITY TESTS\n";
echo str_repeat('=', 65) . PHP_EOL;

try {

    if (!extension_loaded('curl')) {
        throw new RuntimeException(
            'PHP cURL extension is required.'
        );
    }

    $pdo = getDatabaseConnection();

    $baseline = getTableCounts($pdo);

    /*
    |--------------------------------------------------------------------------
    | Independent HTTP sessions
    |--------------------------------------------------------------------------
    */

    $guestCookie = createCookieFile();

    $userCookie = createCookieFile();

    $adminCookie = createCookieFile();

    $health = request(
        'GET',
        '/health',
        $guestCookie
    );

    verifyResponse(
        'API health check',
        $health,
        200
    );

    $preflight = request(
        'GET',
        '/admin/dashboard',
        $guestCookie
    );

    if ($preflight['status'] !== 401) {
        throw new RuntimeException(
            'Administrator route preflight failed. HTTP '
            . $preflight['status']
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Temporary accounts
    |--------------------------------------------------------------------------
    */

    $user = createTemporaryUser($pdo, 'user');

    $admin = createTemporaryUser($pdo, 'admin');

    $guestToken = getCsrfToken($guestCookie);

    $userToken = login($user, $userCookie);

    $adminToken = login($admin, $adminCookie);

    check('Regular user login successful', true);

    check('Administrator login successful', true);

    /*
    |--------------------------------------------------------------------------
    | Temporary pending submission
    |--------------------------------------------------------------------------
    */

    $ingredient = $pdo->query(
        'SELECT name
         FROM ingredients
         ORDER BY id ASC
         LIMIT 1'
    )->fetchColumn();

    if ($ingredient === false) {
        throw new RuntimeException(
            'An existing ingredient is required.'
        );
    }

    $model = new RecipeSubmission();

    $submissionId = $model->create([
        'user_id' => $user['id'],
        'title' => 'Admin Security Test '
            . bin2hex(random_bytes(8)),
        'description' => 'Temporary security fixture.',
        'ingredients' => [
            [
                'name' => $ingredient,
                'quantity' => '1',
                'unit' => 'cup'
            ]
        ],
        'instructions' => 'Combine and cook.',
        'prep_time' => 10,
        'cooking_time' => 20,
        'servings' => 2,
        'difficulty' => 'Easy',
        'region' => 'Kerala',
        'category' => 'Main Course',
        'dietary_type' => 'Vegan',
        'image' => null
    ]);

    $temporarySubmissions[] = $submissionId;

    $originalSubmission = $model->getById(
        $submissionId
    );

    check(
        'Temporary submission is Pending',
        ($originalSubmission['status'] ?? null)
            === 'Pending'
    );

    $beforeSecurityTests = getTableCounts($pdo);

    /*
    |--------------------------------------------------------------------------
    | All 20 administrator GET endpoints
    |--------------------------------------------------------------------------
    */

    $readRoutes = [
        '/admin/submissions',
        '/admin/submissions/pending',
        '/admin/submissions/approved',
        '/admin/submissions/rejected',
        "/admin/submissions/{$submissionId}",
        "/admin/submissions/{$submissionId}/options",
        "/admin/submissions/{$submissionId}/approval-preview",
        "/admin/contributors/{$user['id']}/submissions",
        "/admin/contributors/{$user['id']}/summary",
        "/admin/contributors/{$user['id']}/statistics",
        '/admin/dashboard',
        '/admin/analytics',
        '/admin/analytics/moderation-time',
        '/admin/analytics/top-contributors',
        '/admin/analytics/regions',
        '/admin/analytics/categories',
        '/admin/analytics/dietary-types',
        '/admin/analytics/difficulties',
        '/admin/analytics/monthly-trends',
        '/admin/analytics/reviewers'
    ];

    check(
        '20 administrator read endpoints defined',
        count($readRoutes) === 20
    );

    echo "\nGUEST ACCESS PROTECTION\n";

    foreach ($readRoutes as $path) {

        verifyResponse(
            "Guest GET {$path}",
            request('GET', $path, $guestCookie),
            401
        );
    }

    echo "\nREGULAR USER ACCESS PROTECTION\n";

    foreach ($readRoutes as $path) {

        verifyResponse(
            "User GET {$path}",
            request('GET', $path, $userCookie),
            403
        );
    }

    echo "\nADMINISTRATOR ACCESS TESTS\n";

    foreach ($readRoutes as $path) {

        $response = request(
            'GET',
            $path,
            $adminCookie
        );

        verifyResponse(
            "Admin GET {$path}",
            $response,
            200
        );

        verifyPrivacy(
            "Admin GET {$path}",
            $response['json'] ?? []
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Approval and rejection protection
    |--------------------------------------------------------------------------
    */

    $approvePath =
        "/admin/submissions/{$submissionId}/approve";

    $rejectPath =
        "/admin/submissions/{$submissionId}/reject";

    $approvalBody = [
        'allow_new_ingredients' => false,
        'allow_duplicate_title' => false
    ];

    $rejectionBody = [
        'rejection_reason' =>
            'Please improve the recipe instructions.'
    ];

    $mutations = [
        [$approvePath, $approvalBody],
        [$rejectPath, $rejectionBody]
    ];

    echo "\nUNAUTHORISED MODERATION TESTS\n";

    foreach ($mutations as [$path, $body]) {

        verifyResponse(
            "Guest POST {$path}",
            request(
                'POST',
                $path,
                $guestCookie,
                $body,
                $guestToken
            ),
            401
        );

        verifyResponse(
            "User POST {$path}",
            request(
                'POST',
                $path,
                $userCookie,
                $body,
                $userToken
            ),
            403
        );

        check(
            'Unauthorised moderation leaves record unchanged',
            $model->getById($submissionId)
                === $originalSubmission
        );
    }

    /*
    |--------------------------------------------------------------------------
    | CSRF protection
    |--------------------------------------------------------------------------
    */

    echo "\nCSRF PROTECTION TESTS\n";

    foreach ($mutations as [$path, $body]) {

        verifyResponse(
            "Missing CSRF token: {$path}",
            request(
                'POST',
                $path,
                $adminCookie,
                $body
            ),
            403
        );

        verifyResponse(
            "Invalid CSRF token: {$path}",
            request(
                'POST',
                $path,
                $adminCookie,
                $body,
                str_repeat('0', 64)
            ),
            403
        );

        verifyResponse(
            "Cross-session CSRF token: {$path}",
            request(
                'POST',
                $path,
                $adminCookie,
                $body,
                $userToken
            ),
            403
        );

        check(
            'Failed CSRF attempts leave record unchanged',
            $model->getById($submissionId)
                === $originalSubmission
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Cross-origin protection
    |--------------------------------------------------------------------------
    */

    echo "\nCROSS-ORIGIN SECURITY TESTS\n";

    foreach ($mutations as [$path, $body]) {

        verifyResponse(
            "Unauthorised origin: {$path}",
            request(
                'POST',
                $path,
                $adminCookie,
                $body,
                $adminToken,
                'https://untrusted.example'
            ),
            403
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Protected field manipulation
    |--------------------------------------------------------------------------
    */

    echo "\nPROTECTED FIELD TESTS\n";

    $protectedFields = [
        'user_id' => $admin['id'],
        'reviewed_by' => $user['id'],
        'reviewer_id' => $user['id'],
        'role' => 'admin',
        'status' => 'Approved',
        'published_recipe_id' => 1,
        'reviewed_at' => '2026-01-01 00:00:00'
    ];

    foreach ($protectedFields as $field => $value) {

        foreach ($mutations as [$path, $body]) {

            $invalidBody = $body;

            $invalidBody[$field] = $value;

            verifyResponse(
                "Protected field {$field}: {$path}",
                request(
                    'POST',
                    $path,
                    $adminCookie,
                    $invalidBody,
                    $adminToken
                ),
                422
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Approval flag validation
    |--------------------------------------------------------------------------
    */

    echo "\nAPPROVAL FLAG VALIDATION\n";

    foreach ([
        'allow_new_ingredients',
        'allow_duplicate_title'
    ] as $field) {

        foreach (['true', 1, null, []] as $value) {

            $invalidBody = $approvalBody;

            $invalidBody[$field] = $value;

            verifyResponse(
                "Invalid approval flag {$field}: "
                    . get_debug_type($value),
                request(
                    'POST',
                    $approvePath,
                    $adminCookie,
                    $invalidBody,
                    $adminToken
                ),
                422
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Rejection reason validation
    |--------------------------------------------------------------------------
    */

    echo "\nREJECTION VALIDATION TESTS\n";

    foreach ([
        '',
        '   ',
        'Bad',
        str_repeat('A', 2001),
        null,
        12345,
        []
    ] as $index => $reason) {

        verifyResponse(
            "Invalid rejection reason {$index}",
            request(
                'POST',
                $rejectPath,
                $adminCookie,
                ['rejection_reason' => $reason],
                $adminToken
            ),
            422
        );
    }

    verifyResponse(
        'Missing rejection reason',
        request(
            'POST',
            $rejectPath,
            $adminCookie,
            [],
            $adminToken
        ),
        422
    );

    /*
    |--------------------------------------------------------------------------
    | Identifier validation
    |--------------------------------------------------------------------------
    */

    echo "\nIDENTIFIER VALIDATION TESTS\n";

    foreach ([
        '0',
        '-1',
        'abc',
        '1.5',
        '2147483648'
    ] as $id) {

        verifyResponse(
            "Invalid submission ID {$id}",
            request(
                'GET',
                "/admin/submissions/{$id}",
                $adminCookie
            ),
            422
        );

        verifyResponse(
            "Invalid contributor ID {$id}",
            request(
                'GET',
                "/admin/contributors/{$id}/summary",
                $adminCookie
            ),
            422
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Nonexistent records
    |--------------------------------------------------------------------------
    */

    echo "\nMISSING RECORD TESTS\n";

    $missingSubmissionId = 2147483647;

    $statement = $pdo->prepare(
        'SELECT COUNT(*)
         FROM recipe_submissions
         WHERE id = :id'
    );

    $statement->execute([
        'id' => $missingSubmissionId
    ]);

    if ((int) $statement->fetchColumn() !== 0) {
        throw new RuntimeException(
            'Missing submission fixture ID already exists.'
        );
    }

    verifyResponse(
        'Nonexistent submission',
        request(
            'GET',
            "/admin/submissions/{$missingSubmissionId}",
            $adminCookie
        ),
        404
    );

    verifyResponse(
        'Approve nonexistent submission',
        request(
            'POST',
            "/admin/submissions/{$missingSubmissionId}/approve",
            $adminCookie,
            $approvalBody,
            $adminToken
        ),
        404
    );

    verifyResponse(
        'Reject nonexistent submission',
        request(
            'POST',
            "/admin/submissions/{$missingSubmissionId}/reject",
            $adminCookie,
            $rejectionBody,
            $adminToken
        ),
        404
    );

    /*
    |--------------------------------------------------------------------------
    | Invalid request formats
    |--------------------------------------------------------------------------
    */

    echo "\nREQUEST FORMAT PROTECTION\n";

    verifyResponse(
        'Malformed JSON rejected',
        request(
            'POST',
            $rejectPath,
            $adminCookie,
            null,
            $adminToken,
            'http://tasteora.local',
            '{"rejection_reason":'
        ),
        400
    );

    verifyResponse(
        'Unsupported content type rejected',
        request(
            'POST',
            $rejectPath,
            $adminCookie,
            null,
            $adminToken,
            'http://tasteora.local',
            'rejection_reason=Invalid',
            'text/plain'
        ),
        415
    );

    verifyResponse(
        'Unsupported HTTP method rejected',
        request(
            'DELETE',
            "/admin/submissions/{$submissionId}",
            $adminCookie,
            null,
            $adminToken
        ),
        405
    );

    /*
    |--------------------------------------------------------------------------
    | Analytics query validation
    |--------------------------------------------------------------------------
    */

    echo "\nANALYTICS QUERY VALIDATION\n";

    foreach ([
        '/admin/analytics?months=0',
        '/admin/analytics?months=25',
        '/admin/analytics/monthly-trends?months=abc',
        '/admin/analytics/regions?limit=0',
        '/admin/analytics/regions?limit=101',
        '/admin/submissions?page=0',
        '/admin/submissions?limit=101',
        '/admin/submissions?status=Unknown',
        '/admin/submissions?sort=invalid'
    ] as $path) {

        verifyResponse(
            "Invalid query {$path}",
            request(
                'GET',
                $path,
                $adminCookie
            ),
            422
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Final security integrity checks
    |--------------------------------------------------------------------------
    */

    echo "\nSECURITY INTEGRITY TESTS\n";

    check(
        'Pending submission remains completely unchanged',
        $model->getById($submissionId)
            === $originalSubmission
    );

    $afterSecurityTests = getTableCounts($pdo);

    foreach ($beforeSecurityTests as $table => $count) {

        check(
            "{$table} unchanged during security tests",
            $afterSecurityTests[$table] === $count
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Session termination
    |--------------------------------------------------------------------------
    */

    echo "\nADMINISTRATOR LOGOUT TESTS\n";

    verifyResponse(
        'Administrator logout',
        request(
            'POST',
            '/auth/logout',
            $adminCookie,
            [],
            $adminToken
        ),
        200
    );

    verifyResponse(
        'Administrator access revoked after logout',
        request(
            'GET',
            '/admin/dashboard',
            $adminCookie
        ),
        401
    );

    verifyResponse(
        'Regular user logout',
        request(
            'POST',
            '/auth/logout',
            $userCookie,
            [],
            $userToken
        ),
        200
    );

} catch (Throwable $exception) {

    $failed++;

    echo "\n[FAIL] Unexpected test exception\n";

    echo 'Type: '
        . get_class($exception)
        . PHP_EOL;

    echo 'Message: '
        . $exception->getMessage()
        . PHP_EOL;

    echo 'Line: '
        . $exception->getLine()
        . PHP_EOL;

} finally {

    echo "\nTEMPORARY DATA CLEANUP\n";

    if ($pdo instanceof PDO) {

        foreach ($temporarySubmissions as $id) {

            try {

                $statement = $pdo->prepare(
                    'DELETE FROM recipe_submissions
                     WHERE id = :id'
                );

                $statement->execute(['id' => $id]);

                check(
                    "Temporary submission {$id} removed",
                    $statement->rowCount() === 1
                );

            } catch (Throwable $exception) {

                check(
                    "Temporary submission {$id} cleanup",
                    false
                );
            }
        }

        foreach ($temporaryUsers as $id) {

            try {

                // Remove any recipe accidentally published
                // by a failed security check.
                $statement = $pdo->prepare(
                    'DELETE FROM recipes
                     WHERE created_by = :id'
                );

                $statement->execute(['id' => $id]);

                $statement = $pdo->prepare(
                    'DELETE FROM users
                     WHERE id = :id'
                );

                $statement->execute(['id' => $id]);

                check(
                    "Temporary user {$id} removed",
                    $statement->rowCount() === 1
                );

            } catch (Throwable $exception) {

                check(
                    "Temporary user {$id} cleanup",
                    false
                );
            }
        }

        if ($baseline !== null) {

            try {

                $finalCounts = getTableCounts($pdo);

                foreach ($baseline as $table => $count) {

                    check(
                        "{$table} restored to baseline",
                        $finalCounts[$table] === $count
                    );

                    echo "  Before: {$count}";

                    echo " | After: {$finalCounts[$table]}\n";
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

echo PHP_EOL;

echo str_repeat('=', 65) . PHP_EOL;

echo "ADMINISTRATOR API SECURITY RESULTS\n";

echo str_repeat('=', 65) . PHP_EOL;

echo 'Total tests : '
    . ($passed + $failed)
    . PHP_EOL;

echo "Passed      : {$passed}\n";

echo "Failed      : {$failed}\n";

echo 'Status      : '
    . ($failed === 0 && $passed > 0
        ? 'PASSED'
        : 'FAILED')
    . PHP_EOL;

echo str_repeat('=', 65) . PHP_EOL;

exit(
    $failed === 0 && $passed > 0
        ? 0
        : 1
);
