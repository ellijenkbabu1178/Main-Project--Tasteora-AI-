<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ .
    '/../../backend/config/database.php';

if (!extension_loaded('curl')) {
    fwrite(STDERR, "PHP cURL extension is required.\n");
    exit(1);
}

$pdo = getDatabaseConnection();

$baseUrl = 'http://tasteora.local/api/v1';

$passed = 0;
$failed = 0;

$temporaryUsers = [];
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
| HTTP request helper
|--------------------------------------------------------------------------
*/

function apiRequest(
    array $client,
    string $method,
    string $path,
    ?array $body = null,
    bool $useCsrf = true
): array {

    global $baseUrl;

    $headers = [
        'Accept: application/json'
    ];

    if ($body !== null) {

        $headers[] =
            'Content-Type: application/json';
    }

    if (
        $useCsrf &&
        !empty($client['csrf_token'])
    ) {

        $headers[] = 'X-CSRF-Token: ' .
            $client['csrf_token'];
    }

    $curl = curl_init($baseUrl . $path);

    if ($curl === false) {
        throw new RuntimeException(
            'Unable to initialize cURL.'
        );
    }

    curl_setopt_array($curl, [

        CURLOPT_CUSTOMREQUEST => $method,

        CURLOPT_RETURNTRANSFER => true,

        CURLOPT_HTTPHEADER => $headers,

        CURLOPT_COOKIEFILE => $client['cookie'],

        CURLOPT_COOKIEJAR => $client['cookie'],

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

    $rawResponse = curl_exec($curl);

    if ($rawResponse === false) {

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
            $rawResponse,
            true,
            512,
            JSON_THROW_ON_ERROR
        )
    ];
}

/*
|--------------------------------------------------------------------------
| Verify HTTP response
|--------------------------------------------------------------------------
*/

function expectStatus(
    string $label,
    array $response,
    int $expected
): array {

    $actual = $response['status'];

    $valid = $actual === $expected;

    check(

        "{$label}: expected {$expected}, received {$actual}",

        $valid
    );

    if (!$valid) {

        // Avoid printing credentials or session tokens.

        echo "       Message: " .
            ($response['body']['message'] ?? 'Unknown error') .
            PHP_EOL;

        throw new RuntimeException(
            "Unexpected response: {$label}"
        );
    }

    return $response['body']['data'] ?? [];
}

/*
|--------------------------------------------------------------------------
| Create temporary authenticated client
|--------------------------------------------------------------------------
*/

function createClient(
    PDO $pdo,
    string $label,
    string $role = 'user'
): array {

    global $temporaryUsers, $cookieFiles;

    if (!in_array($role, ['user', 'admin'], true)) {

        throw new InvalidArgumentException(
            'Invalid test role.'
        );
    }

    $email = 'favourite.integration.' .
        bin2hex(random_bytes(12)) .
        '@example.com';

    $password = 'Tasteora-' .
        bin2hex(random_bytes(16)) .
        '!';

    $statement = $pdo->prepare("
        INSERT INTO users (
            name,
            email,
            password,
            role
        )
        VALUES (
            :name,
            :email,
            :password,
            :role
        )
    ");

    $statement->execute([

        'name' => 'Temporary Integration ' . $label,

        'email' => $email,

        'password' => password_hash(
            $password,
            PASSWORD_BCRYPT
        ),

        'role' => $role
    ]);

    $userId = (int) $pdo->lastInsertId();

    $temporaryUsers[] = [

        'id' => $userId,

        'email' => $email
    ];

    $cookie = tempnam(
        sys_get_temp_dir(),
        'tasteora_integration_'
    );

    if ($cookie === false) {

        throw new RuntimeException(
            'Unable to create cookie file.'
        );
    }

    $cookieFiles[] = $cookie;

    $client = [

        'label' => $label,

        'user_id' => $userId,

        'role' => $role,

        'cookie' => $cookie,

        'csrf_token' => null
    ];

    $data = expectStatus(

        "{$label}: guest CSRF token",

        apiRequest(
            $client,
            'GET',
            '/csrf-token'
        ),

        200
    );

    $client['csrf_token'] =
        $data['csrf_token'] ?? '';

    $data = expectStatus(

        "{$label}: login",

        apiRequest(

            $client,

            'POST',

            '/auth/login',

            [

                'email' => $email,

                'password' => $password
            ]
        ),

        200
    );

    $client['csrf_token'] =
        $data['csrf_token'] ?? '';

    if (
        preg_match(
            '/^[a-f0-9]{64}$/D',
            $client['csrf_token']
        ) !== 1
    ) {

        throw new RuntimeException(
            "{$label}: invalid authenticated CSRF token."
        );
    }

    $data = expectStatus(

        "{$label}: authenticated identity",

        apiRequest(
            $client,
            'GET',
            '/auth/me'
        ),

        200
    );

    check(

        "{$label}: correct authenticated identity",

        (int) ($data['user']['id'] ?? 0)
            === $userId
    );

    check(

        "{$label}: correct account role",

        ($data['user']['role'] ?? null)
            === $role
    );

    check(

        "{$label}: favourite permission available",

        in_array(

            'favourite.manage',

            $data['permissions'] ?? [],

            true
        )
    );

    return $client;
}

/*
|--------------------------------------------------------------------------
| Database favourite IDs
|--------------------------------------------------------------------------
*/

function databaseFavouriteIds(
    PDO $pdo,
    int $userId
): array {

    $statement = $pdo->prepare("
        SELECT recipe_id
        FROM favourites
        WHERE user_id = :user_id
        ORDER BY recipe_id ASC
    ");

    $statement->execute([
        'user_id' => $userId
    ]);

    return array_map(
        'intval',
        $statement->fetchAll(PDO::FETCH_COLUMN)
    );
}

/*
|--------------------------------------------------------------------------
| Verify favourite collection
|--------------------------------------------------------------------------
*/

function verifyCollection(
    PDO $pdo,
    array $client,
    array $expectedIds
): void {

    $label = $client['label'];

    sort($expectedIds);

    $expectedCount = count($expectedIds);

    $databaseIds = databaseFavouriteIds(

        $pdo,

        $client['user_id']
    );

    check(

        "{$label}: database collection correct",

        $databaseIds === $expectedIds
    );

    /*
    |--------------------------------------------------------------------------
    | GET /favourites
    |--------------------------------------------------------------------------
    */

    $data = expectStatus(

        "{$label}: retrieve favourites",

        apiRequest(
            $client,
            'GET',
            '/favourites'
        ),

        200
    );

    $records = $data['favourites'] ?? null;

    check(

        "{$label}: collection is an array",

        is_array($records)
    );

    if (!is_array($records)) {

        throw new RuntimeException(
            'Invalid favourite collection response.'
        );
    }

    $actualIds = array_map(

        static fn(array $record): int =>
            (int) ($record['recipe_id'] ?? 0),

        $records
    );

    sort($actualIds);

    check(

        "{$label}: collection recipe IDs correct",

        $actualIds === $expectedIds
    );

    /*
    |--------------------------------------------------------------------------
    | GET /favourites/ids
    |--------------------------------------------------------------------------
    */

    $data = expectStatus(

        "{$label}: retrieve favourite IDs",

        apiRequest(
            $client,
            'GET',
            '/favourites/ids'
        ),

        200
    );

    $actualIds = $data['recipe_ids'] ?? null;

    if (!is_array($actualIds)) {

        throw new RuntimeException(
            'Invalid favourite IDs response.'
        );
    }

    sort($actualIds);

    check(

        "{$label}: saved IDs match expected IDs",

        $actualIds === $expectedIds
    );

    check(

        "{$label}: IDs endpoint count correct",

        ($data['total_favourites'] ?? null)
            === $expectedCount
    );

    /*
    |--------------------------------------------------------------------------
    | GET /favourites/count
    |--------------------------------------------------------------------------
    */

    $data = expectStatus(

        "{$label}: retrieve favourite count",

        apiRequest(
            $client,
            'GET',
            '/favourites/count'
        ),

        200
    );

    check(

        "{$label}: favourite count correct",

        ($data['total_favourites'] ?? null)
            === $expectedCount
    );

    /*
    |--------------------------------------------------------------------------
    | GET /favourites/summary
    |--------------------------------------------------------------------------
    */

    $data = expectStatus(

        "{$label}: retrieve favourite summary",

        apiRequest(
            $client,
            'GET',
            '/favourites/summary'
        ),

        200
    );

    check(

        "{$label}: summary count correct",

        ($data['total_favourites'] ?? null)
            === $expectedCount
    );
}

/*
|--------------------------------------------------------------------------
| Verify individual favourite status
|--------------------------------------------------------------------------
*/

function verifyFavouriteStatus(
    array $client,
    int $recipeId,
    bool $expected
): void {

    $label = $client['label'];

    $data = expectStatus(

        "{$label}: recipe {$recipeId} status",

        apiRequest(

            $client,

            'GET',

            "/favourites/{$recipeId}/status"
        ),

        200
    );

    check(

        "{$label}: status recipe ID correct",

        ($data['recipe_id'] ?? null)
            === $recipeId
    );

    check(

        "{$label}: favourite status correct",

        ($data['is_favourite'] ?? null)
            === $expected
    );
}

/*
|--------------------------------------------------------------------------
| Add favourite
|--------------------------------------------------------------------------
*/

function addFavourite(
    array $client,
    int $recipeId
): array {

    return expectStatus(

        "{$client['label']}: add recipe {$recipeId}",

        apiRequest(

            $client,

            'POST',

            '/favourites',

            ['recipe_id' => $recipeId]
        ),

        200
    );
}

/*
|--------------------------------------------------------------------------
| Remove favourite
|--------------------------------------------------------------------------
*/

function removeFavourite(
    array $client,
    int $recipeId
): array {

    return expectStatus(

        "{$client['label']}: remove recipe {$recipeId}",

        apiRequest(

            $client,

            'DELETE',

            "/favourites/{$recipeId}"
        ),

        200
    );
}

/*
|--------------------------------------------------------------------------
| Toggle favourite
|--------------------------------------------------------------------------
*/

function toggleFavourite(
    array $client,
    int $recipeId,
    bool $expected
): void {

    $data = expectStatus(

        "{$client['label']}: toggle recipe {$recipeId}",

        apiRequest(

            $client,

            'POST',

            '/favourites/toggle',

            ['recipe_id' => $recipeId]
        ),

        200
    );

    check(

        'Toggle action correct',

        ($data['action'] ?? null) ===
            ($expected ? 'added' : 'removed')
    );

    check(

        'Toggle status correct',

        ($data['is_favourite'] ?? null)
            === $expected
    );

    check(

        'Toggle recipe ID correct',

        ($data['recipe_id'] ?? null)
            === $recipeId
    );

    verifyFavouriteStatus(
        $client,
        $recipeId,
        $expected
    );
}

/*
|--------------------------------------------------------------------------
| Start integration testing
|--------------------------------------------------------------------------
*/

$initialCounts = databaseSnapshot($pdo);

echo "\n========================================\n";
echo "TASTEORA AI - FAVOURITE INTEGRATION\n";
echo "========================================\n";

try {

    /*
    |--------------------------------------------------------------------------
    | 1. Select existing recipes
    |--------------------------------------------------------------------------
    */

    $recipeIds = array_map(

        'intval',

        $pdo->query("
            SELECT id
            FROM recipes
            ORDER BY id ASC
            LIMIT 3
        ")->fetchAll(PDO::FETCH_COLUMN)
    );

    if (count($recipeIds) !== 3) {

        throw new RuntimeException(
            'At least three recipes are required.'
        );
    }

    [$recipeA, $recipeB, $recipeC] = $recipeIds;

    check(
        'Three existing recipes available',
        true
    );

    /*
    |--------------------------------------------------------------------------
    | 2. Create independent authenticated users
    |--------------------------------------------------------------------------
    */

    $userA = createClient(
        $pdo,
        'User A'
    );

    $userB = createClient(
        $pdo,
        'User B'
    );

    $admin = createClient(
        $pdo,
        'Administrator',
        'admin'
    );

    check(

        'All three accounts are independent',

        count(array_unique([

            $userA['user_id'],

            $userB['user_id'],

            $admin['user_id']

        ])) === 3
    );

    /*
    |--------------------------------------------------------------------------
    | 3. Verify empty collections
    |--------------------------------------------------------------------------
    */

    verifyCollection($pdo, $userA, []);

    verifyCollection($pdo, $userB, []);

    verifyCollection($pdo, $admin, []);

    verifyFavouriteStatus(
        $userA,
        $recipeA,
        false
    );

    /*
    |--------------------------------------------------------------------------
    | 4. User A adds favourite
    |--------------------------------------------------------------------------
    */

    $data = addFavourite(
        $userA,
        $recipeA
    );

    check(

        'First add action is added',

        ($data['action'] ?? null)
            === 'added'
    );

    check(

        'First add returns favourite status true',

        ($data['is_favourite'] ?? null)
            === true
    );

    verifyCollection(
        $pdo,
        $userA,
        [$recipeA]
    );

    /*
    |--------------------------------------------------------------------------
    | 5. Duplicate prevention
    |--------------------------------------------------------------------------
    */

    for ($i = 1; $i <= 3; $i++) {

        addFavourite(
            $userA,
            $recipeA
        );
    }

    verifyCollection(
        $pdo,
        $userA,
        [$recipeA]
    );

    /*
    |--------------------------------------------------------------------------
    | 6. Add second favourite
    |--------------------------------------------------------------------------
    */

    addFavourite(
        $userA,
        $recipeB
    );

    verifyCollection(

        $pdo,

        $userA,

        [$recipeA, $recipeB]
    );

    /*
    |--------------------------------------------------------------------------
    | 7. Retrieve individual favourite
    |--------------------------------------------------------------------------
    */

    expectStatus(

        'User A retrieves own saved favourite',

        apiRequest(

            $userA,

            'GET',

            "/favourites/{$recipeA}"
        ),

        200
    );

    verifyFavouriteStatus(
        $userA,
        $recipeA,
        true
    );

    /*
    |--------------------------------------------------------------------------
    | 8. User B cannot see User A favourites
    |--------------------------------------------------------------------------
    */

    verifyCollection(
        $pdo,
        $userB,
        []
    );

    verifyFavouriteStatus(
        $userB,
        $recipeA,
        false
    );

    expectStatus(

        'User B cannot retrieve User A saved favourite',

        apiRequest(

            $userB,

            'GET',

            "/favourites/{$recipeA}"
        ),

        404
    );

    /*
    |--------------------------------------------------------------------------
    | 9. User B cannot delete User A favourite
    |--------------------------------------------------------------------------
    */

    removeFavourite(
        $userB,
        $recipeA
    );

    verifyCollection(

        $pdo,

        $userA,

        [$recipeA, $recipeB]
    );

    /*
    |--------------------------------------------------------------------------
    | 10. Both users save the same recipe
    |--------------------------------------------------------------------------
    */

    addFavourite(
        $userB,
        $recipeA
    );

    verifyCollection(
        $pdo,
        $userB,
        [$recipeA]
    );

    verifyCollection(

        $pdo,

        $userA,

        [$recipeA, $recipeB]
    );

    /*
    |--------------------------------------------------------------------------
    | 11. Reject client-supplied ownership
    |--------------------------------------------------------------------------
    */

    expectStatus(

        'User B cannot submit User A ID',

        apiRequest(

            $userB,

            'POST',

            '/favourites',

            [

                'recipe_id' => $recipeC,

                'user_id' => $userA['user_id']
            ]
        ),

        422
    );

    expectStatus(

        'User B cannot request User A collection',

        apiRequest(

            $userB,

            'GET',

            '/favourites?user_id=' .
                $userA['user_id']
        ),

        422
    );

    verifyCollection(
        $pdo,
        $userB,
        [$recipeA]
    );

    /*
    |--------------------------------------------------------------------------
    | 12. Toggle favourite
    |--------------------------------------------------------------------------
    */

    toggleFavourite(

        $userA,

        $recipeC,

        true
    );

    verifyCollection(

        $pdo,

        $userA,

        [$recipeA, $recipeB, $recipeC]
    );

    toggleFavourite(

        $userA,

        $recipeC,

        false
    );

    verifyCollection(

        $pdo,

        $userA,

        [$recipeA, $recipeB]
    );

    /*
    |--------------------------------------------------------------------------
    | 13. Administrator ownership restrictions
    |--------------------------------------------------------------------------
    */

    verifyCollection(
        $pdo,
        $admin,
        []
    );

    expectStatus(

        'Administrator cannot retrieve another saved favourite',

        apiRequest(

            $admin,

            'GET',

            "/favourites/{$recipeA}"
        ),

        404
    );

    removeFavourite(
        $admin,
        $recipeA
    );

    verifyCollection(

        $pdo,

        $userA,

        [$recipeA, $recipeB]
    );

    verifyCollection(
        $pdo,
        $userB,
        [$recipeA]
    );

    addFavourite(
        $admin,
        $recipeA
    );

    verifyCollection(
        $pdo,
        $admin,
        [$recipeA]
    );

    /*
    |--------------------------------------------------------------------------
    | 14. User A removes shared recipe
    |--------------------------------------------------------------------------
    */

    removeFavourite(
        $userA,
        $recipeA
    );

    verifyCollection(
        $pdo,
        $userA,
        [$recipeB]
    );

    verifyCollection(
        $pdo,
        $userB,
        [$recipeA]
    );

    verifyCollection(
        $pdo,
        $admin,
        [$recipeA]
    );

    /*
    |--------------------------------------------------------------------------
    | 15. Repeated removal is safe
    |--------------------------------------------------------------------------
    */

    removeFavourite(
        $userA,
        $recipeA
    );

    verifyCollection(
        $pdo,
        $userA,
        [$recipeB]
    );

    verifyFavouriteStatus(
        $userA,
        $recipeA,
        false
    );

    /*
    |--------------------------------------------------------------------------
    | 16. Invalid recipe identifiers
    |--------------------------------------------------------------------------
    */

    foreach ([
        0,
        -1,
        'abc',
        true,
        null,
        1.5,
        '2147483648'
    ] as $invalidId) {

        expectStatus(

            'Invalid recipe ID rejected',

            apiRequest(

                $userA,

                'POST',

                '/favourites',

                ['recipe_id' => $invalidId]
            ),

            422
        );
    }

    expectStatus(

        'Missing recipe ID rejected',

        apiRequest(

            $userA,

            'POST',

            '/favourites',

            ['unsupported_field' => true]
        ),

        422
    );

    /*
    |--------------------------------------------------------------------------
    | 17. Verify all three collections
    |--------------------------------------------------------------------------
    */

    verifyCollection(
        $pdo,
        $userA,
        [$recipeB]
    );

    verifyCollection(
        $pdo,
        $userB,
        [$recipeA]
    );

    verifyCollection(
        $pdo,
        $admin,
        [$recipeA]
    );

    /*
    |--------------------------------------------------------------------------
    | 18. Verify duplicate protection in database
    |--------------------------------------------------------------------------
    */

    $statement = $pdo->prepare("
        SELECT COUNT(*)
        FROM (
            SELECT user_id, recipe_id
            FROM favourites
            WHERE user_id IN (?, ?, ?)
            GROUP BY user_id, recipe_id
            HAVING COUNT(*) > 1
        ) AS duplicates
    ");

    $statement->execute([

        $userA['user_id'],

        $userB['user_id'],

        $admin['user_id']
    ]);

    check(

        'No duplicate favourite relationships',

        (int) $statement->fetchColumn() === 0
    );

    /*
    |--------------------------------------------------------------------------
    | 19. Remove all test favourites
    |--------------------------------------------------------------------------
    */

    removeFavourite(
        $userA,
        $recipeB
    );

    removeFavourite(
        $userB,
        $recipeA
    );

    removeFavourite(
        $admin,
        $recipeA
    );

    verifyCollection($pdo, $userA, []);

    verifyCollection($pdo, $userB, []);

    verifyCollection($pdo, $admin, []);

    /*
    |--------------------------------------------------------------------------
    | 20. Logout all authenticated users
    |--------------------------------------------------------------------------
    */

    foreach ([$userA, $userB, $admin] as $client) {

        expectStatus(

            "{$client['label']}: logout",

            apiRequest(

                $client,

                'POST',

                '/auth/logout'
            ),

            200
        );

        expectStatus(

            "{$client['label']}: access after logout",

            apiRequest(

                $client,

                'GET',

                '/favourites'
            ),

            401
        );
    }

} catch (Throwable $exception) {

    check(
        'Integration test execution completed',
        false
    );

    echo "Execution error: " .

        $exception->getMessage() .

        PHP_EOL;

} finally {

    /*
    |--------------------------------------------------------------------------
    | 21. Safe cleanup
    |--------------------------------------------------------------------------
    */

    echo "\nTEMPORARY DATA CLEANUP\n";

    foreach ($temporaryUsers as $user) {

        try {

            $statement = $pdo->prepare("
                DELETE FROM users
                WHERE id = :id
                  AND email = :email
            ");

            $statement->execute([

                'id' => $user['id'],

                'email' => $user['email']
            ]);

            check(

                "Temporary user {$user['id']} removed",

                $statement->rowCount() === 1
            );

            check(

                "User {$user['id']} favourites removed",

                databaseFavouriteIds(
                    $pdo,
                    $user['id']
                ) === []
            );

        } catch (Throwable $exception) {

            check(

                "Cleanup failed for user {$user['id']}",

                false
            );
        }
    }

    foreach ($cookieFiles as $cookie) {

        if (is_file($cookie)) {

            check(

                'Temporary cookie file removed',

                unlink($cookie)
            );
        }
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
| Final integration report
|--------------------------------------------------------------------------
*/

echo "\n========================================\n";
echo "FAVOURITE API INTEGRATION RESULTS\n";
echo "========================================\n";

echo "Total tests : " .
    ($passed + $failed) . PHP_EOL;

echo "Passed      : {$passed}\n";

echo "Failed      : {$failed}\n";

echo "Status      : " .
    ($failed === 0 ? 'PASSED' : 'FAILED') .
    PHP_EOL;

echo "========================================\n";

exit($failed === 0 ? 0 : 1);
