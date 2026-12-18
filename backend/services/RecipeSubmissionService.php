<?php

declare(strict_types=1);

require_once __DIR__ .
    '/../models/RecipeSubmission.php';

require_once __DIR__ .
    '/../models/SubmissionStatistics.php';

require_once __DIR__ .
    '/../middleware/AuthMiddleware.php';

require_once __DIR__ .
    '/../validators/RecipeSubmissionValidator.php';

class RecipeSubmissionService
{
    private RecipeSubmission $model;

    private SubmissionStatistics $statistics;

    public function __construct()
    {
        $this->model = new RecipeSubmission();

        $this->statistics =
            new SubmissionStatistics();
    }

    // AUTHENTICATED CONTRIBUTOR

    private function requireContributor(): int
    {
        $user = AuthMiddleware::requireLogin();

        AuthMiddleware::requirePermission(
            'submission.create'
        );

        return (int) $user['id'];
    }

    // ADMINISTRATOR ACCESS

    private function requireAdministrator(): array
    {
        $admin = AuthMiddleware::requireAdmin();

        AuthMiddleware::requirePermission(
            'admin.dashboard'
        );

        return $admin;
    }

    // VALIDATE SUBMISSION ID

    private function validateSubmissionId(
        mixed $submissionId
    ): int {

        $error = RecipeSubmissionValidator
            ::validateSubmissionId($submissionId);

        if ($error !== null) {

            throw new InvalidArgumentException(
                $error
            );
        }

        return (int) $submissionId;
    }

    // ALLOWED CONTRIBUTOR FIELDS

    private function validateFields(
        array $data
    ): void {

        $allowedFields = [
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

        foreach (array_keys($data) as $field) {

            if (
                !in_array(
                    $field,
                    $allowedFields,
                    true
                )
            ) {

                throw new InvalidArgumentException(
                    'Field is not permitted: ' .
                    $field
                );
            }
        }
    }

    // RETRIEVE OWN SUBMISSION

    private function requireOwnedSubmission(
        int $submissionId,
        int $userId
    ): array {

        $submission = $this->model
            ->getByIdAndUser(
                $submissionId,
                $userId
            );

        if ($submission === null) {

            throw new AuthorizationException(
                'Submission unavailable or access denied.'
            );
        }

        return $submission;
    }

    // REQUIRE PENDING STATUS

    private function requirePending(
        array $submission
    ): void {

        if ($submission['status'] !== 'Pending') {

            throw new RuntimeException(
                'Only pending submissions can be modified.'
            );
        }
    }

    // CREATE RECIPE SUBMISSION

    public function submitRecipe(
        array $data
    ): array {

        $userId = $this->requireContributor();

        $this->validateFields($data);

        // Never trust a user ID from the request.

        $data['user_id'] = $userId;

        $submissionId = $this->model
            ->create($data);

        return [
            'action' => 'submitted',

            'submission_id' => $submissionId,

            'submission' =>
                $this->model->getByIdAndUser(
                    $submissionId,
                    $userId
                ),

            'message' =>
                'Recipe submitted for administrator review.'
        ];
    }

    // GET MY SUBMISSIONS

    public function getMySubmissions(
        mixed $page = 1,
        mixed $limit = 10,
        mixed $status = null,
        mixed $sort = 'newest'
    ): array {

        $userId = $this->requireContributor();

        return $this->model->getByUserId(
            $userId,
            $page,
            $limit,
            $status,
            $sort
        );
    }

    // GET MY SUBMISSION DETAILS

    public function getMySubmission(
        mixed $submissionId
    ): array {

        $userId = $this->requireContributor();

        $submissionId =
            $this->validateSubmissionId(
                $submissionId
            );

        $submission = $this->model
            ->getDetailedSubmission(
                $submissionId,
                $userId
            );

        if ($submission === null) {

            throw new AuthorizationException(
                'Submission unavailable or access denied.'
            );
        }

        return $submission;
    }

    // GET MY PENDING SUBMISSIONS

    public function getMyPendingSubmissions(
        mixed $page = 1,
        mixed $limit = 10
    ): array {

        return $this->getMySubmissions(
            $page,
            $limit,
            'Pending',
            'newest'
        );
    }

    // GET MY APPROVED SUBMISSIONS

    public function getMyApprovedSubmissions(
        mixed $page = 1,
        mixed $limit = 10
    ): array {

        return $this->getMySubmissions(
            $page,
            $limit,
            'Approved',
            'newest'
        );
    }

    // GET MY REJECTED SUBMISSIONS

    public function getMyRejectedSubmissions(
        mixed $page = 1,
        mixed $limit = 10
    ): array {

        return $this->getMySubmissions(
            $page,
            $limit,
            'Rejected',
            'newest'
        );
    }

    // UPDATE MY PENDING SUBMISSION

    public function updateSubmission(
        mixed $submissionId,
        array $changes
    ): array {

        $userId = $this->requireContributor();

        $submissionId =
            $this->validateSubmissionId(
                $submissionId
            );

        $this->validateFields($changes);

        $submission =
            $this->requireOwnedSubmission(
                $submissionId,
                $userId
            );

        $this->requirePending($submission);

        $updated = $this->model->update(
            $submissionId,
            $userId,
            $changes
        );

        if (!$updated) {

            throw new RuntimeException(
                'Submission is no longer editable.'
            );
        }

        return [
            'action' => 'updated',

            'submission_id' => $submissionId,

            'submission' =>
                $this->model->getByIdAndUser(
                    $submissionId,
                    $userId
                ),

            'message' =>
                'Recipe submission updated successfully.'
        ];
    }

    // WITHDRAW MY PENDING SUBMISSION

    public function withdrawSubmission(
        mixed $submissionId
    ): array {

        $userId = $this->requireContributor();

        $submissionId =
            $this->validateSubmissionId(
                $submissionId
            );

        $submission =
            $this->requireOwnedSubmission(
                $submissionId,
                $userId
            );

        $this->requirePending($submission);

        $withdrawn = $this->model->withdraw(
            $submissionId,
            $userId
        );

        if (!$withdrawn) {

            throw new RuntimeException(
                'Submission is no longer available for withdrawal.'
            );
        }

        return [
            'action' => 'withdrawn',

            'submission_id' => $submissionId,

            'title' => $submission['title'],

            'message' =>
                'Recipe submission withdrawn successfully.'
        ];
    }

    // GET ADMINISTRATOR FEEDBACK

    public function getMySubmissionFeedback(
        mixed $submissionId
    ): array {

        $submission = $this->getMySubmission(
            $submissionId
        );

        $status = $submission['status'];

        $message = match ($status) {

            'Pending' =>
                'Your recipe is awaiting administrator review.',

            'Approved' =>
                'Your recipe has been approved.',

            'Rejected' =>
                'Your recipe submission was rejected.',

            default =>
                'Submission status unavailable.'
        };

        return [
            'submission_id' =>
                $submission['id'],

            'title' =>
                $submission['title'],

            'status' => $status,

            'reviewer_name' =>
                $submission['reviewer_name'],

            'reviewed_at' =>
                $submission['reviewed_at'],

            'rejection_reason' =>
                $submission['rejection_reason'],

            'published_recipe_id' =>
                $submission['published_recipe_id'],

            'published_recipe_title' =>
                $submission['published_recipe_title'],

            'is_published' =>
                $status === 'Approved' &&
                $submission['published_recipe_id'] !== null,

            'message' => $message
        ];
    }

    // GET AVAILABLE SUBMISSION ACTIONS

    public function getMySubmissionActions(
        mixed $submissionId
    ): array {

        $submission = $this->getMySubmission(
            $submissionId
        );

        $pending =
            $submission['status'] === 'Pending';

        return [
            'submission_id' =>
                $submission['id'],

            'status' =>
                $submission['status'],

            'can_view' => true,

            'can_edit' => $pending,

            'can_withdraw' => $pending,

            'can_view_feedback' =>
                !$pending,

            'can_view_published_recipe' =>
                $submission['status'] === 'Approved' &&
                $submission['published_recipe_id'] !== null
        ];
    }

    // GET PERSONAL CONTRIBUTION STATISTICS

    public function getMyStatistics(): array
    {
        $userId = $this->requireContributor();

        return $this->statistics
            ->getContributorStatistics(
                $userId
            );
    }

    // GET CONTRIBUTOR DASHBOARD

    public function getMyDashboard(
        mixed $recentLimit = 5
    ): array {

        $userId = $this->requireContributor();

        $recent = $this->model->getByUserId(
            $userId,
            1,
            $recentLimit,
            null,
            'newest'
        );

        return [
            'user_id' => $userId,

            'statistics' =>
                $this->statistics
                    ->getContributorStatistics(
                        $userId
                    ),

            'recent_submissions' =>
                $recent['records'],

            'pagination' =>
                $recent['pagination']
        ];
    }

    // ADMINISTRATOR GLOBAL ANALYTICS

    public function getAdminAnalytics(
        mixed $months = 6
    ): array {

        $this->requireAdministrator();

        return $this->statistics
            ->getDashboardAnalytics(
                $months
            );
    }
}

