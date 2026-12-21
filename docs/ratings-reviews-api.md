
# Tasteora AI – Ratings and Reviews REST API

## Overview

The Ratings and Reviews API enables registered users
to rate recipes, write reviews, manage personal ratings
and discover popular community recipes.

## Base URL

http://tasteora.local/api/v1

## Authentication

Authentication uses PHP session cookies.

Authenticated users can manage their own ratings.

State-changing requests require a valid CSRF token.

Administrators can access global rating analytics,
but cannot modify another user's rating through
personal rating management endpoints.

## Required Headers

Accept: application/json

Content-Type: application/json

X-CSRF-Token: YOUR_CSRF_TOKEN

Content-Type is required for JSON request bodies.

CSRF tokens are required for POST, PATCH and DELETE.

## Public Endpoints

| Method | Endpoint |
|--------|----------|
| GET | /recipes/{id}/reviews |
| GET | /recipes/{id}/ratings/statistics |
| GET | /reviews/recent |
| GET | /recipes/highest-rated |
| GET | /recipes/most-rated |
| GET | /recipes/unrated |

## Authenticated Endpoints

| Method | Endpoint |
|--------|----------|
| POST | /ratings |
| PATCH | /ratings/{id} |
| DELETE | /ratings/{id} |
| GET | /ratings/me |
| GET | /ratings/me/count |
| GET | /recipes/{id}/ratings/me |
| GET | /recipes/{id}/ratings/status |

## Administrator Endpoints

| Method | Endpoint |
|--------|----------|
| GET | /admin/ratings/statistics |

## Create Rating

POST /ratings

Example request:

```json
{
    "recipe_id": 1,
    "rating": 5,
    "review": "Excellent traditional Kerala recipe."
}
```

Expected HTTP status: 201 Created.

The authenticated user's identifier is obtained
from the current session.

Clients must not supply user_id or role.

## Update Rating

PATCH /ratings/{id}

Example request:

```json
{
    "rating": 4,
    "review": "Updated review."
}
```

Only the rating owner can update the record.

Either rating or review may be updated independently.

A null review removes the written review.

## Delete Rating

DELETE /ratings/{id}

Only the rating owner can delete the record.

Expected HTTP status: 200 OK.

A missing or inaccessible rating returns HTTP 404.

## Public Review Filtering

GET /recipes/{id}/reviews

Supported query parameters:

- page
- limit
- sort
- rating
- written_only

Example:

/recipes/1/reviews?page=1&limit=10&sort=highest

Supported sort options:

- newest
- oldest
- highest
- lowest

## Personal Rating History

GET /ratings/me

Supported query parameters:

- page
- limit
- sort

## Recipe Rankings

GET /recipes/highest-rated

Query parameters:

- limit
- minimum_ratings

Default minimum ratings: 3.

GET /recipes/most-rated

Query parameters:

- limit
- minimum_ratings

Default minimum ratings: 1.

GET /recipes/unrated

Query parameter:

- limit

## Validation Rules

- Rating must be an integer from 1 to 5.
- Written reviews are optional.
- Maximum review length is 2000 characters.
- One rating per user per recipe.
- Recipe identifiers must be valid positive integers.
- Rating identifiers must be valid positive integers.
- Unknown request fields are rejected.
- Pagination limits are validated.

## Statistics

Recipe statistics are calculated dynamically
from the ratings_reviews table.

Unrated recipes have a null average rating.

Ratings and rankings are recalculated when
a rating is created, updated or deleted.

## HTTP Status Codes

| Status | Meaning |
|--------|---------|
| 200 | Successful request |
| 201 | Rating created |
| 400 | Invalid request or malformed JSON |
| 401 | Authentication required |
| 403 | Permission or CSRF validation failed |
| 404 | Resource not found or inaccessible |
| 405 | HTTP method not allowed |
| 409 | Duplicate rating or database conflict |
| 413 | Request body too large |
| 415 | Unsupported content type |
| 422 | Validation failed |
| 500 | Internal server error |
| 503 | Service unavailable |

## Security

- Session-based authentication
- Role-based access control
- Rating ownership verification
- CSRF protection
- Cross-origin request validation
- Prepared SQL statements
- Request field allowlists
- Input validation
- Duplicate prevention
- Public response privacy

## Automated Tests

Master test runner:

tests/run-rating-review-api-tests.php

The suite covers service contracts, controllers,
CRUD operations, public reviews, personal history,
statistics, rankings, routing, security and
HTTP integration.

Run only against a local development database.

## Production Considerations

Before public deployment:

- Enable HTTPS.
- Configure the production origin.
- Implement appropriate rate limiting.
- Escape user-generated reviews in the frontend.
- Implement review reporting and moderation.
- Verify session expiration behaviour.
- Test concurrent rating operations.
- Configure monitoring and security logging.
- Complete production security testing.
