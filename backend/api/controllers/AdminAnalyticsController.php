<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/Request.php';
require_once __DIR__ . '/../core/Response.php';
require_once __DIR__ . '/../core/ErrorHandler.php';

require_once __DIR__ . '/../../middleware/AuthMiddleware.php';

require_once __DIR__ . '/../../models/User.php';
require_once __DIR__ . '/../../models/SubmissionStatistics.php';

require_once __DIR__ . '/../../services/RecipeModerationService.php';
require_once __DIR__ . '/../../services/RecipeSubmissionService.php';

final class AdminAnalyticsController
{
    /*
    |--------------------------------------------------------------------------
    | Administrator security
    |--------------------------------------------------------------------------
    */

    private static function requireAdmin(): void
    {
        AuthMiddleware::requireAdmin();

        AuthMiddleware::requirePermission(
            'admin.dashboard'
        );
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
    | Analytics limit
    |--------------------------------------------------------------------------
    */

    private static function getLimit(
        Request $request,
        int $default = 20
    ): int {

        return $request->getQueryInteger(
            'limit',
            $default,
            1,
            100
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Monthly analytics range
    |--------------------------------------------------------------------------
    */

    private static function getMonths(
        Request $request
    ): int {

        return $request->getQueryInteger(
            'months',
            6,
            1,
            24
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET /admin/dashboard
    |--------------------------------------------------------------------------
    */

    public static function dashboard(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAdmin();

        self::validateQuery($request);

        $service = new RecipeModerationService();

        $result = $service->getDashboardSummary();

        Response::success(
            $result,
            'Administrator dashboard retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET /admin/analytics
    |--------------------------------------------------------------------------
    */

    public static function analytics(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAdmin();

        self::validateQuery(
            $request,
            ['months']
        );

        $service = new RecipeSubmissionService();

        $result = $service->getAdminAnalytics(
            self::getMonths($request)
        );

        Response::success(
            $result,
            'Administrator analytics retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET /admin/contributors/{id}/statistics
    |--------------------------------------------------------------------------
    */

    public static function contributorStatistics(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAdmin();

        self::validateQuery($request);

        $contributorId = Request::validateInteger(
            $parameters['id'] ?? null,
            1,
            2147483647
        );

        $user = new User();

        if ($user->getById($contributorId) === null) {

            throw new ApiException(
                'Contributor not found.',
                404
            );
        }

        $statistics = new SubmissionStatistics();

        $result = $statistics->getContributorStatistics(
            $contributorId
        );

        Response::success(
            $result,
            'Contributor statistics retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET /admin/analytics/moderation-time
    |--------------------------------------------------------------------------
    */

    public static function moderationTime(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAdmin();

        self::validateQuery($request);

        $statistics = new SubmissionStatistics();

        Response::success(
            $statistics->getModerationTime(),
            'Moderation time statistics retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET /admin/analytics/top-contributors
    |--------------------------------------------------------------------------
    */

    public static function topContributors(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAdmin();

        self::validateQuery(
            $request,
            ['limit', 'minimum_submissions']
        );

        $limit = self::getLimit($request, 10);

        $minimumSubmissions = $request->getQueryInteger(
            'minimum_submissions',
            1,
            1,
            2147483647
        );

        $statistics = new SubmissionStatistics();

        Response::success(
            $statistics->getTopContributors(
                $limit,
                $minimumSubmissions
            ),
            'Top contributors retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET /admin/analytics/regions
    |--------------------------------------------------------------------------
    */

    public static function regions(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAdmin();

        self::validateQuery(
            $request,
            ['limit']
        );

        $statistics = new SubmissionStatistics();

        Response::success(
            $statistics->getRegionalStatistics(
                self::getLimit($request)
            ),
            'Regional statistics retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET /admin/analytics/categories
    |--------------------------------------------------------------------------
    */

    public static function categories(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAdmin();

        self::validateQuery(
            $request,
            ['limit']
        );

        $statistics = new SubmissionStatistics();

        Response::success(
            $statistics->getCategoryStatistics(
                self::getLimit($request)
            ),
            'Category statistics retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET /admin/analytics/dietary-types
    |--------------------------------------------------------------------------
    */

    public static function dietaryTypes(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAdmin();

        self::validateQuery(
            $request,
            ['limit']
        );

        $statistics = new SubmissionStatistics();

        Response::success(
            $statistics->getDietaryStatistics(
                self::getLimit($request)
            ),
            'Dietary statistics retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET /admin/analytics/difficulties
    |--------------------------------------------------------------------------
    */

    public static function difficulties(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAdmin();

        self::validateQuery(
            $request,
            ['limit']
        );

        $statistics = new SubmissionStatistics();

        Response::success(
            $statistics->getDifficultyStatistics(
                self::getLimit($request)
            ),
            'Difficulty statistics retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET /admin/analytics/monthly-trends
    |--------------------------------------------------------------------------
    */

    public static function monthlyTrends(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAdmin();

        self::validateQuery(
            $request,
            ['months']
        );

        $statistics = new SubmissionStatistics();

        Response::success(
            $statistics->getMonthlyTrends(
                self::getMonths($request)
            ),
            'Monthly trends retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET /admin/analytics/reviewers
    |--------------------------------------------------------------------------
    */

    public static function reviewers(
        Request $request,
        array $parameters = []
    ): void {

        self::requireAdmin();

        self::validateQuery(
            $request,
            ['limit']
        );

        $statistics = new SubmissionStatistics();

        Response::success(
            $statistics->getReviewerStatistics(
                self::getLimit($request, 10)
            ),
            'Reviewer statistics retrieved successfully.'
        );
    }
}
