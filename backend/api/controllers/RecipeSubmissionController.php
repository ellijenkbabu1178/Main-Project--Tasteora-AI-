<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/Request.php';
require_once __DIR__ . '/../core/Response.php';
require_once __DIR__ . '/../core/ErrorHandler.php';

require_once __DIR__ .
    '/../../middleware/AuthMiddleware.php';

require_once __DIR__ .
    '/../../validators/RecipeSubmissionValidator.php';

require_once __DIR__ .
    '/../../models/RecipeSubmission.php';

require_once __DIR__ .
    '/../../services/RecipeSubmissionService.php';

final class RecipeSubmissionController
{
    /*
    |--------------------------------------------------------------------------
    | Allowed submission fields
    |--------------------------------------------------------------------------
    */

    private const ALLOWED_FIELDS = [

        'title',
        'description',
        'ingredients',
        'instructions',
        'prep_time',
        'cooking_time',
        'servings',
        'difficulty',
        'region',
        'category',
        'dietary_type',
        'image'
    ];

    private const REQUIRED_FIELDS = [

        'title',
        'ingredients',
        'instructions'
    ];

    private const STATUSES = [

        'Pending',
        'Approved',
        'Rejected'
    ];

    private const SORT_OPTIONS = [

        'newest',
        'oldest'
    ];

    /*
    |--------------------------------------------------------------------------
    | Authentication and permissions
    |--------------------------------------------------------------------------
    */

    private static function requireUser(): array
    {
        $user = AuthMiddleware::requireLogin();

        AuthMiddleware::requirePermission(
            'submission.create'
        );

        return $user;
    }

    /*
    |--------------------------------------------------------------------------
    | Validate query parameters
    |--------------------------------------------------------------------------
    */

    private static function validateQuery(
        Request $request,
        array $allowedFields = []
    ): void {

        $query = $request->getQueryParameters();

        $unknownFields = array_diff(
            array_keys($query),
            $allowedFields
        );

        if ($unknownFields !== []) {

            $errors = [];

            foreach ($unknownFields as $field) {

                $errors[$field] =
                    'Unsupported query parameter.';
            }

            throw new ApiException(
                'Invalid query parameters.',
                422,
                $errors
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Validate request body
    |--------------------------------------------------------------------------
    */

    private static function validateBody(
        array $data,
        array $allowedFields,
        array $requiredFields = []
    ): void {

        $errors = [];

        foreach ($data as $field => $value) {

            if (
                !in_array(
                    $field,
                    $allowedFields,
                    true
                )
            ) {

                $errors[$field] =
                    'This field is not allowed.';
            }
        }

        foreach ($requiredFields as $field) {

            if (!array_key_exists($field, $data)) {

                $errors[$field] =
                    'This field is required.';
            }
        }

        if ($errors !== []) {

            throw new ApiException(
                'Submission validation failed.',
                422,
                $errors
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Validate submission identifier
    |--------------------------------------------------------------------------
    */

    private static function getSubmissionId(
        array $parameters
    ): int {

        $value = $parameters['id'] ?? null;

        $error =
            RecipeSubmissionValidator::validateSubmissionId(
                $value
            );

        if ($error !== null) {

            throw new ApiException(
                'Invalid submission identifier.',
                422,
                ['id' => $error]
            );
        }

        return (int) $value;
    }

    /*
    |--------------------------------------------------------------------------
    | Verify submission ownership
    |--------------------------------------------------------------------------
    */

    private static function requireOwnedSubmission(
        int $submissionId,
        int $userId
    ): array {

        $model = new RecipeSubmission();

        $submission = $model->getByIdAndUser(
            $submissionId,
            $userId
        );

        if ($submission === null) {

            throw new ApiException(
                'Submission not found.',
                404
            );
        }

        return $submission;
    }

    /*
    |--------------------------------------------------------------------------
    | Verify pending status
    |--------------------------------------------------------------------------
    */

    private static function requirePending(
        array $submission
    ): void {

        if (
            ($submission['status'] ?? null)
                !== 'Pending'
        ) {

            throw new ApiException(
                'Only pending submissions can be modified.',
                409
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Validate status filter
    |--------------------------------------------------------------------------
    */

    private static function getStatus(
        Request $request
    ): ?string {

        if (!$request->hasQuery('status')) {
            return null;
        }

        $status = $request->getQuery('status');

        if (
            !is_string($status) ||

            !in_array(
                $status,
                self::STATUSES,
                true
            )
        ) {

            throw new ApiException(
                'Invalid submission status.',
                422,
                [
                    'status' =>
                        'Status must be Pending, Approved or Rejected.'
                ]
            );
        }

        return $status;
    }

    /*
    |--------------------------------------------------------------------------
    | Validate sorting
    |--------------------------------------------------------------------------
    */

    private static function getSort(
        Request $request
    ): string {

        $sort = $request->getQuery(
            'sort',
            'newest'
        );

        if (
            !is_string($sort) ||

            !in_array(
                $sort,
                self::SORT_OPTIONS,
                true
            )
        ) {

            throw new ApiException(
                'Invalid sorting option.',
                422,
                [
                    'sort' =>
                        'Sort must be newest or oldest.'
                ]
            );
        }

        return $sort;
    }

    /*
    |--------------------------------------------------------------------------
    | Validate complete submission
    |--------------------------------------------------------------------------
    */

    private static function validateSubmission(
        array $data,
        int $userId
    ): void {

        $validationData = $data;

        $validationData['user_id'] = $userId;

        $errors =
            RecipeSubmissionValidator::validate(
                $validationData
            );

        if ($errors !== []) {

            throw new ApiException(
                'Submission validation failed.',
                422,
                $errors
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Validate partial submission update
    |--------------------------------------------------------------------------
    */

    private static function validateChanges(
        array $changes
    ): void {

        if ($changes === []) {

            throw new ApiException(
                'At least one submission field is required.',
                422
            );
        }

        self::validateBody(
            $changes,
            self::ALLOWED_FIELDS
        );

        $errors =
            RecipeSubmissionValidator::validateUpdate(
                $changes
            );

        if ($errors !== []) {

            throw new ApiException(
                'Submission update validation failed.',
                422,
                $errors
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 1. Create recipe submission
    |--------------------------------------------------------------------------
    |
    | POST /submissions
    |
    */

    public static function store(
        Request $request,
        array $parameters = []
    ): void {

        $user = self::requireUser();

        self::validateQuery($request);

        $data = $request->getJsonBody();

        self::validateBody(
            $data,
            self::ALLOWED_FIELDS,
            self::REQUIRED_FIELDS
        );

        self::validateSubmission(
            $data,
            (int) $user['id']
        );

        $service = new RecipeSubmissionService();

        $result = $service->submitRecipe($data);

        Response::created(
            $result,
            'Recipe submitted successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 2. Retrieve personal submissions
    |--------------------------------------------------------------------------
    |
    | GET /submissions
    |
    */

    public static function index(
        Request $request,
        array $parameters = []
    ): void {

        self::requireUser();

        self::validateQuery(
            $request,
            [
                'page',
                'limit',
                'status',
                'sort'
            ]
        );

        $pagination = $request->getPagination();

        $status = self::getStatus($request);

        $sort = self::getSort($request);

        $service = new RecipeSubmissionService();

        $result = $service->getMySubmissions(
            $pagination['page'],
            $pagination['limit'],
            $status,
            $sort
        );

        Response::success(
            $result,
            'Submissions retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 3. Retrieve individual submission
    |--------------------------------------------------------------------------
    |
    | GET /submissions/{id}
    |
    */

    public static function show(
        Request $request,
        array $parameters = []
    ): void {

        $user = self::requireUser();

        self::validateQuery($request);

        $submissionId = self::getSubmissionId(
            $parameters
        );

        self::requireOwnedSubmission(
            $submissionId,
            (int) $user['id']
        );

        $service = new RecipeSubmissionService();

        $result = $service->getMySubmission(
            $submissionId
        );

        Response::success(
            $result,
            'Submission retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 4. Retrieve pending submissions
    |--------------------------------------------------------------------------
    |
    | GET /submissions/pending
    |
    */

    public static function pending(
        Request $request,
        array $parameters = []
    ): void {

        self::requireUser();

        self::validateQuery(
            $request,
            ['page', 'limit']
        );

        $pagination = $request->getPagination();

        $service = new RecipeSubmissionService();

        $result =
            $service->getMyPendingSubmissions(
                $pagination['page'],
                $pagination['limit']
            );

        Response::success(
            $result,
            'Pending submissions retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 5. Retrieve approved submissions
    |--------------------------------------------------------------------------
    |
    | GET /submissions/approved
    |
    */

    public static function approved(
        Request $request,
        array $parameters = []
    ): void {

        self::requireUser();

        self::validateQuery(
            $request,
            ['page', 'limit']
        );

        $pagination = $request->getPagination();

        $service = new RecipeSubmissionService();

        $result =
            $service->getMyApprovedSubmissions(
                $pagination['page'],
                $pagination['limit']
            );

        Response::success(
            $result,
            'Approved submissions retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 6. Retrieve rejected submissions
    |--------------------------------------------------------------------------
    |
    | GET /submissions/rejected
    |
    */

    public static function rejected(
        Request $request,
        array $parameters = []
    ): void {

        self::requireUser();

        self::validateQuery(
            $request,
            ['page', 'limit']
        );

        $pagination = $request->getPagination();

        $service = new RecipeSubmissionService();

        $result =
            $service->getMyRejectedSubmissions(
                $pagination['page'],
                $pagination['limit']
            );

        Response::success(
            $result,
            'Rejected submissions retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 7. Update pending submission
    |--------------------------------------------------------------------------
    |
    | PATCH /submissions/{id}
    |
    */

    public static function update(
        Request $request,
        array $parameters = []
    ): void {

        $user = self::requireUser();

        self::validateQuery($request);

        $submissionId = self::getSubmissionId(
            $parameters
        );

        $submission =
            self::requireOwnedSubmission(
                $submissionId,
                (int) $user['id']
            );

        self::requirePending($submission);

        $changes = $request->getJsonBody();

        self::validateChanges($changes);

        $service = new RecipeSubmissionService();

        try {

            $result = $service->updateSubmission(
                $submissionId,
                $changes
            );

        } catch (RuntimeException $exception) {

            /*
             * Recheck ownership and status if the
             * submission changed during the request.
             */

            $current =
                self::requireOwnedSubmission(
                    $submissionId,
                    (int) $user['id']
                );

            self::requirePending($current);

            throw $exception;
        }

        Response::success(
            $result,
            'Submission updated successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 8. Withdraw pending submission
    |--------------------------------------------------------------------------
    |
    | DELETE /submissions/{id}
    |
    */

    public static function destroy(
        Request $request,
        array $parameters = []
    ): void {

        $user = self::requireUser();

        self::validateQuery($request);

        $data = $request->getJsonBody();

        self::validateBody(
            $data,
            []
        );

        $submissionId = self::getSubmissionId(
            $parameters
        );

        $submission =
            self::requireOwnedSubmission(
                $submissionId,
                (int) $user['id']
            );

        self::requirePending($submission);

        $service = new RecipeSubmissionService();

        try {

            $result = $service->withdrawSubmission(
                $submissionId
            );

        } catch (RuntimeException $exception) {

            $current =
                self::requireOwnedSubmission(
                    $submissionId,
                    (int) $user['id']
                );

            self::requirePending($current);

            throw $exception;
        }

        Response::success(
            $result,
            'Submission withdrawn successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 9. Retrieve moderation feedback
    |--------------------------------------------------------------------------
    |
    | GET /submissions/{id}/feedback
    |
    */

    public static function feedback(
        Request $request,
        array $parameters = []
    ): void {

        $user = self::requireUser();

        self::validateQuery($request);

        $submissionId = self::getSubmissionId(
            $parameters
        );

        self::requireOwnedSubmission(
            $submissionId,
            (int) $user['id']
        );

        $service = new RecipeSubmissionService();

        $result =
            $service->getMySubmissionFeedback(
                $submissionId
            );

        Response::success(
            $result,
            'Submission feedback retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 10. Retrieve available submission actions
    |--------------------------------------------------------------------------
    |
    | GET /submissions/{id}/actions
    |
    */

    public static function actions(
        Request $request,
        array $parameters = []
    ): void {

        $user = self::requireUser();

        self::validateQuery($request);

        $submissionId = self::getSubmissionId(
            $parameters
        );

        self::requireOwnedSubmission(
            $submissionId,
            (int) $user['id']
        );

        $service = new RecipeSubmissionService();

        $result =
            $service->getMySubmissionActions(
                $submissionId
            );

        Response::success(
            $result,
            'Available submission actions retrieved.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 11. Retrieve contributor statistics
    |--------------------------------------------------------------------------
    |
    | GET /submissions/statistics
    |
    */

    public static function statistics(
        Request $request,
        array $parameters = []
    ): void {

        self::requireUser();

        self::validateQuery($request);

        $service = new RecipeSubmissionService();

        $result = $service->getMyStatistics();

        Response::success(
            $result,
            'Contributor statistics retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 12. Retrieve contributor dashboard
    |--------------------------------------------------------------------------
    |
    | GET /submissions/dashboard
    |
    */

    public static function dashboard(
        Request $request,
        array $parameters = []
    ): void {

        self::requireUser();

        self::validateQuery(
            $request,
            ['recent_limit']
        );

        $recentLimit = $request->getQueryInteger(
            'recent_limit',
            5,
            1,
            20
        );

        $service = new RecipeSubmissionService();

        $result = $service->getMyDashboard(
            $recentLimit
        );

        Response::success(
            $result,
            'Contributor dashboard retrieved successfully.'
        );
    }
}
