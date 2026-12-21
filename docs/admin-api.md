
# Tasteora AI – Administrator REST API

## 1. Overview

The Administrator REST API provides secure recipe
moderation, publishing, rejection, contributor management
and analytical reporting.

Base URL:

http://tasteora.local/api/v1

Administrator endpoints: 22
Total planned application endpoints: 90

## 2. Technology Stack

- PHP 8.5
- MySQL
- Apache
- WampServer
- PDO
- REST API
- JSON
- Session-based authentication
- Role-based access control
- CSRF protection

## 3. Administrator Controllers

backend/api/controllers/AdminModerationController.php

backend/api/controllers/AdminAnalyticsController.php

## 4. Authentication and Authorisation

All administrator endpoints require:

- An authenticated session.
- Administrator role.
- Appropriate administrator permissions.
- Valid CSRF token for state-changing requests.

Required permissions:

- admin.dashboard
- submission.approve
- submission.reject

The server determines the administrator identity
from the authenticated session.

Client-supplied reviewer identities and moderation
status fields are not accepted.

## 5. Request Headers

Accept: application/json

Content-Type: application/json

X-CSRF-Token: SESSION_CSRF_TOKEN

Content-Type is required for JSON request bodies.
CSRF protection applies to state-changing requests.

## 6. Moderation Endpoints

| Method | Endpoint | Description |
|---|---|---|
| GET | /admin/submissions | All submissions |
| GET | /admin/submissions/pending | Pending queue |
| GET | /admin/submissions/approved | Approved submissions |
| GET | /admin/submissions/rejected | Rejected submissions |
| GET | /admin/submissions/{id} | Submission details |
| GET | /admin/submissions/{id}/options | Moderation options |
| GET | /admin/submissions/{id}/approval-preview | Approval preview |
| POST | /admin/submissions/{id}/approve | Approve and publish |
| POST | /admin/submissions/{id}/reject | Reject submission |

## 7. Contributor Endpoints

| Method | Endpoint | Description |
|---|---|---|
| GET | /admin/contributors/{id}/submissions | Submission history |
| GET | /admin/contributors/{id}/summary | Contributor summary |
| GET | /admin/contributors/{id}/statistics | Contributor statistics |

Contributor management is read-only within this module.

Account deletion, role modification and password
administration are not provided by these endpoints.

## 8. Dashboard and Analytics Endpoints

| Method | Endpoint | Description |
|---|---|---|
| GET | /admin/dashboard | Dashboard summary |
| GET | /admin/analytics | Combined analytics |
| GET | /admin/analytics/moderation-time | Processing time |
| GET | /admin/analytics/top-contributors | Contributor rankings |
| GET | /admin/analytics/regions | Regional statistics |
| GET | /admin/analytics/categories | Category statistics |
| GET | /admin/analytics/dietary-types | Dietary statistics |
| GET | /admin/analytics/difficulties | Difficulty statistics |
| GET | /admin/analytics/monthly-trends | Monthly trends |
| GET | /admin/analytics/reviewers | Reviewer statistics |

## 9. Query Parameters

Supported parameters depend on the endpoint.

- page: Pagination page.
- limit: Maximum records returned.
- status: Pending, Approved or Rejected.
- sort: newest or oldest.
- months: Reporting period from 1 to 24 months.
- minimum_submissions: Minimum contributor activity.

Example:

GET /admin/submissions?page=1&limit=10&status=Pending

GET /admin/analytics?months=6

GET /admin/analytics/top-contributors?limit=10&minimum_submissions=1

## 10. Approval Preview

GET /admin/submissions/123/approval-preview

The approval preview evaluates:

- Submission validity.
- Existing ingredients.
- New ingredients.
- Matching recipe titles.
- Potential publishing conflicts.
- Manual review requirements.

Approval preview is read-only.

It does not publish recipes or modify submissions.

The preview is not a reservation or version lock.
The publishing service must validate the submission
again before publishing.

## 11. Approve and Publish

POST /admin/submissions/123/approve

Example request:

{
    "allow_new_ingredients": false,
    "allow_duplicate_title": false
}

Both flags must be JSON boolean values.

Default values are false.

Successful publishing is designed to:

1. Validate the pending submission.
2. Resolve existing ingredients.
3. Create permitted new ingredients.
4. Insert the published recipe.
5. Create recipe ingredient relationships.
6. Preserve contributor attribution.
7. Record the administrator identity.
8. Record the moderation timestamp.
9. Change the submission status to Approved.
10. Commit the database transaction.

The transaction should roll back if publishing fails.

## 12. Reject Submission

POST /admin/submissions/123/reject

Example request:

{
    "rejection_reason": "Please provide more detailed instructions."
}

The rejection reason must contain between
5 and 2000 characters.

Successful rejection records:

- Rejected status.
- Administrator identity.
- Moderation timestamp.
- Rejection feedback.

Rejected submissions do not create public recipes.

## 13. Submission Lifecycle

Pending -> Approved -> Public recipe

Pending -> Rejected -> Contributor feedback

Approved and rejected submissions cannot be
edited or withdrawn through the contributor API.

Repeated moderation requests must be rejected.

## 14. Standard Response Format

Successful response:

{
    "success": true,
    "message": "Request successful.",
    "data": {}
}

Error response:

{
    "success": false,
    "message": "Access denied."
}

Validation errors may include an errors object.

Exact response data depends on the endpoint.

## 15. HTTP Status Codes

| Code | Meaning |
|---|---|
| 200 | Successful request |
| 400 | Invalid request or malformed JSON |
| 401 | Authentication required |
| 403 | Access denied or CSRF failure |
| 404 | Resource not found |
| 405 | HTTP method not allowed |
| 409 | Workflow or resource conflict |
| 413 | Request body too large |
| 415 | Unsupported media type |
| 422 | Validation failed |
| 500 | Internal server error |
| 503 | Service unavailable |

## 16. Security Requirements

- Administrator role verification.
- Session-based authentication.
- Permission enforcement.
- CSRF token verification.
- Same-origin request protection.
- Prepared SQL statements.
- Request field allowlists.
- Server-controlled reviewer identity.
- Protected credential exclusion.
- Transactional recipe publishing.
- Moderation state validation.

## 17. Database Tables

The module uses the existing seven tables:

- users
- recipes
- ingredients
- recipe_ingredients
- favourites
- ratings_reviews
- recipe_submissions

No additional database tables are required
for this implementation.

## 18. Testing

Master test runner:

tests/run-admin-api-tests.php

Test coverage includes:

1. Administrator service contracts.
2. Administrator controllers.
3. Moderation queue.
4. Submission inspection.
5. Approval preview.
6. Recipe publishing.
7. Recipe rejection.
8. Contributor management.
9. Administrator dashboard.
10. Advanced analytics.
11. REST API routing.
12. Security and authorisation.
13. HTTP integration.
14. Database integrity.

Tests must be executed against a backed-up
local development database.

Temporary records must be removed after testing.

## 19. Verification Status

Target:

- 22 administrator endpoints.
- 90 total REST API endpoints.
- 14 administrator regression suites.
- Zero failed assertions.
- Original database record counts restored.

Actual results must be confirmed from the
local regression report.

## 20. Known Limitations

- Production HTTPS configuration is pending.
- API rate limiting requires implementation.
- Concurrent moderation requires additional testing.
- Duplicate recipe title concurrency requires review.
- Approval previews are not version-bound.
- Analytics accuracy requires populated-data testing.
- Comprehensive penetration testing is pending.
- Administrator audit logging requires improvement.
- Frontend administrator dashboard is pending.
- Email moderation notifications are not implemented.

## 21. Future Integration

The administrator API will support:

- Dynamic administrator dashboard.
- Interactive moderation queue.
- Recipe approval interface.
- Contributor analytics.
- Regional culinary reporting.
- AI-assisted moderation.
- Community recipe management.

## 22. Development Status

Implementation supplied.

Local regression verification required before
the administrator module is considered complete.
