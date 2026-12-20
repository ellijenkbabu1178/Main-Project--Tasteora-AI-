<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../../backend/config/database.php';

if (!extension_loaded('curl')) {
    exit("PHP cURL extension is required.\n");
}

$pdo = getDatabaseConnection();

$baseUrl = 'http://tasteora.local/api/v1';

$passed = 0;
$failed = 0;

$temporaryUserId = null;

$email = 'favourite.security.' .
    bin2hex(random_bytes(12)) .
    '@example.com';

$password = 'Tasteora Security Test 2026!';

$cookieFile = tempnam(
    sys_get_temp_dir(),
    'tasteora_security_'
);

if ($cookieFile === false) {
    exit("Unable to create temporary cookie file.\n");
}

/*
|--------------------------------------------------------------------------
| Test assertion
|--------------------------------------------------------------------------
*/

function check(
    string $label,
    bool $condition
): void {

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
| HTTP request helper
|--------------------------------------------------------------------------
*/

function request(
    string $method,
    string $path,
    ?array $body = null,
    ?string $csrfToken = null,
    ?string $origin = null
): array {

    global $baseUrl, $cookieFile;

    $headers = [
        'Accept: application/json'
    ];

    if ($body !== null) {

        $headers[] = 'Content-Type: application/json';
    }

    if ($csrfToken !== null) {

        $headers[] = 'X-CSRF-Token: ' . $csrfToken;
    }

    if ($origin !== null) {

        $headers[] = 'Origin: ' . $origin;
    }

    $curl = curl_init($baseUrl . $path);

    curl_setopt_array($curl, [

        CURLOPT_CUSTOMREQUEST => $method,

        CURLOPT_RETURNTRANSFER => true,

        CURLOPT_HTTPHEADER => $headers,

        CURLOPT_COOKIEFILE => $cookieFile,

        CURLOPT_COOKIEJAR => $cookieFile,

        CURLOPT_CONNECTTIMEOUT => 5,

        CURLOPT_TIMEOUT => 15,

        CURLOPT_FOLLOWLOCATION => false
    ]);

    if ($body !== null) {

        curl_setopt(
            $curl,
            CURLOPT_POSTFIELDS,
            json_encode(
                $body,
                JSON_THROW_ON_ERROR
            )
        );
    }

    $response = curl_exec($curl);

    if ($response === false) {

        $error = curl_error($curl);

        unset($curl);

        throw new RuntimeException($error);
    }

    $status = (int) curl_getinfo(
        $curl,
        CURLINFO_HTTP_CODE
    );

    curl_setopt(
        $curl,
        CURLOPT_COOKIELIST,
        'FLUSH'
    );

    unset($curl);

    return [

        'status' => $status,

        'body' => json_decode(
            $response,
            true,
            512,
            JSON_THROW_ON_ERROR
        )
    ];
}

/*
|--------------------------------------------------------------------------
| HTTP status verification
|--------------------------------------------------------------------------
*/

function verifyStatus(
    string $label,
    array $response,
    int $expected
): bool {

    $actual = $response['status'];

    $valid = $actual === $expected;

    check(
        "{$label}: expected {$expected}, received {$actual}",
        $valid
    );

    if (!$valid) {

        echo "       Response: " .

            json_encode(
                $response['body'],
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES
            ) .

            PHP_EOL;
    }

    return $valid;
}

function requireStatus(
    string $label,
    array $response,
    int $expected
): void {

    if (!verifyStatus(
        $label,
        $response,
        $expected
    )) {

        throw new RuntimeException(
            "Required operation failed: {$label}"
        );
    }
}

/*
|--------------------------------------------------------------------------
| Database verification
|--------------------------------------------------------------------------
*/

function favouriteExists(
    PDO $pdo,
    int $userId,
    int $recipeId
): bool {

    $statement = $pdo->prepare("
        SELECT COUNT(*)
        FROM favourites
        WHERE user_id = :user_id
          AND recipe_id = :recipe_id
    ");

    $statement->execute([

        'user_id' => $userId,

        'recipe_id' => $recipeId
    ]);

    return (int) $statement->fetchColumn() > 0;
}

function databaseSnapshot(PDO $pdo): array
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
            ->query("SELECT COUNT(*) FROM {$table}")
            ->fetchColumn();
    }

    return $counts;
}

/*
|--------------------------------------------------------------------------
| Start security tests
|--------------------------------------------------------------------------
*/

$initialCounts = databaseSnapshot($pdo);

echo "\n========================================\n";
echo "TASTEORA AI - FAVOURITE SECURITY TESTS\n";
echo "========================================\n";

try {

    /*
    |--------------------------------------------------------------------------
    | 1. API availability
    |--------------------------------------------------------------------------
    */

    requireStatus(

        'API health check',

        request('GET', '/health'),

        200
    );

    /*
    |--------------------------------------------------------------------------
    | 2. Select an existing recipe
    |--------------------------------------------------------------------------
    */

    $recipeId = (int) $pdo->query("
        SELECT id
        FROM recipes
        ORDER BY id ASC
        LIMIT 1
    ")->fetchColumn();

    check(
        'Existing recipe available',
        $recipeId > 0
    );

    if ($recipeId < 1) {

        throw new RuntimeException(
            'No recipes available for testing.'
        );
    }

    $payload = [

        'recipe_id' => $recipeId
    ];

    /*
    |--------------------------------------------------------------------------
    | 3. Obtain guest CSRF token
    |--------------------------------------------------------------------------
    */

    $response = request(
        'GET',
        '/csrf-token'
    );

    requireStatus(
        'Guest CSRF token request',
        $response,
        200
    );

    $guestToken =
        $response['body']['data']['csrf_token']
        ?? '';

    check(

        'Guest CSRF token format is valid',

        preg_match(
            '/^[a-f0-9]{64}$/D',
            $guestToken
        ) === 1
    );

    /*
    |--------------------------------------------------------------------------
    | 4. Guest mutation with valid CSRF
    |--------------------------------------------------------------------------
    */

    verifyStatus(

        'Guest cannot add favourite with valid CSRF',

        request(
            'POST',
            '/favourites',
            $payload,
            $guestToken
        ),

        401
    );

    verifyStatus(

        'Guest cannot toggle favourite with valid CSRF',

        request(
            'POST',
            '/favourites/toggle',
            $payload,
            $guestToken
        ),

        401
    );

    verifyStatus(

        'Guest cannot remove favourite with valid CSRF',

        request(
            'DELETE',
            "/favourites/{$recipeId}",
            null,
            $guestToken
        ),

        401
    );

    /*
    |--------------------------------------------------------------------------
    | 5. Register temporary account
    |--------------------------------------------------------------------------
    */

    $response = request(

        'POST',

        '/auth/register',

        [

            'name' => 'Temporary Favourite Security User',

            'email' => $email,

            'password' => $password,

            'confirm_password' => $password
        ],

        $guestToken
    );

    requireStatus(
        'Temporary user registration',
        $response,
        201
    );

    $statement = $pdo->prepare("
        SELECT id, role
        FROM users
        WHERE email = :email
    ");

    $statement->execute([
        'email' => $email
    ]);

    $user = $statement->fetch();

    if (!$user) {

        throw new RuntimeException(
            'Temporary account not found.'
        );
    }

    $temporaryUserId = (int) $user['id'];

    check(
        'Temporary user has regular user role',
        $user['role'] === 'user'
    );

    /*
    |--------------------------------------------------------------------------
    | 6. Obtain current CSRF token and log in
    |--------------------------------------------------------------------------
    */

    $response = request(
        'GET',
        '/csrf-token'
    );

    requireStatus(
        'Pre-login CSRF token request',
        $response,
        200
    );

    $preLoginToken =
        $response['body']['data']['csrf_token']
        ?? '';

    $response = request(

        'POST',

        '/auth/login',

        [

            'email' => $email,

            'password' => $password
        ],

        $preLoginToken
    );

    requireStatus(
        'Temporary user login',
        $response,
        200
    );

    $authToken =
        $response['body']['data']['csrf_token']
        ?? '';

    check(

        'Authenticated CSRF token format is valid',

        preg_match(
            '/^[a-f0-9]{64}$/D',
            $authToken
        ) === 1
    );

    check(

        'CSRF token rotated after login',

        $authToken !== '' &&

        $authToken !== $preLoginToken
    );

    /*
    |--------------------------------------------------------------------------
    | 7. Verify authenticated identity
    |--------------------------------------------------------------------------
    */

    $response = request(
        'GET',
        '/auth/me'
    );

    requireStatus(
        'Authenticated identity request',
        $response,
        200
    );

    check(

        'Authenticated user ID is correct',

        (int) (
            $response['body']['data']['user']['id']
            ?? 0
        ) === $temporaryUserId
    );

    check(

        'User has favourite management permission',

        in_array(

            'favourite.manage',

            $response['body']['data']['permissions']
                ?? [],

            true
        )
    );

    /*
    |--------------------------------------------------------------------------
    | 8. Authenticated read endpoints
    |--------------------------------------------------------------------------
    */

    $readEndpoints = [

        '/favourites',

        '/favourites/ids',

        '/favourites/count',

        '/favourites/summary',

        "/favourites/{$recipeId}/status"
    ];

    foreach ($readEndpoints as $endpoint) {

        verifyStatus(

            "Authenticated GET {$endpoint}",

            request('GET', $endpoint),

            200
        );
    }

    check(

        'Temporary user starts without favourite',

        !favouriteExists(
            $pdo,
            $temporaryUserId,
            $recipeId
        )
    );

    /*
    |--------------------------------------------------------------------------
    | 9. Reject missing CSRF token
    |--------------------------------------------------------------------------
    */

    verifyStatus(

        'Add favourite without CSRF',

        request(
            'POST',
            '/favourites',
            $payload
        ),

        403
    );

    check(

        'Missing CSRF did not create favourite',

        !favouriteExists(
            $pdo,
            $temporaryUserId,
            $recipeId
        )
    );

    /*
    |--------------------------------------------------------------------------
    | 10. Reject invalid CSRF token
    |--------------------------------------------------------------------------
    */

    $invalidToken = bin2hex(random_bytes(32));

    verifyStatus(

        'Add favourite with invalid CSRF',

        request(
            'POST',
            '/favourites',
            $payload,
            $invalidToken
        ),

        403
    );

    check(

        'Invalid CSRF did not create favourite',

        !favouriteExists(
            $pdo,
            $temporaryUserId,
            $recipeId
        )
    );

    /*
    |--------------------------------------------------------------------------
    | 11. Reject old pre-login CSRF token
    |--------------------------------------------------------------------------
    */

    verifyStatus(

        'Old pre-login CSRF token rejected',

        request(
            'POST',
            '/favourites',
            $payload,
            $preLoginToken
        ),

        403
    );

    check(

        'Old CSRF did not create favourite',

        !favouriteExists(
            $pdo,
            $temporaryUserId,
            $recipeId
        )
    );

    /*
    |--------------------------------------------------------------------------
    | 12. Reject cross-origin mutation
    |--------------------------------------------------------------------------
    */

    verifyStatus(

        'Cross-origin add request rejected',

        request(

            'POST',

            '/favourites',

            $payload,

            $authToken,

            'https://untrusted.example'
        ),

        403
    );

    check(

        'Cross-origin request did not create favourite',

        !favouriteExists(
            $pdo,
            $temporaryUserId,
            $recipeId
        )
    );

    /*
    |--------------------------------------------------------------------------
    | 13. Reject client-supplied user ID
    |--------------------------------------------------------------------------
    */

    verifyStatus(

        'Client-supplied user ID rejected',

        request(

            'POST',

            '/favourites',

            [

                'recipe_id' => $recipeId,

                'user_id' => 1
            ],

            $authToken
        ),

        422
    );

    check(

        'Invalid ownership payload did not create favourite',

        !favouriteExists(
            $pdo,
            $temporaryUserId,
            $recipeId
        )
    );

    /*
    |--------------------------------------------------------------------------
    | 14. Allow valid authenticated mutation
    |--------------------------------------------------------------------------
    */

    requireStatus(

        'Add favourite with valid CSRF',

        request(

            'POST',

            '/favourites',

            $payload,

            $authToken,

            'http://tasteora.local'
        ),

        200
    );

    check(

        'Favourite saved for authenticated user',

        favouriteExists(
            $pdo,
            $temporaryUserId,
            $recipeId
        )
    );

    /*
    |--------------------------------------------------------------------------
    | 15. Verify favourite count
    |--------------------------------------------------------------------------
    */

    $response = request(
        'GET',
        '/favourites/count'
    );

    requireStatus(
        'Favourite count after add',
        $response,
        200
    );

    check(

        'Favourite count equals one',

        (
            $response['body']['data']['total_favourites']
            ?? null
        ) === 1
    );

    /*
    |--------------------------------------------------------------------------
    | 16. Verify individual favourite
    |--------------------------------------------------------------------------
    */

    verifyStatus(

        'Retrieve saved favourite',

        request(
            'GET',
            "/favourites/{$recipeId}"
        ),

        200
    );

    $response = request(

        'GET',

        "/favourites/{$recipeId}/status"
    );

    if (verifyStatus(
        'Retrieve saved favourite status',
        $response,
        200
    )) {

        check(

            'Saved favourite status is true',

            (
                $response['body']['data']['is_favourite']
                ?? null
            ) === true
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 17. Protect existing favourite from unauthorized removal
    |--------------------------------------------------------------------------
    */

    verifyStatus(

        'Delete favourite without CSRF rejected',

        request(

            'DELETE',

            "/favourites/{$recipeId}"
        ),

        403
    );

    check(

        'Favourite preserved after missing CSRF',

        favouriteExists(
            $pdo,
            $temporaryUserId,
            $recipeId
        )
    );

    verifyStatus(

        'Delete favourite with invalid CSRF rejected',

        request(

            'DELETE',

            "/favourites/{$recipeId}",

            null,

            $invalidToken
        ),

        403
    );

    check(

        'Favourite preserved after invalid CSRF',

        favouriteExists(
            $pdo,
            $temporaryUserId,
            $recipeId
        )
    );

    /*
    |--------------------------------------------------------------------------
    | 18. Protect toggle endpoint
    |--------------------------------------------------------------------------
    */

    verifyStatus(

        'Toggle favourite without CSRF rejected',

        request(

            'POST',

            '/favourites/toggle',

            $payload
        ),

        403
    );

    check(

        'Favourite preserved after unauthorized toggle',

        favouriteExists(
            $pdo,
            $temporaryUserId,
            $recipeId
        )
    );

    /*
    |--------------------------------------------------------------------------
    | 19. Valid favourite removal
    |--------------------------------------------------------------------------
    */

    requireStatus(

        'Delete favourite with valid CSRF',

        request(

            'DELETE',

            "/favourites/{$recipeId}",

            null,

            $authToken
        ),

        200
    );

    check(

        'Favourite successfully removed',

        !favouriteExists(
            $pdo,
            $temporaryUserId,
            $recipeId
        )
    );

    /*
    |--------------------------------------------------------------------------
    | 20. Verify count after removal
    |--------------------------------------------------------------------------
    */

    $response = request(
        'GET',
        '/favourites/count'
    );

    requireStatus(
        'Favourite count after removal',
        $response,
        200
    );

    check(

        'Favourite count returns to zero',

        (
            $response['body']['data']['total_favourites']
            ?? null
        ) === 0
    );

    /*
    |--------------------------------------------------------------------------
    | 21. Logout and session protection
    |--------------------------------------------------------------------------
    */

    requireStatus(

        'Authenticated logout',

        request(

            'POST',

            '/auth/logout',

            null,

            $authToken
        ),

        200
    );

    foreach ($readEndpoints as $endpoint) {

        verifyStatus(

            "After logout GET {$endpoint}",

            request('GET', $endpoint),

            401
        );
    }

} catch (Throwable $exception) {

    check(
        'Security test execution completed',
        false
    );

    echo "Execution error: " .

        $exception->getMessage() .

        PHP_EOL;

} finally {

    /*
    |--------------------------------------------------------------------------
    | 22. Safe temporary account cleanup
    |--------------------------------------------------------------------------
    */

    echo "\nTEMPORARY DATA CLEANUP\n";

    try {

        $statement = $pdo->prepare("
            SELECT id
            FROM users
            WHERE email = :email
        ");

        $statement->execute([
            'email' => $email
        ]);

        $foundId = $statement->fetchColumn();

        if ($foundId !== false) {

            $temporaryUserId = (int) $foundId;

            $statement = $pdo->prepare("
                DELETE FROM users
                WHERE id = :id
                  AND email = :email
            ");

            $statement->execute([

                'id' => $temporaryUserId,

                'email' => $email
            ]);

            check(

                'Temporary security user removed',

                $statement->rowCount() === 1
            );

            $statement = $pdo->prepare("
                SELECT COUNT(*)
                FROM favourites
                WHERE user_id = :user_id
            ");

            $statement->execute([
                'user_id' => $temporaryUserId
            ]);

            check(

                'Temporary favourite records removed',

                (int) $statement->fetchColumn() === 0
            );
        }

    } catch (Throwable $exception) {

        check('Temporary account cleanup', false);

        echo $exception->getMessage() . PHP_EOL;
    }

    if (is_file($cookieFile)) {

        check(

            'Temporary session cookie file removed',

            unlink($cookieFile)
        );
    }

    $finalCounts = databaseSnapshot($pdo);

    foreach ($initialCounts as $table => $count) {

        check(

            "{$table}: original record count restored",

            $finalCounts[$table] === $count
        );
    }
}

/*
|--------------------------------------------------------------------------
| Final test report
|--------------------------------------------------------------------------
*/

echo "\n========================================\n";
echo "FAVOURITE SECURITY TEST RESULTS\n";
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
