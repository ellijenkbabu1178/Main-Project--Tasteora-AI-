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

$contributorEmail = null;
$contributorId = null;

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

function requireCheck(
    string $label,
    bool $condition
): void {

    check($label, $condition);

    if (!$condition) {
        throw new RuntimeException(
            'Required integration check failed: ' . $label
        );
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

function getSubmissionCounts(PDO $pdo): array
{
    $result = $pdo->query(
        "SELECT
            COUNT(*) AS total,
            COALESCE(SUM(status = 'Pending'), 0) AS pending,
            COALESCE(SUM(status = 'Approved'), 0) AS approved,
            COALESCE(SUM(status = 'Rejected'), 0) AS rejected
         FROM recipe_submissions"
    )->fetch(PDO::FETCH_ASSOC);

    return array_map('intval', $result);
}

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

function request(
    string $method,
    string $path,
    string $cookieFile,
    ?array $body = null,
    ?string $csrfToken = null
): array {

    global $baseUrl;

    $headers = [
        'Accept: application/json',
        'Origin: http://tasteora.local'
    ];

    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
    }

    if ($csrfToken !== null) {
        $headers[] = 'X-CSRF-Token: ' . $csrfToken;
    }

    $curl = curl_init($baseUrl . $path);

    if ($curl === false) {
        throw new RuntimeException(
            'Unable to initialise cURL.'
        );
    }

    $options = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => false
    ];

    if ($body !== null) {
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

    $contentType = curl_getinfo(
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

    return [
        'status' => $status,
        'content_type' => $contentType,
        'json' => json_decode($response, true)
    ];
}

function verifyResponse(
    string $label,
    array $response,
    int $expectedStatus
): array {

    if ($response['status'] !== $expectedStatus) {
        echo '  Expected HTTP: ' . $expectedStatus . PHP_EOL;
        echo '  Actual HTTP: ' . $response['status'] . PHP_EOL;
        echo '  API message: '
            . ($response['json']['message'] ?? 'Unavailable')
            . PHP_EOL;
    }

    requireCheck(
        "{$label}: HTTP {$expectedStatus}",
        $response['status'] === $expectedStatus
    );

    requireCheck(
        "{$label}: valid JSON response",
        is_array($response['json'])
        && str_contains(
            (string) $response['content_type'],
            'application/json'
        )
    );

    requireCheck(
        "{$label}: correct success flag",
        ($response['json']['success'] ?? null)
            === ($expectedStatus < 400)
    );

    return $response['json']['data'] ?? [];
}

function getCsrfToken(string $cookieFile): string
{
    $response = request(
        'GET',
        '/csrf-token',
        $cookieFile
    );

    $data = verifyResponse(
        'Retrieve CSRF token',
        $response,
        200
    );

    $token = $data['csrf_token']
        ?? $data['token']
        ?? null;

    requireCheck(
        'CSRF token has valid format',
        is_string($token)
        && preg_match('/^[a-f0-9]{64}$/D', $token) === 1
    );

    return $token;
}

function login(
    string $email,
    string $password,
    string $cookieFile,
    string $expectedRole
): string {

    $token = getCsrfToken($cookieFile);

    $data = verifyResponse(
        "{$expectedRole} login",
        request(
            'POST',
            '/auth/login',
            $cookieFile,
            [
                'email' => $email,
                'password' => $password
            ],
            $token
        ),
        200
    );

    requireCheck(
        "{$expectedRole} authenticated",
        ($data['authenticated'] ?? false) === true
    );

    requireCheck(
        "{$expectedRole} role verified",
        ($data['user']['role'] ?? null) === $expectedRole
    );

    return getCsrfToken($cookieFile);
}

function createAdmin(PDO $pdo): array
{
    global $temporaryUsers;

    $email = 'admin.integration.'
        . bin2hex(random_bytes(10))
        . '@example.com';

    $password = bin2hex(random_bytes(24));

    $statement = $pdo->prepare(
        "INSERT INTO users
            (name, email, password, role)
         VALUES
            (:name, :email, :password, 'admin')"
    );

    $statement->execute([
        'name' => 'Temporary Integration Administrator',
        'email' => $email,
        'password' => password_hash(
            $password,
            PASSWORD_BCRYPT
        )
    ]);

    $id = (int) $pdo->lastInsertId();

    $temporaryUsers[] = $id;

    return [
        'id' => $id,
        'email' => $email,
        'password' => $password
    ];
}

function submitRecipe(
    array $payload,
    string $cookieFile,
    string $token
): int {

    global $temporarySubmissions;

    $data = verifyResponse(
        'Create recipe submission',
        request(
            'POST',
            '/submissions',
            $cookieFile,
            $payload,
            $token
        ),
        201
    );

    $id = (int) ($data['submission_id'] ?? 0);

    requireCheck(
        'Submission identifier returned',
        $id > 0
    );

    $temporarySubmissions[] = $id;

    return $id;
}

function containsValue(
    array $data,
    string $field,
    mixed $expected
): bool {

    if (
        array_key_exists($field, $data)
        && $data[$field] === $expected
    ) {
        return true;
    }

    foreach ($data as $value) {
        if (
            is_array($value)
            && containsValue($value, $field, $expected)
        ) {
            return true;
        }
    }

    return false;
}

function findCounts(array $data): ?array
{
    $aliases = [
        'total' => ['total_submissions'],
        'pending' => ['pending', 'pending_submissions'],
        'approved' => ['approved', 'approved_submissions'],
        'rejected' => ['rejected', 'rejected_submissions']
    ];

    $result = [];

    foreach ($aliases as $field => $keys) {
        foreach ($keys as $key) {
            if (
                array_key_exists($key, $data)
                && is_numeric($data[$key])
            ) {
                $result[$field] = (int) $data[$key];
                break;
            }
        }
    }

    if (count($result) === 4) {
        return $result;
    }

    foreach ($data as $value) {
        if (is_array($value)) {
            $found = findCounts($value);

            if ($found !== null) {
                return $found;
            }
        }
    }

    return null;
}

echo str_repeat('=', 65) . PHP_EOL;
echo "TASTEORA AI\n";
echo "ADMINISTRATOR HTTP INTEGRATION TESTS\n";
echo str_repeat('=', 65) . PHP_EOL;

try {

    if (!extension_loaded('curl')) {
        throw new RuntimeException(
            'PHP cURL extension is required.'
        );
    }

    $pdo = getDatabaseConnection();

    $baseline = getTableCounts($pdo);

    $initialCounts = getSubmissionCounts($pdo);

    $guestCookie = createCookieFile();
    $userCookie = createCookieFile();
    $adminCookie = createCookieFile();

    /*
    |--------------------------------------------------------------------------
    | API preflight
    |--------------------------------------------------------------------------
    */

    verifyResponse(
        'API health',
        request('GET', '/health', $guestCookie),
        200
    );

    verifyResponse(
        'Guest administrator access denied',
        request('GET', '/admin/dashboard', $guestCookie),
        401
    );

    /*
    |--------------------------------------------------------------------------
    | Contributor registration
    |--------------------------------------------------------------------------
    */

    echo "\nCONTRIBUTOR REGISTRATION\n";

    $contributorEmail = 'contributor.integration.'
        . bin2hex(random_bytes(10))
        . '@example.com';

    $password = bin2hex(random_bytes(24));

    $registrationToken = getCsrfToken($userCookie);

    $registration = verifyResponse(
        'Register contributor',
        request(
            'POST',
            '/auth/register',
            $userCookie,
            [
                'name' => 'Temporary Integration Contributor',
                'email' => $contributorEmail,
                'password' => $password,
                'confirm_password' => $password
            ],
            $registrationToken
        ),
        201
    );

    $contributorId = (int) (
        $registration['user']['id'] ?? 0
    );

    requireCheck(
        'Contributor account created',
        $contributorId > 0
    );

    $temporaryUsers[] = $contributorId;

    $userToken = login(
        $contributorEmail,
        $password,
        $userCookie,
        'user'
    );

    /*
    |--------------------------------------------------------------------------
    | Administrator authentication
    |--------------------------------------------------------------------------
    */

    echo "\nADMINISTRATOR AUTHENTICATION\n";

    $admin = createAdmin($pdo);

    $adminToken = login(
        $admin['email'],
        $admin['password'],
        $adminCookie,
        'admin'
    );

    /*
    |--------------------------------------------------------------------------
    | Existing ingredient fixtures
    |--------------------------------------------------------------------------
    */

    $existingIngredients = $pdo->query(
        'SELECT id, name
         FROM ingredients
         ORDER BY id ASC
         LIMIT 2'
    )->fetchAll(PDO::FETCH_ASSOC);

    requireCheck(
        'Two existing ingredients available',
        count($existingIngredients) === 2
    );

    $suffix = bin2hex(random_bytes(10));

    $payload = [
        'title' => 'Integration Approval ' . $suffix,
        'description' => 'Temporary integration recipe.',
        'ingredients' => [
            [
                'name' => $existingIngredients[0]['name'],
                'quantity' => '2',
                'unit' => 'cups'
            ],
            [
                'name' => $existingIngredients[1]['name'],
                'quantity' => '1',
                'unit' => 'cup'
            ]
        ],
        'instructions' => 'Combine ingredients and cook.',
        'prep_time' => 15,
        'cooking_time' => 25,
        'servings' => 4,
        'difficulty' => 'Easy',
        'region' => 'Kerala',
        'category' => 'Main Course',
        'dietary_type' => 'Vegan',
        'image' => null
    ];

    /*
    |--------------------------------------------------------------------------
    | Create two submissions
    |--------------------------------------------------------------------------
    */

    echo "\nRECIPE SUBMISSION WORKFLOW\n";

    $approvalTitle = $payload['title'];

    $approvalId = submitRecipe(
        $payload,
        $userCookie,
        $userToken
    );

    $payload['title'] = 'Integration Rejection ' . $suffix;

    $rejectionTitle = $payload['title'];

    $rejectionId = submitRecipe(
        $payload,
        $userCookie,
        $userToken
    );

    $model = new RecipeSubmission();

    foreach ([$approvalId, $rejectionId] as $id) {

        $record = $model->getById($id);

        requireCheck(
            "Submission {$id} is Pending",
            ($record['status'] ?? null) === 'Pending'
        );

        check(
            "Submission {$id} belongs to contributor",
            (int) ($record['user_id'] ?? 0)
                === $contributorId
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Administrator moderation queue
    |--------------------------------------------------------------------------
    */

    echo "\nMODERATION QUEUE\n";

    $queueIds = [];

    $page = 1;

    do {

        $queue = verifyResponse(
            "Moderation queue page {$page}",
            request(
                'GET',
                "/admin/submissions/pending?page={$page}&limit=100",
                $adminCookie
            ),
            200
        );

        $records = $queue['records'] ?? [];

        requireCheck(
            'Queue records available',
            is_array($records)
        );

        $queueIds = array_merge(
            $queueIds,
            array_map(
                'intval',
                array_column($records, 'id')
            )
        );

        $totalPages = (int) (
            $queue['pagination']['total_pages'] ?? 1
        );

        $page++;

    } while ($page <= $totalPages);

    requireCheck(
        'Approval fixture appears in moderation queue',
        in_array($approvalId, $queueIds, true)
    );

    requireCheck(
        'Rejection fixture appears in moderation queue',
        in_array($rejectionId, $queueIds, true)
    );

    /*
    |--------------------------------------------------------------------------
    | Submission inspection
    |--------------------------------------------------------------------------
    */

    echo "\nSUBMISSION INSPECTION\n";

    $details = verifyResponse(
        'Administrator submission inspection',
        request(
            'GET',
            "/admin/submissions/{$approvalId}",
            $adminCookie
        ),
        200
    );

    check(
        'Correct submission title returned',
        containsValue($details, 'title', $approvalTitle)
    );

    verifyResponse(
        'Administrator moderation options',
        request(
            'GET',
            "/admin/submissions/{$approvalId}/options",
            $adminCookie
        ),
        200
    );

    /*
    |--------------------------------------------------------------------------
    | Read-only approval preview
    |--------------------------------------------------------------------------
    */

    echo "\nAPPROVAL PREVIEW\n";

    $beforePreview = getTableCounts($pdo);

    $preview = verifyResponse(
        'Approval preview',
        request(
            'GET',
            "/admin/submissions/{$approvalId}/approval-preview",
            $adminCookie
        ),
        200
    );

    requireCheck(
        'Preview validation passed',
        ($preview['validation_passed'] ?? null) === true
    );

    check(
        'Preview has not published recipe',
        ($preview['published'] ?? null) === false
    );

    check(
        'Preview does not change database row counts',
        getTableCounts($pdo) === $beforePreview
    );

    check(
        'Submission remains Pending after preview',
        $model->getById($approvalId)['status'] === 'Pending'
    );

    /*
    |--------------------------------------------------------------------------
    | Approve and publish recipe
    |--------------------------------------------------------------------------
    */

    echo "\nRECIPE APPROVAL AND PUBLISHING\n";

    $approvalBody = [
        'allow_new_ingredients' => false,
        'allow_duplicate_title' => false
    ];

    $published = verifyResponse(
        'Publish approved recipe',
        request(
            'POST',
            "/admin/submissions/{$approvalId}/approve",
            $adminCookie,
            $approvalBody,
            $adminToken
        ),
        200
    );

    requireCheck(
        'Publishing operation successful',
        ($published['published'] ?? null) === true
    );

    $recipeId = (int) ($published['recipe_id'] ?? 0);

    requireCheck(
        'Published recipe ID returned',
        $recipeId > 0
    );

    $approvedRecord = $model->getById($approvalId);

    requireCheck(
        'Submission status changed to Approved',
        ($approvedRecord['status'] ?? null) === 'Approved'
    );

    check(
        'Correct administrator recorded as reviewer',
        (int) ($approvedRecord['reviewed_by'] ?? 0)
            === $admin['id']
    );

    check(
        'Published recipe relationship recorded',
        (int) ($approvedRecord['published_recipe_id'] ?? 0)
            === $recipeId
    );

    check(
        'Approval timestamp recorded',
        !empty($approvedRecord['reviewed_at'])
    );

    $statement = $pdo->prepare(
        'SELECT *
         FROM recipes
         WHERE id = :id'
    );

    $statement->execute(['id' => $recipeId]);

    $recipe = $statement->fetch(PDO::FETCH_ASSOC);

    requireCheck(
        'Published recipe exists in MySQL',
        is_array($recipe)
    );

    check(
        'Published recipe title preserved',
        $recipe['title'] === $approvalTitle
    );

    check(
        'Original contributor receives recipe attribution',
        (int) $recipe['created_by'] === $contributorId
    );

    check(
        'Recipe preparation time preserved',
        (int) $recipe['prep_time'] === 15
    );

    check(
        'Recipe cooking time preserved',
        (int) $recipe['cooking_time'] === 25
    );

    check(
        'Recipe servings preserved',
        (int) $recipe['servings'] === 4
    );

    $statement = $pdo->prepare(
        'SELECT ingredient_id
         FROM recipe_ingredients
         WHERE recipe_id = :id
         ORDER BY ingredient_id'
    );

    $statement->execute(['id' => $recipeId]);

    $linkedIds = array_map(
        'intval',
        $statement->fetchAll(PDO::FETCH_COLUMN)
    );

    $expectedIds = array_map(
        'intval',
        array_column($existingIngredients, 'id')
    );

    sort($expectedIds);

    check(
        'Correct ingredient relationships created',
        $linkedIds === $expectedIds
    );

    /*
    |--------------------------------------------------------------------------
    | Public recipe availability
    |--------------------------------------------------------------------------
    */

    echo "\nPUBLIC RECIPE AVAILABILITY\n";

    $publicRecipe = verifyResponse(
        'Guest can access published recipe',
        request(
            'GET',
            "/recipes/{$recipeId}",
            $guestCookie
        ),
        200
    );

    check(
        'Published title available through public API',
        containsValue(
            $publicRecipe,
            'title',
            $approvalTitle
        )
    );

    verifyResponse(
        'Guest can access published recipe ingredients',
        request(
            'GET',
            "/recipes/{$recipeId}/ingredients",
            $guestCookie
        ),
        200
    );

    /*
    |--------------------------------------------------------------------------
    | Reject second submission
    |--------------------------------------------------------------------------
    */

    echo "\nRECIPE REJECTION\n";

    $reason = 'Please provide more detailed cooking instructions.';

    $rejected = verifyResponse(
        'Reject second recipe',
        request(
            'POST',
            "/admin/submissions/{$rejectionId}/reject",
            $adminCookie,
            ['rejection_reason' => $reason],
            $adminToken
        ),
        200
    );

    check(
        'Rejection response has correct status',
        ($rejected['status'] ?? null) === 'Rejected'
    );

    $rejectedRecord = $model->getById($rejectionId);

    requireCheck(
        'Submission status changed to Rejected',
        ($rejectedRecord['status'] ?? null) === 'Rejected'
    );

    check(
        'Rejection reason stored correctly',
        ($rejectedRecord['rejection_reason'] ?? null)
            === $reason
    );

    check(
        'Rejection reviewer recorded correctly',
        (int) ($rejectedRecord['reviewed_by'] ?? 0)
            === $admin['id']
    );

    check(
        'Rejected submission has no published recipe',
        $rejectedRecord['published_recipe_id'] === null
    );

    $statement = $pdo->prepare(
        'SELECT COUNT(*)
         FROM recipes
         WHERE title = :title'
    );

    $statement->execute([
        'title' => $rejectionTitle
    ]);

    check(
        'Rejected recipe was not published',
        (int) $statement->fetchColumn() === 0
    );

    /*
    |--------------------------------------------------------------------------
    | Contributor feedback
    |--------------------------------------------------------------------------
    */

    echo "\nCONTRIBUTOR FEEDBACK\n";

    $approvedFeedback = verifyResponse(
        'Contributor approved recipe feedback',
        request(
            'GET',
            "/submissions/{$approvalId}/feedback",
            $userCookie
        ),
        200
    );

    check(
        'Contributor receives Approved status',
        containsValue(
            $approvedFeedback,
            'status',
            'Approved'
        )
    );

    $rejectedFeedback = verifyResponse(
        'Contributor rejected recipe feedback',
        request(
            'GET',
            "/submissions/{$rejectionId}/feedback",
            $userCookie
        ),
        200
    );

    check(
        'Contributor receives Rejected status',
        containsValue(
            $rejectedFeedback,
            'status',
            'Rejected'
        )
    );

    check(
        'Contributor receives rejection reason',
        containsValue(
            $rejectedFeedback,
            'rejection_reason',
            $reason
        )
    );

    verifyResponse(
        'Contributor dashboard',
        request(
            'GET',
            '/submissions/dashboard',
            $userCookie
        ),
        200
    );

    /*
    |--------------------------------------------------------------------------
    | Moderation workflow protection
    |--------------------------------------------------------------------------
    */

    echo "\nWORKFLOW STATE PROTECTION\n";

    foreach ([$approvalId, $rejectionId] as $id) {

        verifyResponse(
            "Repeated approval blocked for {$id}",
            request(
                'POST',
                "/admin/submissions/{$id}/approve",
                $adminCookie,
                $approvalBody,
                $adminToken
            ),
            409
        );

        verifyResponse(
            "Repeated rejection blocked for {$id}",
            request(
                'POST',
                "/admin/submissions/{$id}/reject",
                $adminCookie,
                ['rejection_reason' => $reason],
                $adminToken
            ),
            409
        );

        verifyResponse(
            "Contributor editing blocked for {$id}",
            request(
                'PATCH',
                "/submissions/{$id}",
                $userCookie,
                ['title' => 'Unauthorised modification'],
                $userToken
            ),
            409
        );

        verifyResponse(
            "Contributor withdrawal blocked for {$id}",
            request(
                'DELETE',
                "/submissions/{$id}",
                $userCookie,
                null,
                $userToken
            ),
            409
        );
    }

    check(
        'Approved record remains unchanged',
        $model->getById($approvalId) === $approvedRecord
    );

    check(
        'Rejected record remains unchanged',
        $model->getById($rejectionId) === $rejectedRecord
    );

    /*
    |--------------------------------------------------------------------------
    | Administrator dashboard and analytics
    |--------------------------------------------------------------------------
    */

    echo "\nADMINISTRATOR ANALYTICS INTEGRATION\n";

    $finalCounts = getSubmissionCounts($pdo);

    check(
        'Total submissions increased by two',
        $finalCounts['total'] === $initialCounts['total'] + 2
    );

    check(
        'Approved submissions increased by one',
        $finalCounts['approved']
            === $initialCounts['approved'] + 1
    );

    check(
        'Rejected submissions increased by one',
        $finalCounts['rejected']
            === $initialCounts['rejected'] + 1
    );

    check(
        'Pending count restored after moderation',
        $finalCounts['pending'] === $initialCounts['pending']
    );

    foreach ([
        '/admin/dashboard',
        '/admin/analytics'
    ] as $path) {

        $data = verifyResponse(
            "Administrator {$path}",
            request('GET', $path, $adminCookie),
            200
        );

        check(
            "{$path}: statistics match MySQL",
            findCounts($data) === $finalCounts
        );
    }

    verifyResponse(
        'Contributor statistics',
        request(
            'GET',
            "/admin/contributors/{$contributorId}/statistics",
            $adminCookie
        ),
        200
    );

    /*
    |--------------------------------------------------------------------------
    | Database consistency before cleanup
    |--------------------------------------------------------------------------
    */

    echo "\nDATABASE CONSISTENCY\n";

    $current = getTableCounts($pdo);

    $expected = $baseline;

    $expected['users'] += 2;
    $expected['recipes'] += 1;
    $expected['recipe_ingredients'] += 2;
    $expected['recipe_submissions'] += 2;

    foreach ($expected as $table => $count) {

        check(
            "{$table}: expected record count",
            $current[$table] === $count
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Logout
    |--------------------------------------------------------------------------
    */

    echo "\nSESSION TERMINATION\n";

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
        'Administrator access revoked',
        request(
            'GET',
            '/admin/dashboard',
            $adminCookie
        ),
        401
    );

    verifyResponse(
        'Contributor logout',
        request(
            'POST',
            '/auth/logout',
            $userCookie,
            [],
            $userToken
        ),
        200
    );

    verifyResponse(
        'Contributor access revoked',
        request(
            'GET',
            '/submissions',
            $userCookie
        ),
        401
    );

} catch (Throwable $exception) {

    $failed++;

    echo "\n[FAIL] Integration test interrupted\n";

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

        try {

            /*
             * Recover the temporary contributor ID even
             * if registration succeeded but its response
             * could not be processed.
             */

            if ($contributorEmail !== null) {

                $statement = $pdo->prepare(
                    'SELECT id
                     FROM users
                     WHERE email = :email'
                );

                $statement->execute([
                    'email' => $contributorEmail
                ]);

                $recoveredId = $statement->fetchColumn();

                if ($recoveredId !== false) {

                    $contributorId = (int) $recoveredId;

                    $temporaryUsers[] = $contributorId;
                }
            }

            $pdo->beginTransaction();

            if ($contributorId !== null) {

                $statement = $pdo->prepare(
                    'DELETE FROM recipe_submissions
                     WHERE user_id = :id'
                );

                $statement->execute([
                    'id' => $contributorId
                ]);

                echo 'Temporary submissions removed: '
                    . $statement->rowCount()
                    . PHP_EOL;

                $statement = $pdo->prepare(
                    'DELETE FROM recipes
                     WHERE created_by = :id'
                );

                $statement->execute([
                    'id' => $contributorId
                ]);

                echo 'Temporary published recipes removed: '
                    . $statement->rowCount()
                    . PHP_EOL;
            }

            foreach (
                array_unique($temporaryUsers) as $id
            ) {

                $statement = $pdo->prepare(
                    'DELETE FROM users
                     WHERE id = :id'
                );

                $statement->execute(['id' => $id]);

                echo "Temporary user {$id} removed\n";
            }

            $pdo->commit();

            check(
                'Temporary data cleanup committed',
                true
            );

        } catch (Throwable $exception) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            check(
                'Temporary data cleanup successful',
                false
            );

            echo 'Cleanup error: '
                . $exception->getMessage()
                . PHP_EOL;
        }

        if ($baseline !== null) {

            try {

                $restored = getTableCounts($pdo);

                foreach ($baseline as $table => $count) {

                    check(
                        "{$table} restored to baseline",
                        $restored[$table] === $count
                    );

                    echo "  Before: {$count}";

                    echo " | After: {$restored[$table]}\n";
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

echo "ADMINISTRATOR HTTP INTEGRATION RESULTS\n";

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
