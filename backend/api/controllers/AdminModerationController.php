<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/Request.php';
require_once __DIR__ . '/../core/Response.php';
require_once __DIR__ . '/../core/ErrorHandler.php';

require_once __DIR__ . '/../../middleware/AuthMiddleware.php';

require_once __DIR__ . '/../../models/RecipeSubmission.php';

require_once __DIR__ . '/../../validators/RecipeSubmissionValidator.php';

require_once __DIR__ . '/../../services/RecipeModerationService.php';
require_once __DIR__ . '/../../services/RecipeApprovalService.php';
require_once __DIR__ . '/../../services/RecipePublishingService.php';
require_once __DIR__ . '/../../services/RecipeRejectionService.php';

final class AdminModerationController
{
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
    | Administrator authorisation
    |--------------------------------------------------------------------------
    */

    private static function requireAdmin(
        string $permission = 'admin.dashboard'
    ): array {

        $admin = AuthMiddleware::requireAdmin();

        AuthMiddleware::requirePermission($permission);

        return $admin;
    }

    /*
    |--------------------------------------------------------------------------
    | Query validation
    |--------------------------------------------------------------------------
    */

    private static function validateQuery(
        Request $request,
        array $allowed = []
    ): void {

        $unknown = array_diff(
            array_keys($request->getQueryParameters()),
            $allowed
        );

        if ($unknown !== []) {

            throw new ApiException(
                'Unsupported query parameters.',
                422,
                [
                    'query' => array_values($unknown)
                ]
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Request body validation
    |--------------------------------------------------------------------------
    */

    private static function validateBody(
        array $data,
        array $allowed,
        array $required = []
    ): void {

        $errors = [];

        foreach ($data as $field => $value) {

            if (!in_array($field, $allowed, true)) {

                $errors[$field] =
                    'This field is not allowed.';
            }
        }

        foreach ($required as $field) {

            if (!array_key_exists($field, $data)) {

                $errors[$field] =
                    'This field is required.';
            }
        }

        if ($errors !== []) {

            throw new ApiException(
                'Request validation failed.',
                422,
                $errors
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Submission identifier
    |--------------------------------------------------------------------------
    */

    private static function getSubmissionId(
        array $parameters
    ): int {

        return Request::validateInteger(
            $parameters['id'] ?? null,
            1,
            2147483647
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Contributor identifier
    |--------------------------------------------------------------------------
    */

    private static function getContributorId(
        array $parameters
    ): int {

        return Request::validateInteger(
            $parameters['id'] ?? null,
            1,
            2147483647
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Submission existence
    |--------------------------------------------------------------------------
    */

    private static function requireSubmission(
        int $submissionId
    ): array {

        $model = new RecipeSubmission();

        $submission = $model->getById($submissionId);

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
    | Pending status requirement
    |--------------------------------------------------------------------------
    */

    private static function requirePending(
        array $submission
    ): void {

        if (($submission['status'] ?? null) !== 'Pending') {

            throw new ApiException(
                'Only pending submissions can be moderated.',
                409
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Contributor existence
    |--------------------------------------------------------------------------
    */

    private static function requireContributor(
        int $contributorId
    ): void {

        require_once __DIR__ . '/../../models/User.php';

        $user = new User();

        if ($user->getById($contributorId) === null) {

            throw new ApiException(
                'Contributor not found.',
                404
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Status filtering
    |--------------------------------------------------------------------------
    */

    private static function getStatus(
        Request $request
    ): ?string {

        $status = $request->getQuery('status');

        if ($status === null) {
            return null;
        }

        if (
            !is_string($status)
            || !in_array($status, self::STATUSES, true)
        ) {

            throw new ApiException(
                'Invalid submission status.',
                422
            );
        }

        return $status;
    }

    /*
    |--------------------------------------------------------------------------
    | Sorting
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
            !is_string($sort)
            || !in_array($sort, self::SORT_OPTIONS, true)
        ) {

            throw new ApiException(
                'Invalid sorting option.',
                422
            );
        }

        return $sort;
    }

    /*
    |--------------------------------------------------------------------------
    | GET /admin/submissions
    |--------------------------------------------------------------------------
    */

    public static function index(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAdmin();

        self::validateQuery(
            $request,
            ['page', 'limit', 'status', 'sort']
        );

        $pagination = $request->getPagination();

        $service = new RecipeModerationService();

        $result = $service->getAllSubmissions(
            $pagination['page'],
            $pagination['limit'],
            self::getStatus($request),
            self::getSort($request)
        );

        Response::success(
            $result,
            'Submissions retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET /admin/submissions/pending
    |--------------------------------------------------------------------------
    */

    public static function pending(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAdmin();

        self::validateQuery(
            $request,
            ['page', 'limit']
        );

        $pagination = $request->getPagination();

        $service = new RecipeModerationService();

        $result = $service->getModerationQueue(
            $pagination['page'],
            $pagination['limit']
        );

        Response::success(
            $result,
            'Moderation queue retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Status-specific submissions
    |--------------------------------------------------------------------------
    */

    private static function listByStatus(
        Request $request,
        string $status
    ): void {

        self::requireAdmin();

        self::validateQuery(
            $request,
            ['page', 'limit', 'sort']
        );

        $pagination = $request->getPagination();

        $service = new RecipeModerationService();

        $result = $service->getSubmissionsByStatus(
            $status,
            $pagination['page'],
            $pagination['limit'],
            self::getSort($request)
        );

        Response::success(
            $result,
            "{$status} submissions retrieved successfully."
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET /admin/submissions/approved
    |--------------------------------------------------------------------------
    */

    public static function approved(
        Request $request,
        array $parameters = []
    ): void {

        self::listByStatus(
            $request,
            'Approved'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET /admin/submissions/rejected
    |--------------------------------------------------------------------------
    */

    public static function rejected(
        Request $request,
        array $parameters = []
    ): void {

        self::listByStatus(
            $request,
            'Rejected'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET /admin/submissions/{id}
    |--------------------------------------------------------------------------
    */

    public static function show(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAdmin();

        self::validateQuery($request);

        $submissionId = self::getSubmissionId(
            $parameters
        );

        self::requireSubmission($submissionId);

        $service = new RecipeModerationService();

        $result = $service->getSubmissionDetails(
            $submissionId
        );

        Response::success(
            $result,
            'Submission details retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET /admin/submissions/{id}/options
    |--------------------------------------------------------------------------
    */

    public static function options(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAdmin();

        self::validateQuery($request);

        $submissionId = self::getSubmissionId(
            $parameters
        );

        self::requireSubmission($submissionId);

        $service = new RecipeModerationService();

        $result = $service->getModerationOptions(
            $submissionId
        );

        Response::success(
            $result,
            'Moderation options retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET /admin/submissions/{id}/approval-preview
    |--------------------------------------------------------------------------
    */

    public static function approvalPreview(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAdmin('submission.approve');

        self::validateQuery($request);

        $submissionId = self::getSubmissionId(
            $parameters
        );

        $submission = self::requireSubmission(
            $submissionId
        );

        self::requirePending($submission);

        $service = new RecipeApprovalService();

        $result = $service->prepareApproval(
            $submissionId
        );

        Response::success(
            $result,
            'Approval preview generated successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | POST /admin/submissions/{id}/approve
    |--------------------------------------------------------------------------
    */

    public static function approve(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAdmin('submission.approve');

        self::validateQuery($request);

        $submissionId = self::getSubmissionId(
            $parameters
        );

        $submission = self::requireSubmission(
            $submissionId
        );

        self::requirePending($submission);

        $data = $request->getJsonBody();

        self::validateBody(
            $data,
            [
                'allow_new_ingredients',
                'allow_duplicate_title'
            ]
        );

        $allowNewIngredients =
            $data['allow_new_ingredients'] ?? false;

        $allowDuplicateTitle =
            $data['allow_duplicate_title'] ?? false;

        foreach ([
            'allow_new_ingredients',
            'allow_duplicate_title'
        ] as $field) {

            if (
                array_key_exists($field, $data)
                && !is_bool($data[$field])
            ) {

                throw new ApiException(
                    "{$field} must be a JSON boolean.",
                    422
                );
            }
        }

        $service = new RecipePublishingService();

        try {

            $result = $service->publishSubmission(
                $submissionId,
                $allowNewIngredients,
                $allowDuplicateTitle
            );

        } catch (RuntimeException $exception) {

            self::requirePending(
                self::requireSubmission($submissionId)
            );

            throw $exception;
        }

        Response::success(
            $result,
            'Recipe approved and published successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | POST /admin/submissions/{id}/reject
    |--------------------------------------------------------------------------
    */

    public static function reject(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAdmin('submission.reject');

        self::validateQuery($request);

        $submissionId = self::getSubmissionId(
            $parameters
        );

        $submission = self::requireSubmission(
            $submissionId
        );

        self::requirePending($submission);

        $data = $request->getJsonBody();

        self::validateBody(
            $data,
            ['rejection_reason'],
            ['rejection_reason']
        );

        $reason = $data['rejection_reason'];

        $error = RecipeSubmissionValidator::
            validateRejectionReason($reason);

        if ($error !== null) {

            throw new ApiException(
                'Invalid rejection reason.',
                422,
                [
                    'rejection_reason' => $error
                ]
            );
        }

        $service = new RecipeRejectionService();

        try {

            $result = $service->rejectSubmission(
                $submissionId,
                trim($reason)
            );

        } catch (RuntimeException $exception) {

            self::requirePending(
                self::requireSubmission($submissionId)
            );

            throw $exception;
        }

        Response::success(
            $result,
            'Submission rejected successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET /admin/contributors/{id}/submissions
    |--------------------------------------------------------------------------
    */

    public static function contributorSubmissions(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAdmin();

        self::validateQuery(
            $request,
            ['page', 'limit', 'status', 'sort']
        );

        $contributorId = self::getContributorId(
            $parameters
        );

        self::requireContributor($contributorId);

        $pagination = $request->getPagination();

        $service = new RecipeModerationService();

        $result = $service->getContributorSubmissions(
            $contributorId,
            $pagination['page'],
            $pagination['limit'],
            self::getStatus($request),
            self::getSort($request)
        );

        Response::success(
            $result,
            'Contributor submissions retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET /admin/contributors/{id}/summary
    |--------------------------------------------------------------------------
    */

    public static function contributorSummary(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAdmin();

        self::validateQuery($request);

        $contributorId = self::getContributorId(
            $parameters
        );

        self::requireContributor($contributorId);

        $service = new RecipeModerationService();

        $result = $service->getContributorSummary(
            $contributorId
        );

        Response::success(
            $result,
            'Contributor summary retrieved successfully.'
        );
    }
}
