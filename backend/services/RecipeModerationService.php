<?php

declare(strict_types=1);

require_once __DIR__ .
    '/../models/RecipeSubmission.php';

require_once __DIR__ .
    '/../middleware/AuthMiddleware.php';

require_once __DIR__ .
    '/../validators/RecipeSubmissionValidator.php';

class RecipeModerationService
{
    private RecipeSubmission $submissionModel;

    public function __construct()
    {
        $this->submissionModel =
            new RecipeSubmission();
    }

    // ==============================
    // ADMINISTRATOR AUTHORISATION
    // ==============================

    private function requireModerator(): array
    {
        $admin = AuthMiddleware::requireAdmin();

        AuthMiddleware::requirePermission(
            'admin.dashboard'
        );

        return $admin;
    }

    // ==============================
    // MODERATION QUEUE
    // ==============================

    public function getModerationQueue(
        mixed $page = 1,
        mixed $limit = 10
    ): array {

        $this->requireModerator();

        return $this->submissionModel
            ->getPendingSubmissions(
                $page,
                $limit
            );
    }

    // ==============================
    // ALL SUBMISSIONS
    // ==============================

    public function getAllSubmissions(
        mixed $page = 1,
        mixed $limit = 10,
        mixed $status = null,
        mixed $sort = 'newest'
    ): array {

        $this->requireModerator();

        return $this->submissionModel->getAll(
            $page,
            $limit,
            $status,
            $sort
        );
    }

    // ==============================
    // FILTER BY STATUS
    // ==============================

    public function getSubmissionsByStatus(
        mixed $status,
        mixed $page = 1,
        mixed $limit = 10,
        mixed $sort = 'newest'
    ): array {

        $this->requireModerator();

        return $this->submissionModel->getByStatus(
            $status,
            $page,
            $limit,
            $sort
        );
    }

    // ==============================
    // SUBMISSION DETAILS
    // ==============================

    public function getSubmissionDetails(
        mixed $submissionId
    ): ?array {

        $this->requireModerator();

        return $this->submissionModel
            ->getDetailedSubmission(
                $submissionId
            );
    }

    // ==============================
    // CONTRIBUTOR SUBMISSIONS
    // ==============================

    public function getContributorSubmissions(
        mixed $userId,
        mixed $page = 1,
        mixed $limit = 10,
        mixed $status = null,
        mixed $sort = 'newest'
    ): array {

        $this->requireModerator();

        return $this->submissionModel->getByUserId(
            $userId,
            $page,
            $limit,
            $status,
            $sort
        );
    }

    // ==============================
    // CONTRIBUTOR SUMMARY
    // ==============================

    public function getContributorSummary(
        mixed $userId
    ): array {

        $this->requireModerator();

        return $this->submissionModel
            ->getUserSummary($userId);
    }

    // ==============================
    // MODERATION DASHBOARD
    // ==============================

    public function getDashboardSummary(): array
    {
        $admin = $this->requireModerator();

        return [
            'administrator' => [
                'id' => (int) $admin['id'],
                'name' => $admin['name'],
                'role' => $admin['role']
            ],

            'total_submissions' =>
                $this->submissionModel->countAll(),

            'pending' =>
                $this->submissionModel
                    ->countByStatus('Pending'),

            'approved' =>
                $this->submissionModel
                    ->countByStatus('Approved'),

            'rejected' =>
                $this->submissionModel
                    ->countByStatus('Rejected')
        ];
    }

    // ==============================
    // MODERATION AVAILABILITY
    // ==============================

    public function getModerationOptions(
        mixed $submissionId
    ): ?array {

        $this->requireModerator();

        $submission = $this->submissionModel
            ->getById($submissionId);

        if ($submission === null) {
            return null;
        }

        $isPending =
            $submission['status'] === 'Pending';

        return [
            'submission_id' => $submission['id'],

            'status' => $submission['status'],

            'can_review' => true,

            'can_approve' =>
                $isPending &&
                AuthMiddleware::hasPermission(
                    'submission.approve'
                ),

            'can_reject' =>
                $isPending &&
                AuthMiddleware::hasPermission(
                    'submission.reject'
                ),

            'requires_rejection_reason' => true,

            'is_published' =>
                $submission['status'] === 'Approved' &&
                $submission['published_recipe_id'] !== null
        ];
    }
}
