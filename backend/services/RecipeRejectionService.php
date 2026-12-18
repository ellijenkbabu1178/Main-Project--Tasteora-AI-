<?php

declare(strict_types=1);

require_once __DIR__ .
    '/../config/database.php';

require_once __DIR__ .
    '/../middleware/AuthMiddleware.php';

require_once __DIR__ .
    '/../validators/RecipeSubmissionValidator.php';

class RecipeRejectionService
{
    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = getDatabaseConnection();
    }

    // ==============================
    // ADMINISTRATOR AUTHORISATION
    // ==============================

    private function requireReviewer(): array
    {
        $admin = AuthMiddleware::requireAdmin();

        AuthMiddleware::requirePermission(
            'submission.reject'
        );

        return $admin;
    }

    // ==============================
    // VALIDATE SUBMISSION ID
    // ==============================

    private function validateSubmissionId(
        mixed $submissionId
    ): int {

        $error =
            RecipeSubmissionValidator
                ::validateSubmissionId(
                    $submissionId
                );

        if ($error !== null) {

            throw new InvalidArgumentException(
                $error
            );
        }

        return (int) $submissionId;
    }

    // ==============================
    // VALIDATE REJECTION REASON
    // ==============================

    private function validateReason(
        mixed $reason
    ): string {

        $error =
            RecipeSubmissionValidator
                ::validateRejectionReason(
                    $reason
                );

        if ($error !== null) {

            throw new InvalidArgumentException(
                $error
            );
        }

        $reason = str_replace(
            ["\r\n", "\r"],
            "\n",
            $reason
        );

        $reason = preg_replace(
            '/^\s+|\s+$/u',
            '',
            $reason
        );

        return $reason;
    }

    // ==============================
    // REJECT RECIPE SUBMISSION
    // ==============================

    public function rejectSubmission(
        mixed $submissionId,
        mixed $reason
    ): array {

        $admin = $this->requireReviewer();

        $adminId = (int) $admin['id'];

        $submissionId =
            $this->validateSubmissionId(
                $submissionId
            );

        $reason =
            $this->validateReason($reason);

        $this->pdo->beginTransaction();

        try {

            // Verify and lock administrator role.

            $stmt = $this->pdo->prepare(
                "SELECT id, name, role
                 FROM users
                 WHERE id = :id
                 FOR SHARE"
            );

            $stmt->execute([
                'id' => $adminId
            ]);

            $reviewer = $stmt->fetch();

            if (
                $reviewer === false ||
                $reviewer['role'] !== 'admin'
            ) {

                throw new AuthorizationException(
                    'Administrator permission required.'
                );
            }

            // Lock the submission during moderation.

            $stmt = $this->pdo->prepare(
                "SELECT *
                 FROM recipe_submissions
                 WHERE id = :id
                 FOR UPDATE"
            );

            $stmt->execute([
                'id' => $submissionId
            ]);

            $submission = $stmt->fetch();

            if ($submission === false) {

                throw new RuntimeException(
                    'Recipe submission not found.'
                );
            }

            if (
                $submission['status'] !== 'Pending'
            ) {

                throw new RuntimeException(
                    'Only pending submissions can be rejected.'
                );
            }

            // Protect inconsistent moderation records.

            if (
                $submission['published_recipe_id']
                    !== null ||
                $submission['reviewed_by']
                    !== null ||
                $submission['reviewed_at']
                    !== null ||
                $submission['rejection_reason']
                    !== null
            ) {

                throw new RuntimeException(
                    'Submission contains inconsistent ' .
                    'moderation information.'
                );
            }

            // Record the rejection.

            $stmt = $this->pdo->prepare(
                "UPDATE recipe_submissions
                 SET status = 'Rejected',
                     reviewed_by = :reviewed_by,
                     reviewed_at = NOW(),
                     rejection_reason = :reason
                 WHERE id = :id
                 AND status = 'Pending'"
            );

            $stmt->bindValue(
                ':reviewed_by',
                $adminId,
                PDO::PARAM_INT
            );

            $stmt->bindValue(
                ':reason',
                $reason,
                PDO::PARAM_STR
            );

            $stmt->bindValue(
                ':id',
                $submissionId,
                PDO::PARAM_INT
            );

            $stmt->execute();

            if ($stmt->rowCount() !== 1) {

                throw new RuntimeException(
                    'Recipe rejection could not be completed.'
                );
            }

            // Retrieve the saved moderation result.

            $stmt = $this->pdo->prepare(
                "SELECT id,
                        user_id,
                        title,
                        status,
                        reviewed_by,
                        reviewed_at,
                        rejection_reason,
                        published_recipe_id
                 FROM recipe_submissions
                 WHERE id = :id"
            );

            $stmt->execute([
                'id' => $submissionId
            ]);

            $result = $stmt->fetch();

            if ($result === false) {

                throw new RuntimeException(
                    'Unable to retrieve rejection result.'
                );
            }

            $response = [
                'action' => 'rejected',

                'submission_id' =>
                    (int) $result['id'],

                'contributor_id' =>
                    (int) $result['user_id'],

                'title' =>
                    $result['title'],

                'status' =>
                    $result['status'],

                'reviewer_id' =>
                    (int) $result['reviewed_by'],

                'reviewer_name' =>
                    $reviewer['name'],

                'reviewed_at' =>
                    $result['reviewed_at'],

                'rejection_reason' =>
                    $result['rejection_reason'],

                'published' => false,

                'message' =>
                    'Recipe submission rejected successfully.'
            ];

            $this->pdo->commit();

            return $response;

        } catch (Throwable $e) {

            if ($this->pdo->inTransaction()) {

                $this->pdo->rollBack();
            }

            throw $e;
        }
    }
}
