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

$testEmails = [];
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
| Create isolated cookie session
|--------------------------------------------------------------------------
*/

function createCookieFile(): string
{
    global $cookieFiles;

    $file = tempnam(
        sys_get_temp_dir(),
        'tasteora_integration_'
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
    ?string $csrf = null
): array {

    global $baseUrl;

    $headers = [
        'Accept: application/json'
    ];

    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
    }

    if ($csrf !== null) {
        $headers[] = 'X-CSRF-Token: ' . $csrf;
    }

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

    if ($body !== null) {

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

    $raw = curl_exec($curl);

    $status = (int) curl_getinfo(
        $curl,
        CURLINFO_HTTP_CODE
    );

    $error = curl_error($curl);

    unset($curl);

    if ($raw === false) {
        throw new RuntimeException(
            'HTTP request failed: ' . $error
        );
    }

    return [
        'status' => $status,
        'json' => json_decode($raw, true),
        'raw' => $raw
    ];
}

/*
|--------------------------------------------------------------------------
| Validate HTTP response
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
        "{$label}: valid JSON",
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
            'Invalid CSRF token.'
        );
    }

    return $token;
}

/*
|--------------------------------------------------------------------------
| Register temporary user through API
|--------------------------------------------------------------------------
*/

function registerUser(
    PDO $pdo,
    string $cookieFile,
    string $name
): array {

    global $testEmails;

    $email = 'rating.integration.' .
        bin2hex(random_bytes(12)) .
        '@example.com';

    $password = bin2hex(random_bytes(24));

    $testEmails[] = $email;

    $token = getCsrf($cookieFile);

    $response = request(
        'POST',
        '/auth/register',
        $cookieFile,
        [
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'confirm_password' => $password
        ],
        $token
    );

    expectStatus(
        "Register {$name}",
        $response,
        201
    );

    $statement = $pdo->prepare("
        SELECT id, name, email, password, role
        FROM users
        WHERE email = ?
    ");

    $statement->execute([$email]);

    $user = $statement->fetch(
        PDO::FETCH_ASSOC
    );

    if ($user === false) {
        throw new RuntimeException(
            'Registered user not found.'
        );
    }

    check(
        'Password stored as secure hash',
        password_verify(
            $password,
            $user['password']
        )
    );

    check(
        'Registered account has user role',
        $user['role'] === 'user'
    );

    return [
        'id' => (int) $user['id'],
        'name' => $name,
        'email' => $email,
        'password' => $password,
        'role' => 'user'
    ];
}

/*
|--------------------------------------------------------------------------
| Create temporary administrator
|--------------------------------------------------------------------------
*/

function createAdmin(PDO $pdo): array
{
    global $testEmails;

    $email = 'rating.integration.' .
        bin2hex(random_bytes(12)) .
        '@example.com';

    $password = bin2hex(random_bytes(24));

    $testEmails[] = $email;

    $statement = $pdo->prepare("
        INSERT INTO users
            (name, email, password, role)
        VALUES
            (?, ?, ?, 'admin')
    ");

    $statement->execute([
        'Integration Test Admin',
        $email,
        password_hash(
            $password,
            PASSWORD_BCRYPT
        )
    ]);

    return [
        'id' => (int) $pdo->lastInsertId(),
        'email' => $email,
        'password' => $password,
        'role' => 'admin'
    ];
}

/*
|--------------------------------------------------------------------------
| Login
|--------------------------------------------------------------------------
*/

function login(
    array $user,
    string $cookieFile
): string {

    $token = getCsrf($cookieFile);

    $response = request(
        'POST',
        '/auth/login',
        $cookieFile,
        [
            'email' => $user['email'],
            'password' => $user['password']
        ],
        $token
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
            'Login failed to return CSRF token.'
        );
    }

    check(
        'CSRF token rotated after login',
        $newToken !== $token
    );

    return $newToken;
}

/*
|--------------------------------------------------------------------------
| Create temporary recipe
|--------------------------------------------------------------------------
*/

function createRecipe(PDO $pdo): int
{
    global $testRecipes;

    $title = 'Temporary Rating Integration Test ' .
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
            'Temporary integration test recipe.',
            'Temporary test instructions.',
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
| Independent database statistics
|--------------------------------------------------------------------------
*/

function getStatistics(
    PDO $pdo,
    int $recipeId
): array {

    $statement = $pdo->prepare("
        SELECT
            COUNT(*) AS total_ratings,
            AVG(rating) AS average_rating,
            SUM(
                CASE
                    WHEN review IS NOT NULL
                     AND TRIM(review) <> ''
                    THEN 1
                    ELSE 0
                END
            ) AS written_reviews
        FROM ratings_reviews
        WHERE recipe_id = ?
    ");

    $statement->execute([$recipeId]);

    $record = $statement->fetch(
        PDO::FETCH_ASSOC
    );

    return [
        'total_ratings' =>
            (int) $record['total_ratings'],

        'average_rating' =>
            $record['average_rating'] === null
                ? null
                : (float) $record['average_rating'],

        'written_reviews' =>
            (int) $record['written_reviews']
    ];
}

/*
|--------------------------------------------------------------------------
| Extract API records
|--------------------------------------------------------------------------
*/

function getRecords(array $response): array
{
    $data = $response['json']['data'] ?? null;

    if (!is_array($data)) {
        throw new RuntimeException(
            'Response data is not an array.'
        );
    }

    if (array_is_list($data)) {
        return $data;
    }

    foreach (
        ['records', 'reviews', 'ratings', 'recipes']
        as $key
    ) {

        if (
            isset($data[$key]) &&
            is_array($data[$key])
        ) {
            return $data[$key];
        }
    }

    throw new RuntimeException(
        'Unexpected response fields: ' .
        implode(', ', array_keys($data))
    );
}

/*
|--------------------------------------------------------------------------
| Find recipe in ranking response
|--------------------------------------------------------------------------
*/

function containsRecipe(
    array $records,
    int $recipeId
): bool {

    foreach ($records as $record) {

        $id = $record['recipe_id']
            ?? $record['id']
            ?? null;

        if ((int) $id === $recipeId) {
            return true;
        }
    }

    return false;
}

/*
|--------------------------------------------------------------------------
| Compare API statistics with database
|--------------------------------------------------------------------------
*/

function verifyStatistics(
    PDO $pdo,
    int $recipeId,
    string $cookieFile
): void {

    $response = request(
        'GET',
        "/recipes/{$recipeId}/ratings/statistics",
        $cookieFile
    );

    expectStatus(
        'Retrieve recipe statistics',
        $response,
        200
    );

    $actual = $response['json']['data'] ?? [];

    $expected = getStatistics(
        $pdo,
        $recipeId
    );

    check(
        'API rating count matches database',

        array_key_exists('total_ratings', $actual) &&

        (int) $actual['total_ratings']
            === $expected['total_ratings']
    );

    $averageExists = array_key_exists(
        'average_rating',
        $actual
    );

    $average = $actual['average_rating'] ?? null;

    if ($expected['average_rating'] === null) {

        check(
            'Unrated recipe has null average',

            $averageExists &&
            $average === null
        );

    } else {

        check(
            'API average matches database',

            $averageExists &&
            is_numeric($average) &&

            abs(
                (float) $average -
                $expected['average_rating']
            ) < 0.011
        );
    }

    echo "Database statistics: " .
        json_encode($expected) . PHP_EOL;

    echo "API statistics: " .
        json_encode($actual) . PHP_EOL;
}

/*
|--------------------------------------------------------------------------
| Start integration tests
|--------------------------------------------------------------------------
*/

echo "========================================\n";
echo "RATING API INTEGRATION TESTS\n";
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
    $cookieC = createCookieFile();
    $adminCookie = createCookieFile();

    /*
    |--------------------------------------------------------------------------
    | 1. API health
    |--------------------------------------------------------------------------
    */

    echo "\nAPI HEALTH\n";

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
            'API is unavailable.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 2. Register users
    |--------------------------------------------------------------------------
    */

    echo "\nUSER REGISTRATION\n";

    $userA = registerUser(
        $pdo,
        $cookieA,
        'Integration User A'
    );

    $userB = registerUser(
        $pdo,
        $cookieB,
        'Integration User B'
    );

    $userC = registerUser(
        $pdo,
        $cookieC,
        'Integration User C'
    );

    $admin = createAdmin($pdo);

    /*
    |--------------------------------------------------------------------------
    | 3. Authenticate users
    |--------------------------------------------------------------------------
    */

    echo "\nAUTHENTICATION\n";

    $tokenA = login($userA, $cookieA);
    $tokenB = login($userB, $cookieB);
    $tokenC = login($userC, $cookieC);

    $adminToken = login(
        $admin,
        $adminCookie
    );

    expectStatus(
        'Authenticated user profile',
        request(
            'GET',
            '/auth/me',
            $cookieA
        ),
        200
    );

    /*
    |--------------------------------------------------------------------------
    | 4. Prepare recipe
    |--------------------------------------------------------------------------
    */

    echo "\nRECIPE DISCOVERY\n";

    $recipeId = createRecipe($pdo);

    expectStatus(
        'Retrieve recipe list',
        request(
            'GET',
            '/recipes',
            $guestCookie
        ),
        200
    );

    expectStatus(
        'Retrieve temporary recipe',
        request(
            'GET',
            "/recipes/{$recipeId}",
            $guestCookie
        ),
        200
    );

    verifyStatistics(
        $pdo,
        $recipeId,
        $guestCookie
    );

    /*
    |--------------------------------------------------------------------------
    | 5. Create three ratings
    |--------------------------------------------------------------------------
    */

    echo "\nRATING CREATION\n";

    $fixtures = [
        [
            $userA,
            $cookieA,
            $tokenA,
            5,
            'Excellent recipe.'
        ],
        [
            $userB,
            $cookieB,
            $tokenB,
            4,
            'Very easy to prepare.'
        ],
        [
            $userC,
            $cookieC,
            $tokenC,
            3,
            null
        ]
    ];

    $ratingIds = [];

    foreach ($fixtures as $fixture) {

        [
            $user,
            $cookie,
            $token,
            $stars,
            $review
        ] = $fixture;

        $response = request(
            'POST',
            '/ratings',
            $cookie,
            [
                'recipe_id' => $recipeId,
                'rating' => $stars,
                'review' => $review
            ],
            $token
        );

        expectStatus(
            "Create {$stars}-star rating",
            $response,
            201
        );

        $record = getRating(
            $pdo,
            $user['id'],
            $recipeId
        );

        if ($record === null) {
            throw new RuntimeException(
                'Created rating missing from database.'
            );
        }

        $ratingIds[$user['id']] =
            (int) $record['id'];

        check(
            'Stored rating value is correct',
            (int) $record['rating'] === $stars
        );

        check(
            'Stored review is correct',
            $record['review'] === $review
        );
    }

    $stats = getStatistics(
        $pdo,
        $recipeId
    );

    check(
        'Three ratings stored',
        $stats['total_ratings'] === 3
    );

    check(
        'Average rating is four',
        $stats['average_rating'] === 4.0
    );

    check(
        'Two written reviews stored',
        $stats['written_reviews'] === 2
    );

    /*
    |--------------------------------------------------------------------------
    | 6. Duplicate rating prevention
    |--------------------------------------------------------------------------
    */

    expectStatus(
        'Duplicate rating rejected',
        request(
            'POST',
            '/ratings',
            $cookieA,
            [
                'recipe_id' => $recipeId,
                'rating' => 1
            ],
            $tokenA
        ),
        409
    );

    /*
    |--------------------------------------------------------------------------
    | 7. Public reviews
    |--------------------------------------------------------------------------
    */

    echo "\nPUBLIC REVIEWS\n";

    $reviews = request(
        'GET',
        "/recipes/{$recipeId}/reviews?limit=10",
        $guestCookie
    );

    expectStatus(
        'Retrieve public reviews',
        $reviews,
        200
    );

    check(
        'Three rating records returned',
        count(getRecords($reviews)) === 3
    );

    $written = request(
        'GET',
        "/recipes/{$recipeId}/reviews?written_only=true",
        $guestCookie
    );

    expectStatus(
        'Filter written reviews',
        $written,
        200
    );

    check(
        'Two written reviews returned',
        count(getRecords($written)) === 2
    );

    $filtered = request(
        'GET',
        "/recipes/{$recipeId}/reviews?rating=5",
        $guestCookie
    );

    expectStatus(
        'Filter five-star ratings',
        $filtered,
        200
    );

    check(
        'One five-star rating returned',
        count(getRecords($filtered)) === 1
    );

    $sorted = request(
        'GET',
        "/recipes/{$recipeId}/reviews?sort=highest",
        $guestCookie
    );

    expectStatus(
        'Sort reviews by highest rating',
        $sorted,
        200
    );

    $stars = array_map(
        fn(array $record): int =>
            (int) $record['rating'],
        getRecords($sorted)
    );

    check(
        'Reviews sorted 5, 4, 3',
        $stars === [5, 4, 3]
    );

    $page = request(
        'GET',
        "/recipes/{$recipeId}/reviews?page=1&limit=2",
        $guestCookie
    );

    expectStatus(
        'Paginated public reviews',
        $page,
        200
    );

    check(
        'Pagination returns two records',
        count(getRecords($page)) === 2
    );

    expectStatus(
        'Retrieve recent reviews',
        request(
            'GET',
            '/reviews/recent?limit=10',
            $guestCookie
        ),
        200
    );

    /*
    |--------------------------------------------------------------------------
    | 8. Recipe statistics
    |--------------------------------------------------------------------------
    */

    echo "\nRECIPE STATISTICS\n";

    verifyStatistics(
        $pdo,
        $recipeId,
        $guestCookie
    );

    /*
    |--------------------------------------------------------------------------
    | 9. Personal rating history
    |--------------------------------------------------------------------------
    */

    echo "\nPERSONAL RATING HISTORY\n";

    $history = request(
        'GET',
        '/ratings/me',
        $cookieA
    );

    expectStatus(
        'Retrieve personal rating history',
        $history,
        200
    );

    check(
        'User A has one rating',
        count(getRecords($history)) === 1
    );

    $count = request(
        'GET',
        '/ratings/me/count',
        $cookieA
    );

    expectStatus(
        'Retrieve personal rating count',
        $count,
        200
    );

    check(
        'Personal rating count equals one',

        ($count['json']['data']['total_ratings']
            ?? null) === 1
    );

    $myRating = request(
        'GET',
        "/recipes/{$recipeId}/ratings/me",
        $cookieA
    );

    expectStatus(
        'Retrieve own recipe rating',
        $myRating,
        200
    );

    check(
        'Own recipe rating equals five',

        (int) (
            $myRating['json']['data']['rating']['rating']
            ?? 0
        ) === 5
    );

    $status = request(
        'GET',
        "/recipes/{$recipeId}/ratings/status",
        $cookieA
    );

    expectStatus(
        'Retrieve personal rating status',
        $status,
        200
    );

    check(
        'Recipe marked as rated',

        ($status['json']['data']['has_rated']
            ?? null) === true
    );

    /*
    |--------------------------------------------------------------------------
    | 10. Recipe rankings
    |--------------------------------------------------------------------------
    */

    echo "\nRECIPE RANKINGS\n";

    $highest = request(
        'GET',
        '/recipes/highest-rated?limit=100&minimum_ratings=3',
        $guestCookie
    );

    expectStatus(
        'Retrieve highest-rated recipes',
        $highest,
        200
    );

    check(
        'Temporary recipe appears in highest-rated list',

        containsRecipe(
            getRecords($highest),
            $recipeId
        )
    );

    $popular = request(
        'GET',
        '/recipes/most-rated?limit=100&minimum_ratings=1',
        $guestCookie
    );

    expectStatus(
        'Retrieve most-rated recipes',
        $popular,
        200
    );

    check(
        'Temporary recipe appears in most-rated list',

        containsRecipe(
            getRecords($popular),
            $recipeId
        )
    );

    $unrated = request(
        'GET',
        '/recipes/unrated?limit=100',
        $guestCookie
    );

    expectStatus(
        'Retrieve unrated recipes',
        $unrated,
        200
    );

    check(
        'Rated recipe excluded from unrated list',

        !containsRecipe(
            getRecords($unrated),
            $recipeId
        )
    );

    /*
    |--------------------------------------------------------------------------
    | 11. Update rating
    |--------------------------------------------------------------------------
    */

    echo "\nRATING UPDATE\n";

    $ratingIdA = $ratingIds[$userA['id']];

    $malayalamReview = 'വളരെ നല്ല പാചകക്കുറിപ്പ്';

    expectStatus(
        'Update rating and Malayalam review',
        request(
            'PATCH',
            "/ratings/{$ratingIdA}",
            $cookieA,
            [
                'rating' => 2,
                'review' => $malayalamReview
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
        'Rating updated to two stars',

        (int) ($updated['rating'] ?? 0) === 2
    );

    check(
        'Malayalam review preserved',

        ($updated['review'] ?? null)
            === $malayalamReview
    );

    check(
        'Rating identifier unchanged',

        (int) ($updated['id'] ?? 0)
            === $ratingIdA
    );

    check(
        'Updated average equals three',

        getStatistics(
            $pdo,
            $recipeId
        )['average_rating'] === 3.0
    );

    verifyStatistics(
        $pdo,
        $recipeId,
        $guestCookie
    );

    /*
    |--------------------------------------------------------------------------
    | 12. Administrator analytics
    |--------------------------------------------------------------------------
    */

    echo "\nADMINISTRATOR ANALYTICS\n";

    expectStatus(
        'Administrator retrieves global analytics',
        request(
            'GET',
            '/admin/ratings/statistics',
            $adminCookie
        ),
        200
    );

    expectStatus(
        'Regular user denied global analytics',
        request(
            'GET',
            '/admin/ratings/statistics',
            $cookieA
        ),
        403
    );

    /*
    |--------------------------------------------------------------------------
    | 13. Delete first rating
    |--------------------------------------------------------------------------
    */

    echo "\nRATING DELETION\n";

    expectStatus(
        'Delete user A rating',
        request(
            'DELETE',
            "/ratings/{$ratingIdA}",
            $cookieA,
            null,
            $tokenA
        ),
        200
    );

    check(
        'User A rating removed',

        getRating(
            $pdo,
            $userA['id'],
            $recipeId
        ) === null
    );

    $stats = getStatistics(
        $pdo,
        $recipeId
    );

    check(
        'Two ratings remain',
        $stats['total_ratings'] === 2
    );

    check(
        'Average recalculated to 3.5',
        $stats['average_rating'] === 3.5
    );

    verifyStatistics(
        $pdo,
        $recipeId,
        $guestCookie
    );

    $status = request(
        'GET',
        "/recipes/{$recipeId}/ratings/status",
        $cookieA
    );

    expectStatus(
        'Retrieve status after deletion',
        $status,
        200
    );

    check(
        'Recipe no longer rated by user A',

        ($status['json']['data']['has_rated']
            ?? null) === false
    );

    /*
    |--------------------------------------------------------------------------
    | 14. Verify ranking eligibility changes
    |--------------------------------------------------------------------------
    */

    $highest = request(
        'GET',
        '/recipes/highest-rated?limit=100&minimum_ratings=3',
        $guestCookie
    );

    expectStatus(
        'Retrieve updated highest-rated list',
        $highest,
        200
    );

    check(
        'Recipe excluded below minimum rating count',

        !containsRecipe(
            getRecords($highest),
            $recipeId
        )
    );

    /*
    |--------------------------------------------------------------------------
    | 15. Delete remaining ratings
    |--------------------------------------------------------------------------
    */

    foreach (
        [
            [$userB, $cookieB, $tokenB],
            [$userC, $cookieC, $tokenC]
        ]
        as $fixture
    ) {

        [$user, $cookie, $token] = $fixture;

        $id = $ratingIds[$user['id']];

        expectStatus(
            "Delete rating {$id}",
            request(
                'DELETE',
                "/ratings/{$id}",
                $cookie,
                null,
                $token
            ),
            200
        );
    }

    $stats = getStatistics(
        $pdo,
        $recipeId
    );

    check(
        'Recipe has zero ratings',
        $stats['total_ratings'] === 0
    );

    check(
        'Recipe average is null',
        $stats['average_rating'] === null
    );

    verifyStatistics(
        $pdo,
        $recipeId,
        $guestCookie
    );

    $unrated = request(
        'GET',
        '/recipes/unrated?limit=100',
        $guestCookie
    );

    expectStatus(
        'Retrieve updated unrated recipes',
        $unrated,
        200
    );

    check(
        'Recipe appears in unrated discovery',

        containsRecipe(
            getRecords($unrated),
            $recipeId
        )
    );

    /*
    |--------------------------------------------------------------------------
    | 16. Re-rating after deletion
    |--------------------------------------------------------------------------
    */

    echo "\nRE-RATING\n";

    expectStatus(
        'User can rate recipe again',
        request(
            'POST',
            '/ratings',
            $cookieA,
            [
                'recipe_id' => $recipeId,
                'rating' => 5
            ],
            $tokenA
        ),
        201
    );

    $newRating = getRating(
        $pdo,
        $userA['id'],
        $recipeId
    );

    if ($newRating === null) {
        throw new RuntimeException(
            'New rating was not created.'
        );
    }

    check(
        'New rating has a new identifier',

        (int) $newRating['id'] !== $ratingIdA
    );

    verifyStatistics(
        $pdo,
        $recipeId,
        $guestCookie
    );

    /*
    |--------------------------------------------------------------------------
    | 17. Logout all authenticated sessions
    |--------------------------------------------------------------------------
    */

    echo "\nLOGOUT\n";

    foreach (
        [
            [$cookieA, $tokenA],
            [$cookieB, $tokenB],
            [$cookieC, $tokenC],
            [$adminCookie, $adminToken]
        ]
        as $session
    ) {

        [$cookie, $token] = $session;

        expectStatus(
            'Logout authenticated session',
            request(
                'POST',
                '/auth/logout',
                $cookie,
                [],
                $token
            ),
            200
        );

        expectStatus(
            'Personal history blocked after logout',
            request(
                'GET',
                '/ratings/me',
                $cookie
            ),
            401
        );
    }

    expectStatus(
        'Public reviews remain available after logout',
        request(
            'GET',
            "/recipes/{$recipeId}/reviews",
            $cookieA
        ),
        200
    );

} catch (Throwable $exception) {

    check(
        'Integration execution completed',
        false
    );

    echo get_class($exception) . PHP_EOL;
    echo $exception->getMessage() . PHP_EOL;

} finally {

    /*
    |--------------------------------------------------------------------------
    | 18. Cleanup
    |--------------------------------------------------------------------------
    */

    echo "\nTEST DATA CLEANUP\n";

    if ($pdo instanceof PDO) {

        foreach ($testEmails as $email) {

            try {

                $statement = $pdo->prepare("
                    DELETE FROM users
                    WHERE email = ?
                ");

                $statement->execute([$email]);

                $verify = $pdo->prepare("
                    SELECT COUNT(*)
                    FROM users
                    WHERE email = ?
                ");

                $verify->execute([$email]);

                check(
                    'Temporary account removed',

                    (int) $verify->fetchColumn() === 0
                );

            } catch (Throwable $exception) {

                check(
                    'Temporary account cleanup',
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
                    "Temporary recipe {$id} cleanup",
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
echo "RATING API INTEGRATION TEST RESULTS\n";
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
