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
$cookieFile = null;
$userId = null;

$token = bin2hex(random_bytes(12));

$email = "submission.integration.{$token}@example.com";

$password = 'Tasteora!' . bin2hex(random_bytes(20));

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

function check(string $label, bool $condition): void
{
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
| Database table counts
|--------------------------------------------------------------------------
*/

function getTableCounts(PDO $pdo, array $tables): array
{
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

    $headers = [
        'Accept: application/json'
    ];

    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
    }

    if ($csrf !== null) {
        $headers[] = 'X-CSRF-Token: ' . $csrf;
    }

    $curl = curl_init(API_BASE . $path);

    if ($curl === false) {
        throw new RuntimeException(
            'Unable to initialise cURL.'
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

    try {

        $response = curl_exec($curl);

        if ($response === false) {
            throw new RuntimeException(
                'HTTP request failed: ' . curl_error($curl)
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
                'Invalid JSON response.'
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
| Verify HTTP response
|--------------------------------------------------------------------------
*/

function expectStatus(
    string $label,
    array $response,
    int $expected
): void {

    $validStatus = $response['status'] === $expected;

    check(
        "{$label}: HTTP {$expected}",
        $validStatus
    );

    check(
        "{$label}: correct success flag",

        ($response['json']['success'] ?? null)
            === ($expected < 400)
    );

    if (!$validStatus) {

        throw new RuntimeException(
            "{$label}: expected HTTP {$expected}, received "
            . $response['status']
        );
    }

    if (
        ($response['json']['success'] ?? null)
        !== ($expected < 400)
    ) {

        throw new RuntimeException(
            "{$label}: unexpected success flag."
        );
    }
}


/*
|--------------------------------------------------------------------------
| Obtain CSRF token
|--------------------------------------------------------------------------
*/

function getCsrfToken(string $cookieFile): string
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

    $csrf = $response['json']['data']['csrf_token']
        ?? null;

    if (
        !is_string($csrf) ||
        !preg_match('/^[a-f0-9]{64}$/D', $csrf)
    ) {

        throw new RuntimeException(
            'Invalid CSRF token.'
        );
    }

    return $csrf;
}


/*
|--------------------------------------------------------------------------
| Retrieve submission from database
|--------------------------------------------------------------------------
*/

function getSubmission(PDO $pdo, int $id): ?array
{
    $statement = $pdo->prepare(
        'SELECT *
         FROM recipe_submissions
         WHERE id = :id'
    );

    $statement->execute([
        'id' => $id
    ]);

    $record = $statement->fetch(PDO::FETCH_ASSOC);

    return $record === false ? null : $record;
}


/*
|--------------------------------------------------------------------------
| Start integration tests
|--------------------------------------------------------------------------
*/

echo "========================================\n";
echo "TASTEORA AI\n";
echo "SUBMISSION HTTP INTEGRATION TESTS\n";
echo "========================================\n";

try {

    if (!extension_loaded('curl')) {

        throw new RuntimeException(
            'PHP cURL extension is unavailable.'
        );
    }

    $pdo = getDatabaseConnection();

    if (
        $pdo->query('SELECT DATABASE()')->fetchColumn()
        !== 'tasteora_ai'
    ) {

        throw new RuntimeException(
            'Unexpected database selected.'
        );
    }

    $baseline = getTableCounts($pdo, $tables);

    $cookieFile = tempnam(
        sys_get_temp_dir(),
        'tasteora_integration_'
    );

    if ($cookieFile === false) {

        throw new RuntimeException(
            'Unable to create temporary cookie file.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | 1. API health and guest protection
    |--------------------------------------------------------------------------
    */

    echo "\nAPI HEALTH TESTS\n";

    expectStatus(
        'API health',

        request(
            'GET',
            '/health',
            $cookieFile
        ),

        200
    );

    expectStatus(
        'Guest submission access blocked',

        request(
            'GET',
            '/submissions',
            $cookieFile
        ),

        401
    );


    /*
    |--------------------------------------------------------------------------
    | 2. Register temporary user
    |--------------------------------------------------------------------------
    */

    echo "\nUSER REGISTRATION TESTS\n";

    $csrf = getCsrfToken($cookieFile);

    $registration = request(
        'POST',
        '/auth/register',
        $cookieFile,
        [
            'name' => 'Tasteora Integration User',
            'email' => $email,
            'password' => $password,
            'confirm_password' => $password
        ],
        $csrf
    );

    expectStatus(
        'Register temporary user',
        $registration,
        201
    );

    $statement = $pdo->prepare(
        'SELECT id, role, password
         FROM users
         WHERE email = :email'
    );

    $statement->execute([
        'email' => $email
    ]);

    $user = $statement->fetch(PDO::FETCH_ASSOC);

    if ($user === false) {

        throw new RuntimeException(
            'Registered user not found.'
        );
    }

    $userId = (int) $user['id'];

    check(
        'User exists in database',
        $userId > 0
    );

    check(
        'Default role is user',
        $user['role'] === 'user'
    );

    check(
        'Password stored as secure hash',

        $user['password'] !== $password &&
        password_verify($password, $user['password'])
    );


    /*
    |--------------------------------------------------------------------------
    | 3. Authenticate user
    |--------------------------------------------------------------------------
    */

    echo "\nAUTHENTICATION TESTS\n";

    $csrf = getCsrfToken($cookieFile);

    expectStatus(
        'User login',

        request(
            'POST',
            '/auth/login',
            $cookieFile,
            [
                'email' => $email,
                'password' => $password
            ],
            $csrf
        ),

        200
    );

    $csrf = getCsrfToken($cookieFile);

    $me = request(
        'GET',
        '/auth/me',
        $cookieFile
    );

    expectStatus(
        'Retrieve authenticated user',
        $me,
        200
    );

    check(
        'Authenticated identity is correct',

        (int) ($me['json']['data']['user']['id'] ?? 0)
            === $userId
    );


    /*
    |--------------------------------------------------------------------------
    | 4. Verify initial submission list
    |--------------------------------------------------------------------------
    */

    $initial = request(
        'GET',
        '/submissions',
        $cookieFile
    );

    expectStatus(
        'Retrieve initial submission list',
        $initial,
        200
    );

    check(
        'New user has no submissions',

        ($initial['json']['data']['records'] ?? null)
            === []
    );


    /*
    |--------------------------------------------------------------------------
    | 5. Submit Kerala recipe
    |--------------------------------------------------------------------------
    */

    echo "\nRECIPE SUBMISSION TESTS\n";

    $title = "Temporary Kerala Avial {$token}";

    $payload = [
        'title' => $title,

        'description' =>
            'Traditional Kerala mixed vegetable dish.',

        'ingredients' => [
            [
                'name' => 'Coconut',
                'quantity' => '1',
                'unit' => 'cup'
            ],
            [
                'name' => 'Carrot',
                'quantity' => '2',
                'unit' => 'pieces'
            ],
            [
                'name' => 'Curry Leaves',
                'quantity' => '1',
                'unit' => 'sprig'
            ],
            [
                'name' => 'Yogurt',
                'quantity' => '1/2',
                'unit' => 'cup'
            ]
        ],

        'instructions' =>
            "1. Cut the vegetables.\n" .
            "2. Cook the vegetables until tender.\n" .
            "3. Add ground coconut and yogurt.\n" .
            "4. Finish with curry leaves.",

        'prep_time' => 20,
        'cooking_time' => 25,
        'servings' => 4,
        'difficulty' => 'Easy',
        'region' => 'Kerala',
        'category' => 'Side Dish',
        'dietary_type' => 'Vegetarian'
    ];

    $created = request(
        'POST',
        '/submissions',
        $cookieFile,
        $payload,
        $csrf
    );

    expectStatus(
        'Create recipe submission',
        $created,
        201
    );

    $submissionId = (int) (
        $created['json']['data']['submission_id'] ?? 0
    );

    if ($submissionId <= 0) {

        throw new RuntimeException(
            'Submission identifier missing.'
        );
    }

    $path = "/submissions/{$submissionId}";

    $record = getSubmission(
        $pdo,
        $submissionId
    );

    if ($record === null) {

        throw new RuntimeException(
            'Submission not found in database.'
        );
    }

    check(
        'Submission title saved',
        $record['title'] === $title
    );

    check(
        'Submission belongs to current user',
        (int) $record['user_id'] === $userId
    );

    check(
        'Initial status is Pending',
        $record['status'] === 'Pending'
    );

    check(
        'No reviewer assigned',
        $record['reviewed_by'] === null
    );

    check(
        'Recipe not yet published',
        $record['published_recipe_id'] === null
    );

    check(
        'Four ingredients stored',

        count(
            json_decode(
                $record['ingredients'],
                true,
                512,
                JSON_THROW_ON_ERROR
            )
        ) === 4
    );

    $current = getTableCounts($pdo, $tables);

    check(
        'Submission does not publish a recipe',
        $current['recipes'] === $baseline['recipes']
    );

    check(
        'Submission does not create ingredients',
        $current['ingredients'] === $baseline['ingredients']
    );

    check(
        'Submission does not create recipe links',

        $current['recipe_ingredients']
            === $baseline['recipe_ingredients']
    );


    /*
    |--------------------------------------------------------------------------
    | 6. Retrieve submission lists
    |--------------------------------------------------------------------------
    */

    echo "\nSUBMISSION RETRIEVAL TESTS\n";

    $list = request(
        'GET',
        '/submissions',
        $cookieFile
    );

    expectStatus(
        'Retrieve personal submissions',
        $list,
        200
    );

    $records = $list['json']['data']['records'] ?? [];

    check(
        'Personal list contains one submission',
        count($records) === 1
    );

    check(
        'Personal list contains correct submission',

        (int) ($records[0]['id'] ?? 0)
            === $submissionId
    );

    expectStatus(
        'Retrieve submission details',

        request(
            'GET',
            $path,
            $cookieFile
        ),

        200
    );

    $pending = request(
        'GET',
        '/submissions/pending',
        $cookieFile
    );

    expectStatus(
        'Retrieve pending submissions',
        $pending,
        200
    );

    check(
        'Pending list contains one submission',

        count(
            $pending['json']['data']['records'] ?? []
        ) === 1
    );

    foreach (['approved', 'rejected'] as $status) {

        $response = request(
            'GET',
            "/submissions/{$status}",
            $cookieFile
        );

        expectStatus(
            "Retrieve {$status} submissions",
            $response,
            200
        );

        check(
            "{$status} list is empty",

            ($response['json']['data']['records'] ?? null)
                === []
        );
    }

    expectStatus(
        'Retrieve filtered submissions',

        request(
            'GET',
            '/submissions?status=Pending&page=1&limit=10',
            $cookieFile
        ),

        200
    );


    /*
    |--------------------------------------------------------------------------
    | 7. Update pending submission
    |--------------------------------------------------------------------------
    */

    echo "\nSUBMISSION UPDATE TESTS\n";

    $updatedTitle =
        "Temporary Updated Kerala Avial {$token}";

    expectStatus(
        'Update pending submission',

        request(
            'PATCH',
            $path,
            $cookieFile,
            [
                'title' => $updatedTitle,
                'prep_time' => 15,
                'servings' => 6
            ],
            $csrf
        ),

        200
    );

    $updated = getSubmission(
        $pdo,
        $submissionId
    );

    if ($updated === null) {

        throw new RuntimeException(
            'Updated submission missing.'
        );
    }

    check(
        'Updated title saved',
        $updated['title'] === $updatedTitle
    );

    check(
        'Updated preparation time saved',
        (int) $updated['prep_time'] === 15
    );

    check(
        'Updated servings saved',
        (int) $updated['servings'] === 6
    );

    check(
        'Original ingredients preserved',
        $updated['ingredients'] === $record['ingredients']
    );

    check(
        'Original instructions preserved',
        $updated['instructions'] === $record['instructions']
    );

    check(
        'Original cooking time preserved',

        (int) $updated['cooking_time']
            === (int) $record['cooking_time']
    );

    check(
        'Submission remains Pending',
        $updated['status'] === 'Pending'
    );

    check(
        'Ownership remains unchanged',
        (int) $updated['user_id'] === $userId
    );


    /*
    |--------------------------------------------------------------------------
    | 8. Feedback and available actions
    |--------------------------------------------------------------------------
    */

    echo "\nSUBMISSION FEEDBACK TESTS\n";

    expectStatus(
        'Retrieve submission feedback',

        request(
            'GET',
            $path . '/feedback',
            $cookieFile
        ),

        200
    );

    expectStatus(
        'Retrieve available submission actions',

        request(
            'GET',
            $path . '/actions',
            $cookieFile
        ),

        200
    );


    /*
    |--------------------------------------------------------------------------
    | 9. Contributor statistics and dashboard
    |--------------------------------------------------------------------------
    */

    echo "\nCONTRIBUTOR DASHBOARD TESTS\n";

    expectStatus(
        'Retrieve contributor statistics',

        request(
            'GET',
            '/submissions/statistics',
            $cookieFile
        ),

        200
    );

    expectStatus(
        'Retrieve contributor dashboard',

        request(
            'GET',
            '/submissions/dashboard',
            $cookieFile
        ),

        200
    );

    expectStatus(
        'Retrieve dashboard with recent limit',

        request(
            'GET',
            '/submissions/dashboard?recent_limit=3',
            $cookieFile
        ),

        200
    );


    /*
    |--------------------------------------------------------------------------
    | 10. Invalid update protection
    |--------------------------------------------------------------------------
    */

    echo "\nVALIDATION REGRESSION TESTS\n";

    $before = getSubmission(
        $pdo,
        $submissionId
    );

    expectStatus(
        'Reject invalid servings',

        request(
            'PATCH',
            $path,
            $cookieFile,
            ['servings' => 0],
            $csrf
        ),

        422
    );

    expectStatus(
        'Reject protected status field',

        request(
            'PATCH',
            $path,
            $cookieFile,
            ['status' => 'Approved'],
            $csrf
        ),

        422
    );

    check(
        'Invalid updates preserve database record',

        getSubmission($pdo, $submissionId) === $before
    );


    /*
    |--------------------------------------------------------------------------
    | 11. Withdraw pending submission
    |--------------------------------------------------------------------------
    */

    echo "\nSUBMISSION WITHDRAWAL TESTS\n";

    expectStatus(
        'Withdraw pending submission',

        request(
            'DELETE',
            $path,
            $cookieFile,
            null,
            $csrf
        ),

        200
    );

    check(
        'Withdrawn submission removed from database',

        getSubmission($pdo, $submissionId) === null
    );

    expectStatus(
        'Withdrawn submission no longer accessible',

        request(
            'GET',
            $path,
            $cookieFile
        ),

        404
    );

    $remaining = request(
        'GET',
        '/submissions',
        $cookieFile
    );

    expectStatus(
        'Retrieve submissions after withdrawal',
        $remaining,
        200
    );

    check(
        'Personal submission list is empty again',

        ($remaining['json']['data']['records'] ?? null)
            === []
    );

    expectStatus(
        'Dashboard remains accessible after withdrawal',

        request(
            'GET',
            '/submissions/dashboard',
            $cookieFile
        ),

        200
    );


    /*
    |--------------------------------------------------------------------------
    | 12. Logout
    |--------------------------------------------------------------------------
    */

    echo "\nLOGOUT TESTS\n";

    expectStatus(
        'User logout',

        request(
            'POST',
            '/auth/logout',
            $cookieFile,
            [],
            $csrf
        ),

        200
    );

    expectStatus(
        'Submission access blocked after logout',

        request(
            'GET',
            '/submissions',
            $cookieFile
        ),

        401
    );

    expectStatus(
        'Dashboard access blocked after logout',

        request(
            'GET',
            '/submissions/dashboard',
            $cookieFile
        ),

        401
    );

} catch (Throwable $exception) {

    check(
        'Integration workflow completed',
        false
    );

    echo 'Exception: '
        . get_class($exception)
        . PHP_EOL;

    echo 'Message: '
        . $exception->getMessage()
        . PHP_EOL;

} finally {

    /*
    |--------------------------------------------------------------------------
    | 13. Temporary data cleanup
    |--------------------------------------------------------------------------
    */

    echo "\nDATABASE CLEANUP\n";

    if ($pdo instanceof PDO && $baseline !== null) {

        try {

            $statement = $pdo->prepare(
                'DELETE FROM users
                 WHERE email = :email'
            );

            $statement->execute([
                'email' => $email
            ]);

            $statement = $pdo->prepare(
                'SELECT COUNT(*)
                 FROM users
                 WHERE email = :email'
            );

            $statement->execute([
                'email' => $email
            ]);

            check(
                'Temporary user removed',

                (int) $statement->fetchColumn() === 0
            );

            $final = getTableCounts(
                $pdo,
                $tables
            );

            foreach ($tables as $table) {

                check(
                    "{$table} restored to baseline",

                    $final[$table] === $baseline[$table]
                );

                echo "  Before: {$baseline[$table]}"
                    . " | After: {$final[$table]}"
                    . PHP_EOL;
            }

        } catch (Throwable $exception) {

            check(
                'Database cleanup completed',
                false
            );

            echo 'Cleanup error: '
                . get_class($exception)
                . PHP_EOL;
        }
    }

    if (
        is_string($cookieFile) &&
        is_file($cookieFile)
    ) {

        check(
            'Temporary cookie file removed',
            unlink($cookieFile)
        );
    }
}


/*
|--------------------------------------------------------------------------
| Final integration report
|--------------------------------------------------------------------------
*/

echo "\n========================================\n";
echo "SUBMISSION HTTP INTEGRATION RESULTS\n";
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
