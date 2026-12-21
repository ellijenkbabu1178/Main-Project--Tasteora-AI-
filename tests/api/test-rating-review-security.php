<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../../backend/config/database.php';

$baseUrl = 'http://tasteora.local/api/v1';

$passed = 0;
$failed = 0;

$pdo = null;
$baseline = null;

$testUsers = [];
$testRecipes = [];
$cookieFiles = [];

/*
|--------------------------------------------------------------------------
| Assertion helper
|--------------------------------------------------------------------------
*/

function check(string $label, bool $condition): void
{
    global $passed, $failed;

    if ($condition) {
        echo "[PASS] {$label}\n";
        $passed++;
    } else {
        echo "[FAIL] {$label}\n";
        $failed++;
    }
}

/*
|--------------------------------------------------------------------------
| Database snapshot
|--------------------------------------------------------------------------
*/

function snapshot(PDO $pdo): array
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

/*
|--------------------------------------------------------------------------
| Create isolated HTTP session
|--------------------------------------------------------------------------
*/

function createCookieFile(): string
{
    global $cookieFiles;

    $file = tempnam(
        sys_get_temp_dir(),
        'tasteora_rating_'
    );

    if ($file === false) {
        throw new RuntimeException(
            'Unable to create cookie file.'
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
    ?string $csrf = null,
    array $extraHeaders = [],
    ?string $rawBody = null,
    string $contentType = 'application/json'
): array {

    global $baseUrl;

    $headers = [
        'Accept: application/json'
    ];

    if ($body !== null || $rawBody !== null) {
        $headers[] = 'Content-Type: ' .
            $contentType;
    }

    if ($csrf !== null) {
        $headers[] = 'X-CSRF-Token: ' . $csrf;
    }

    $headers = array_merge(
        $headers,
        $extraHeaders
    );

    $curl = curl_init($baseUrl . $path);

    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => false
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
                JSON_THROW_ON_ERROR
            )
        );
    }

    $response = curl_exec($curl);

    $status = (int) curl_getinfo(
        $curl,
        CURLINFO_HTTP_CODE
    );

    $error = curl_error($curl);

    curl_close($curl);

    unset($curl);

    if ($response === false) {
        throw new RuntimeException(
            'HTTP request failed: ' . $error
        );
    }

    return [
        'status' => $status,
        'json' => json_decode($response, true),
        'raw' => $response
    ];
}

/*
|--------------------------------------------------------------------------
| Verify HTTP status and JSON response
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

    check(
        "{$label}: valid JSON response",
        is_array($response['json'])
    );

    check(
        "{$label}: correct success flag",
        ($response['json']['success'] ?? null)
            === ($expected < 400)
    );

    if ($response['status'] !== $expected) {
        echo "Actual status: " .
            $response['status'] . PHP_EOL;

        echo "Response: " .
            $response['raw'] . PHP_EOL;
    }
}

/*
|--------------------------------------------------------------------------
| Obtain CSRF token
|--------------------------------------------------------------------------
*/

function getCsrf(string $cookieFile): string
{
    $response = request(
        'GET',
        '/csrf-token',
        $cookieFile
    );

    expectStatus(
        'Retrieve CSRF token',
        $response,
        200
    );

    $token = $response['json']['data']
        ['csrf_token'] ?? null;

    if (
        !is_string($token) ||
        !preg_match('/^[a-f0-9]{64}$/D', $token)
    ) {
        throw new RuntimeException(
            'Invalid CSRF token response.'
        );
    }

    return $token;
}

/*
|--------------------------------------------------------------------------
| Create temporary test user
|--------------------------------------------------------------------------
*/

function createTestUser(
    PDO $pdo,
    string $name,
    string $role = 'user'
): array {

    global $testUsers;

    $email = 'rating.security.' .
        bin2hex(random_bytes(12)) .
        '@example.com';

    $password = bin2hex(random_bytes(24));

    $statement = $pdo->prepare("
        INSERT INTO users
            (name, email, password, role)
        VALUES
            (?, ?, ?, ?)
    ");

    $statement->execute([
        $name,
        $email,
        password_hash(
            $password,
            PASSWORD_BCRYPT
        ),
        $role
    ]);

    $user = [
        'id' => (int) $pdo->lastInsertId(),
        'name' => $name,
        'email' => $email,
        'password' => $password,
        'role' => $role
    ];

    $testUsers[] = $user;

    return $user;
}

/*
|--------------------------------------------------------------------------
| Create isolated temporary recipe
|--------------------------------------------------------------------------
*/

function createTestRecipe(PDO $pdo): int
{
    global $testRecipes;

    $title = 'Temporary Rating Security Test ' .
        bin2hex(random_bytes(12));

    $statement = $pdo->prepare("
        INSERT INTO recipes (
            title,
            description,
            instructions,
            prep_time,
            cooking_time,
            servings,
            difficulty,
            region,
            category,
            dietary_type
        )
        VALUES (
            ?,
            'Temporary security test.',
            'Temporary instructions.',
            10,
            20,
            2,
            'Easy',
            'Kerala',
            'Breakfast',
            'Vegetarian'
        )
    ");

    $statement->execute([$title]);

    $id = (int) $pdo->lastInsertId();

    $testRecipes[$id] = $title;

    return $id;
}

/*
|--------------------------------------------------------------------------
| Login through REST API
|--------------------------------------------------------------------------
*/

function login(
    array $user,
    string $cookieFile
): string {

    $oldToken = getCsrf($cookieFile);

    $response = request(
        'POST',
        '/auth/login',
        $cookieFile,
        [
            'email' => $user['email'],
            'password' => $user['password']
        ],
        $oldToken
    );

    expectStatus(
        "Login as {$user['role']}",
        $response,
        200
    );

    $newToken = $response['json']['data']
        ['csrf_token'] ?? null;

    if (
        !is_string($newToken) ||
        !preg_match('/^[a-f0-9]{64}$/D', $newToken)
    ) {
        throw new RuntimeException(
            'Login did not return a valid CSRF token.'
        );
    }

    check(
        'CSRF token rotated after login',
        $newToken !== $oldToken
    );

    return $newToken;
}

/*
|--------------------------------------------------------------------------
| Retrieve rating directly from database
|--------------------------------------------------------------------------
*/

function getRating(
    PDO $pdo,
    int $userId,
    int $recipeId
): ?array {

    $statement = $pdo->prepare("
        SELECT *
        FROM ratings_reviews
        WHERE user_id = ?
          AND recipe_id = ?
    ");

    $statement->execute([
        $userId,
        $recipeId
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
| Check sensitive fields recursively
|--------------------------------------------------------------------------
*/

function containsPrivateFields(array $data): bool
{
    $privateFields = [
        'password',
        'password_hash',
        'email',
        'user_email',
        'csrf_token',
        'session_id'
    ];

    foreach ($data as $key => $value) {

        if (
            is_string($key) &&
            in_array(
                strtolower($key),
                $privateFields,
                true
            )
        ) {
            return true;
        }

        if (
            is_array($value) &&
            containsPrivateFields($value)
        ) {
            return true;
        }
    }

    return false;
}

/*
|--------------------------------------------------------------------------
| Start security tests
|--------------------------------------------------------------------------
*/

echo "========================================\n";
echo "RATING API SECURITY TESTS\n";
echo "========================================\n";

try {

    if (!extension_loaded('curl')) {
        throw new RuntimeException(
            'PHP cURL extension is not enabled.'
        );
    }

    $pdo = getDatabaseConnection();

    $baseline = snapshot($pdo);

    $guestCookie = createCookieFile();
    $cookieA = createCookieFile();
    $cookieB = createCookieFile();
    $adminCookie = createCookieFile();

    $health = request(
        'GET',
        '/health',
        $guestCookie
    );

    expectStatus(
        'API health check',
        $health,
        200
    );

    if ($health['status'] !== 200) {
        throw new RuntimeException(
            'API is not ready.'
        );
    }

    $recipeId = createTestRecipe($pdo);

    $userA = createTestUser(
        $pdo,
        'Security Test User A'
    );

    $userB = createTestUser(
        $pdo,
        'Security Test User B'
    );

    $admin = createTestUser(
        $pdo,
        'Security Test Administrator',
        'admin'
    );

    $guestToken = getCsrf($guestCookie);

    $payload = [
        'recipe_id' => $recipeId,
        'rating' => 5,
        'review' => 'Temporary security review.'
    ];

    /*
    |--------------------------------------------------------------------------
    | 1. Guest access restrictions
    |--------------------------------------------------------------------------
    */

    echo "\nGUEST ACCESS\n";

    expectStatus(
        'Guest cannot create rating',
        request(
            'POST',
            '/ratings',
            $guestCookie,
            $payload,
            $guestToken
        ),
        401
    );

    expectStatus(
        'Guest cannot view personal ratings',
        request(
            'GET',
            '/ratings/me',
            $guestCookie
        ),
        401
    );

    expectStatus(
        'Guest cannot view rating count',
        request(
            'GET',
            '/ratings/me/count',
            $guestCookie
        ),
        401
    );

    expectStatus(
        'Guest cannot view own recipe rating',
        request(
            'GET',
            "/recipes/{$recipeId}/ratings/me",
            $guestCookie
        ),
        401
    );

    expectStatus(
        'Guest cannot view personal rating status',
        request(
            'GET',
            "/recipes/{$recipeId}/ratings/status",
            $guestCookie
        ),
        401
    );

    expectStatus(
        'Guest cannot view admin analytics',
        request(
            'GET',
            '/admin/ratings/statistics',
            $guestCookie
        ),
        401
    );

    expectStatus(
        'Guest can read public reviews',
        request(
            'GET',
            "/recipes/{$recipeId}/reviews",
            $guestCookie
        ),
        200
    );

    expectStatus(
        'Guest can read public statistics',
        request(
            'GET',
            "/recipes/{$recipeId}/ratings/statistics",
            $guestCookie
        ),
        200
    );

    /*
    |--------------------------------------------------------------------------
    | 2. Authenticated sessions
    |--------------------------------------------------------------------------
    */

    echo "\nAUTHENTICATED SESSIONS\n";

    $tokenA = login($userA, $cookieA);

    $tokenB = login($userB, $cookieB);

    $adminToken = login(
        $admin,
        $adminCookie
    );

    check(
        'User sessions have different CSRF tokens',
        $tokenA !== $tokenB
    );

    /*
    |--------------------------------------------------------------------------
    | 3. CSRF protection
    |--------------------------------------------------------------------------
    */

    echo "\nCSRF PROTECTION\n";

    expectStatus(
        'Missing CSRF token rejected',
        request(
            'POST',
            '/ratings',
            $cookieA,
            $payload
        ),
        403
    );

    expectStatus(
        'Invalid CSRF token rejected',
        request(
            'POST',
            '/ratings',
            $cookieA,
            $payload,
            str_repeat('0', 64)
        ),
        403
    );

    expectStatus(
        'Another session CSRF token rejected',
        request(
            'POST',
            '/ratings',
            $cookieA,
            $payload,
            $tokenB
        ),
        403
    );

    /*
    |--------------------------------------------------------------------------
    | 4. Cross-origin protection
    |--------------------------------------------------------------------------
    */

    echo "\nCROSS-ORIGIN PROTECTION\n";

    expectStatus(
        'Untrusted origin rejected',
        request(
            'POST',
            '/ratings',
            $cookieA,
            $payload,
            $tokenA,
            ['Origin: https://untrusted.example']
        ),
        403
    );

    expectStatus(
        'Cross-site request rejected',
        request(
            'POST',
            '/ratings',
            $cookieA,
            $payload,
            $tokenA,
            ['Sec-Fetch-Site: cross-site']
        ),
        403
    );

    /*
    |--------------------------------------------------------------------------
    | 5. Identity impersonation
    |--------------------------------------------------------------------------
    */

    echo "\nIDENTITY IMPERSONATION\n";

    expectStatus(
        'Injected user ID rejected',
        request(
            'POST',
            '/ratings',
            $cookieA,
            array_merge(
                $payload,
                ['user_id' => $userB['id']]
            ),
            $tokenA
        ),
        422
    );

    expectStatus(
        'Injected role rejected',
        request(
            'POST',
            '/ratings',
            $cookieA,
            array_merge(
                $payload,
                ['role' => 'admin']
            ),
            $tokenA
        ),
        422
    );

    /*
    |--------------------------------------------------------------------------
    | 6. Invalid input
    |--------------------------------------------------------------------------
    */

    echo "\nINPUT VALIDATION\n";

    foreach (
        [0, 6, -1, 2.5, true, 'invalid', null]
        as $invalidRating
    ) {

        $invalidPayload = $payload;

        $invalidPayload['rating'] =
            $invalidRating;

        expectStatus(
            'Invalid rating ' .
                json_encode($invalidRating),

            request(
                'POST',
                '/ratings',
                $cookieA,
                $invalidPayload,
                $tokenA
            ),
            422
        );
    }

    expectStatus(
        'Oversized review rejected',
        request(
            'POST',
            '/ratings',
            $cookieA,
            [
                'recipe_id' => $recipeId,
                'rating' => 5,
                'review' => str_repeat('a', 2001)
            ],
            $tokenA
        ),
        422
    );

    expectStatus(
        'Malformed JSON rejected',
        request(
            'POST',
            '/ratings',
            $cookieA,
            null,
            $tokenA,
            [],
            '{"rating":'
        ),
        400
    );

    expectStatus(
        'Unsupported content type rejected',
        request(
            'POST',
            '/ratings',
            $cookieA,
            null,
            $tokenA,
            [],
            'rating=5',
            'text/plain'
        ),
        415
    );

    check(
        'Rejected requests created no rating for A',
        getRating(
            $pdo,
            $userA['id'],
            $recipeId
        ) === null
    );

    check(
        'Rejected requests created no rating for B',
        getRating(
            $pdo,
            $userB['id'],
            $recipeId
        ) === null
    );

    /*
    |--------------------------------------------------------------------------
    | 7. Valid rating creation
    |--------------------------------------------------------------------------
    */

    echo "\nVALID RATING CREATION\n";

    expectStatus(
        'User A creates own rating',
        request(
            'POST',
            '/ratings',
            $cookieA,
            $payload,
            $tokenA,
            ['Origin: http://tasteora.local']
        ),
        201
    );

    $original = getRating(
        $pdo,
        $userA['id'],
        $recipeId
    );

    if ($original === null) {
        throw new RuntimeException(
            'Expected rating was not created.'
        );
    }

    $ratingId = (int) $original['id'];

    check(
        'Rating belongs to authenticated user A',
        (int) $original['user_id']
            === $userA['id']
    );

    expectStatus(
        'Duplicate rating rejected',
        request(
            'POST',
            '/ratings',
            $cookieA,
            $payload,
            $tokenA
        ),
        409
    );

    /*
    |--------------------------------------------------------------------------
    | 8. Ownership protection
    |--------------------------------------------------------------------------
    */

    echo "\nOWNERSHIP PROTECTION\n";

    expectStatus(
        'Guest cannot update rating',
        request(
            'PATCH',
            "/ratings/{$ratingId}",
            $guestCookie,
            ['rating' => 1],
            $guestToken
        ),
        401
    );

    expectStatus(
        'Guest cannot delete rating',
        request(
            'DELETE',
            "/ratings/{$ratingId}",
            $guestCookie,
            null,
            $guestToken
        ),
        401
    );

    expectStatus(
        'User B cannot update user A rating',
        request(
            'PATCH',
            "/ratings/{$ratingId}",
            $cookieB,
            ['rating' => 1],
            $tokenB
        ),
        404
    );

    expectStatus(
        'User B cannot delete user A rating',
        request(
            'DELETE',
            "/ratings/{$ratingId}",
            $cookieB,
            null,
            $tokenB
        ),
        404
    );

    expectStatus(
        'Admin cannot update another user rating',
        request(
            'PATCH',
            "/ratings/{$ratingId}",
            $adminCookie,
            ['rating' => 1],
            $adminToken
        ),
        404
    );

    expectStatus(
        'Admin cannot delete another user rating',
        request(
            'DELETE',
            "/ratings/{$ratingId}",
            $adminCookie,
            null,
            $adminToken
        ),
        404
    );

    expectStatus(
        'Owner cannot transfer rating ownership',
        request(
            'PATCH',
            "/ratings/{$ratingId}",
            $cookieA,
            ['user_id' => $userB['id']],
            $tokenA
        ),
        422
    );

    expectStatus(
        'Owner cannot update without CSRF',
        request(
            'PATCH',
            "/ratings/{$ratingId}",
            $cookieA,
            ['rating' => 1]
        ),
        403
    );

    expectStatus(
        'Owner cannot delete without CSRF',
        request(
            'DELETE',
            "/ratings/{$ratingId}",
            $cookieA
        ),
        403
    );

    check(
        'Unauthorised requests preserved original rating',
        getRating(
            $pdo,
            $userA['id'],
            $recipeId
        ) === $original
    );

    /*
    |--------------------------------------------------------------------------
    | 9. Personal data isolation
    |--------------------------------------------------------------------------
    */

    echo "\nPERSONAL DATA ISOLATION\n";

    $countA = request(
        'GET',
        '/ratings/me/count',
        $cookieA
    );

    $countB = request(
        'GET',
        '/ratings/me/count',
        $cookieB
    );

    expectStatus(
        'User A personal rating count',
        $countA,
        200
    );

    expectStatus(
        'User B personal rating count',
        $countB,
        200
    );

    check(
        'User A sees one personal rating',
        ($countA['json']['data']['total_ratings']
            ?? null) === 1
    );

    check(
        'User B sees zero personal ratings',
        ($countB['json']['data']['total_ratings']
            ?? null) === 0
    );

    $statusA = request(
        'GET',
        "/recipes/{$recipeId}/ratings/status",
        $cookieA
    );

    $statusB = request(
        'GET',
        "/recipes/{$recipeId}/ratings/status",
        $cookieB
    );

    expectStatus(
        'User A rating status',
        $statusA,
        200
    );

    expectStatus(
        'User B rating status',
        $statusB,
        200
    );

    check(
        'User A has rated recipe',
        ($statusA['json']['data']['has_rated']
            ?? null) === true
    );

    check(
        'User B has not rated recipe',
        ($statusB['json']['data']['has_rated']
            ?? null) === false
    );

    /*
    |--------------------------------------------------------------------------
    | 10. Public response privacy
    |--------------------------------------------------------------------------
    */

    echo "\nPUBLIC RESPONSE PRIVACY\n";

    $publicPaths = [
        "/recipes/{$recipeId}/reviews",
        "/recipes/{$recipeId}/ratings/statistics",
        '/reviews/recent',
        '/recipes/highest-rated',
        '/recipes/most-rated',
        '/recipes/unrated'
    ];

    foreach ($publicPaths as $path) {

        $response = request(
            'GET',
            $path,
            $guestCookie
        );

        expectStatus(
            "Public endpoint {$path}",
            $response,
            200
        );

        check(
            "{$path} contains no private fields",

            is_array($response['json']) &&
            !containsPrivateFields(
                $response['json']
            )
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 11. Administrator permissions
    |--------------------------------------------------------------------------
    */

    echo "\nADMINISTRATOR PERMISSIONS\n";

    expectStatus(
        'Regular user cannot access global statistics',
        request(
            'GET',
            '/admin/ratings/statistics',
            $cookieA
        ),
        403
    );

    expectStatus(
        'Administrator can access global statistics',
        request(
            'GET',
            '/admin/ratings/statistics',
            $adminCookie
        ),
        200
    );

    /*
    |--------------------------------------------------------------------------
    | 12. Valid owner update
    |--------------------------------------------------------------------------
    */

    echo "\nVALID OWNER UPDATE\n";

    expectStatus(
        'Owner updates own rating',
        request(
            'PATCH',
            "/ratings/{$ratingId}",
            $cookieA,
            [
                'rating' => 4,
                'review' => 'Updated security review.'
            ],
            $tokenA
        ),
        200
    );

    $updated = getRating(
        $pdo,
        $userA['id'],
        $recipeId
    );

    check(
        'Rating updated to four stars',
        (int) ($updated['rating'] ?? 0) === 4
    );

    check(
        'Rating ownership preserved',
        (int) ($updated['user_id'] ?? 0)
            === $userA['id']
    );

    /*
    |--------------------------------------------------------------------------
    | 13. Logout protection
    |--------------------------------------------------------------------------
    */

    echo "\nLOGOUT PROTECTION\n";

    expectStatus(
        'User A logs out',
        request(
            'POST',
            '/auth/logout',
            $cookieA,
            [],
            $tokenA
        ),
        200
    );

    expectStatus(
        'Logged-out user cannot access history',
        request(
            'GET',
            '/ratings/me',
            $cookieA
        ),
        401
    );

    expectStatus(
        'Old CSRF token cannot be reused',
        request(
            'PATCH',
            "/ratings/{$ratingId}",
            $cookieA,
            ['rating' => 1],
            $tokenA
        ),
        403
    );

    $newGuestToken = getCsrf($cookieA);

    expectStatus(
        'Valid guest CSRF does not bypass authentication',
        request(
            'DELETE',
            "/ratings/{$ratingId}",
            $cookieA,
            null,
            $newGuestToken
        ),
        401
    );

    check(
        'Logout attacks preserved rating',
        getRating(
            $pdo,
            $userA['id'],
            $recipeId
        ) === $updated
    );

    /*
    |--------------------------------------------------------------------------
    | 14. Valid owner deletion
    |--------------------------------------------------------------------------
    */

    echo "\nVALID OWNER DELETION\n";

    $tokenA = login(
        $userA,
        $cookieA
    );

    expectStatus(
        'Owner deletes own rating',
        request(
            'DELETE',
            "/ratings/{$ratingId}",
            $cookieA,
            null,
            $tokenA
        ),
        200
    );

    check(
        'Rating removed from database',
        getRating(
            $pdo,
            $userA['id'],
            $recipeId
        ) === null
    );

    expectStatus(
        'Repeated deletion returns not found',
        request(
            'DELETE',
            "/ratings/{$ratingId}",
            $cookieA,
            null,
            $tokenA
        ),
        404
    );

} catch (Throwable $exception) {

    check(
        'Security test execution completed',
        false
    );

    echo get_class($exception) . PHP_EOL;

    echo $exception->getMessage() . PHP_EOL;

} finally {

    /*
    |--------------------------------------------------------------------------
    | 15. Remove temporary data
    |--------------------------------------------------------------------------
    */

    echo "\nTEST DATA CLEANUP\n";

    if ($pdo instanceof PDO) {

        foreach ($testUsers as $user) {

            try {

                $statement = $pdo->prepare("
                    DELETE FROM users
                    WHERE id = ?
                      AND email = ?
                ");

                $statement->execute([
                    $user['id'],
                    $user['email']
                ]);

                check(
                    "Temporary user {$user['id']} removed",
                    $statement->rowCount() === 1
                );

            } catch (Throwable $exception) {

                check(
                    "Cleanup user {$user['id']}",
                    false
                );
            }
        }

        foreach ($testRecipes as $id => $title) {

            try {

                $statement = $pdo->prepare("
                    DELETE FROM recipes
                    WHERE id = ?
                      AND title = ?
                ");

                $statement->execute([
                    $id,
                    $title
                ]);

                check(
                    "Temporary recipe {$id} removed",
                    $statement->rowCount() === 1
                );

            } catch (Throwable $exception) {

                check(
                    "Cleanup recipe {$id}",
                    false
                );
            }
        }

        if ($baseline !== null) {

            try {

                $after = snapshot($pdo);

                foreach ($baseline as $table => $count) {

                    check(
                        "{$table} record count restored",
                        $after[$table] === $count
                    );
                }

            } catch (Throwable $exception) {

                check(
                    'Database snapshot verification',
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
| Final report
|--------------------------------------------------------------------------
*/

echo "\n========================================\n";
echo "RATING API SECURITY TEST RESULTS\n";
echo "========================================\n";

echo "Total tests : " .
    ($passed + $failed) .
    PHP_EOL;

echo "Passed      : {$passed}\n";
echo "Failed      : {$failed}\n";

echo "Status      : " .
    ($failed === 0 ? 'PASSED' : 'FAILED') .
    PHP_EOL;

echo "========================================\n";

exit($failed === 0 ? 0 : 1);
