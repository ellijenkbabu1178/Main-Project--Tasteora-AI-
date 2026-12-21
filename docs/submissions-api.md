
# Tasteora AI - Recipe Submission REST API

## 1. Overview

The Recipe Submission API allows authenticated users
to contribute recipes to the Tasteora AI platform.

Submitted recipes remain pending until reviewed
through the administrator moderation system.

API version: v1

Development base URL:
http://tasteora.local/api/v1

## 2. Authentication

All submission endpoints require:

- An authenticated user session.
- The submission.create permission.
- Ownership of the requested submission.

Administrators using personal submission endpoints
are subject to the same ownership restrictions.

POST, PATCH and DELETE requests require a valid
X-CSRF-Token header.

Requests containing data must use application/json.

## 3. Available endpoints

| Method | Endpoint | Description |
|---|---|---|
| POST | /submissions | Create submission |
| GET | /submissions | List personal submissions |
| GET | /submissions/pending | List pending submissions |
| GET | /submissions/approved | List approved submissions |
| GET | /submissions/rejected | List rejected submissions |
| GET | /submissions/statistics | Contributor statistics |
| GET | /submissions/dashboard | Contributor dashboard |
| GET | /submissions/{id} | Submission details |
| PATCH | /submissions/{id} | Update pending submission |
| DELETE | /submissions/{id} | Withdraw pending submission |
| GET | /submissions/{id}/feedback | Moderation feedback |
| GET | /submissions/{id}/actions | Available actions |

Total submission endpoints: 12

Total application API routes at this milestone: 68

## 4. Create a recipe submission

POST /api/v1/submissions

Example request:

```json
{
    "title": "Kerala Coconut Rice",
    "description": "Traditional coconut rice",
    "ingredients": [
        {
            "name": "Rice",
            "quantity": "2",
            "unit": "cups"
        },
        {
            "name": "Coconut",
            "quantity": "1",
            "unit": "cup"
        },
        {
            "name": "Salt",
            "quantity": "1",
            "unit": "tsp"
        }
    ],
    "instructions": "Cook the rice and mix with coconut and salt.",
    "prep_time": 10,
    "cooking_time": 20,
    "servings": 4,
    "difficulty": "Easy",
    "region": "Kerala",
    "category": "Main Course",
    "dietary_type": "Vegan",
    "image": null
}
```

Successful creation returns HTTP 201.

The submission is assigned to the authenticated user
and its initial status is Pending.

Creating a submission does not publish a recipe or
create ingredient records.

## 5. Submission lifecycle

Pending:
- Can be viewed by the contributor.
- Can be updated by the contributor.
- Can be withdrawn by the contributor.

Approved:
- Can be viewed by the contributor.
- Cannot be edited or withdrawn by the contributor.
- References a published recipe.

Rejected:
- Can be viewed by the contributor.
- Includes rejection feedback.
- Cannot be edited or withdrawn by the contributor.

Administrative moderation endpoints are implemented
separately from personal submission endpoints.

## 6. Update a submission

PATCH /api/v1/submissions/{id}

Example request:

```json
{
    "title": "Updated Kerala Coconut Rice",
    "prep_time": 15,
    "servings": 6
}
```

Only supplied editable fields are updated.

The submission must belong to the authenticated user
and must have Pending status.

Successful update returns HTTP 200.

## 7. Withdraw a submission

DELETE /api/v1/submissions/{id}

Only pending submissions can be withdrawn.

Withdrawal permanently removes the submission record.

Successful withdrawal returns HTTP 200.

## 8. Pagination and filtering

Supported listing parameters include:

- page: Default 1.
- limit: Default 10, maximum 100.
- status: Pending, Approved or Rejected.
- sort: newest or oldest.

Example:

GET /api/v1/submissions?page=1&limit=10&status=Pending

Status-specific endpoints accept pagination parameters.

Dashboard example:

GET /api/v1/submissions/dashboard?recent_limit=5

## 9. Validation rules

- Title: 2 to 200 characters.
- Description: Maximum 5000 characters.
- Instructions: 1 to 20000 characters.
- Ingredients: 1 to 100 entries.
- Ingredient name: Maximum 150 characters.
- Ingredient quantity: Maximum 50 characters.
- Ingredient unit: Maximum 50 characters.
- Preparation time: 0 to 1440 minutes.
- Cooking time: 0 to 1440 minutes.
- Servings: 1 to 100.
- Difficulty: Easy, Medium or Hard.
- Dietary type: Vegetarian, Non-Vegetarian or Vegan.
- Region and category: Maximum 100 characters each.

Image values must be valid supported image filenames,
not filesystem paths.

Image upload functionality is separate.

## 10. Protected fields

Clients cannot directly assign:

- id
- user_id
- status
- reviewed_by
- reviewed_at
- rejection_reason
- published_recipe_id
- submitted_at
- role
- workflow_status
- admin_notes

Ownership and moderation information are controlled
by the server.

## 11. Response format

Successful responses contain:

- success
- message
- data

Error responses contain:

- success
- message
- errors, where applicable

The data structure depends on the endpoint.

## 12. HTTP status codes

| Code | Meaning |
|---|---|
| 200 | Successful request |
| 201 | Submission created |
| 400 | Malformed request |
| 401 | Authentication required |
| 403 | Forbidden or invalid CSRF token |
| 404 | Resource missing or inaccessible |
| 405 | Unsupported HTTP method |
| 409 | Submission state conflict |
| 415 | Unsupported content type |
| 422 | Validation failure |
| 500 | Internal server error |

## 13. Security controls

- Session-based authentication.
- Permission-based authorisation.
- Submission ownership verification.
- CSRF token verification.
- Origin validation.
- Protected field restrictions.
- Prepared database statements.
- Request validation.
- Response privacy.
- Session invalidation after logout.

## 14. Database dependencies

Primary table:

- recipe_submissions

Related tables:

- users
- recipes

Pending submissions do not modify the published
recipe dataset.

## 15. Automated testing

Master test runner:

tests/run-submission-api-tests.php

Verified regression results:

| Test suite | Passed | Failed |
|---|---:|---:|
| Service contract | 168 | 0 |
| Controller | 224 | 0 |
| Create submission | 108 | 0 |
| Retrieve submissions | 141 | 0 |
| Update submission | 148 | 0 |
| Withdraw submission | 74 | 0 |
| Feedback and actions | 111 | 0 |
| Contributor dashboard | 177 | 0 |
| Route registration | 156 | 0 |
| API security | 339 | 0 |
| HTTP integration | 101 | 0 |
| Database integrity | 26 | 0 |
| Total | 1773 | 0 |

Test suites passed: 12 of 12

Regression status: PASSED

Execution time: 26.092 seconds

All seven database table counts were restored
to their original baseline after testing.

## 16. Development limitations

The API has been verified in the local WAMP
development environment.

Production deployment requires additional checks
for HTTPS, rate limiting, operational monitoring,
concurrent requests and production configuration.

Administrator moderation API integration is the
next development milestone.
