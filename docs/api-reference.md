
# Tasteora AI - REST API Reference

## 1. Introduction

The Tasteora AI REST API provides communication between
the frontend application, PHP backend and MySQL database.

The API supports recipe discovery, authentication,
ingredient management, community participation and
administrative operations.

## 2. API Configuration

| Property | Value |
|---|---|
| API version | v1 |
| Protocol | HTTP in local development |
| Data format | JSON |
| Authentication | PHP session cookies |
| Request protection | CSRF token |
| Registered endpoints | 90 |

Base URL:

    http://tasteora.local/api/v1

Production deployment must use HTTPS.

All endpoint paths in this document are relative to
the API base URL.

## 3. HTTP Methods

| Method | Purpose |
|---|---|
| GET | Retrieve information |
| POST | Create records or execute actions |
| PATCH | Partially update existing records |
| DELETE | Remove records |

## 4. Access Levels

### Guest

Unauthenticated visitors can access public recipe
and ingredient discovery endpoints.

### Registered User

Authenticated users can manage their accounts,
favourites, ratings, reviews and recipe submissions.

### Administrator

Administrators can manage published recipes,
ingredients, moderation workflows and analytics.

Administrative access is enforced by the backend.

## 5. Standard Request Headers

For requests containing JSON:

    Content-Type: application/json
    Accept: application/json

For protected state-changing requests:

    X-CSRF-Token: <current-csrf-token>

Session cookies must be included in authenticated
requests.

## 6. Standard API Responses

### Successful Response

```json
{
    "success": true,
    "message": "Request successful.",
    "data": {}
}
```

### Error Response

```json
{
    "success": false,
    "message": "Request could not be completed.",
    "errors": {}
}
```

Additional metadata may be returned where appropriate.

Actual data properties and error messages vary
according to the endpoint.

## 7. HTTP Status Codes

| Status | Meaning |
|---|---|
| 200 | Successful request |
| 201 | Resource created |
| 204 | Successful request without response content |
| 400 | Invalid request |
| 401 | Authentication required |
| 403 | Access denied or invalid CSRF token |
| 404 | Resource not found |
| 405 | HTTP method not allowed |
| 409 | Resource or business rule conflict |
| 413 | Request body too large |
| 415 | Unsupported media type |
| 422 | Validation failed |
| 429 | Too many requests |
| 500 | Internal server error |
| 503 | Service unavailable |

These status codes are supported by the API response
infrastructure. Not every endpoint returns every code.

Rate limiting requires further implementation.

## 8. System Endpoints

Total endpoints: 3

| Method | Endpoint | Access |
|---|---|---|
| GET | / | Public |
| GET | /health | Public |
| GET | /csrf-token | Public |

### GET /health

Checks API availability.

### GET /csrf-token

Retrieves a CSRF token associated with the current
session.

The frontend must obtain a token before protected
state-changing requests.

## 9. Authentication and Profile

Total endpoints: 8

| Method | Endpoint | Access |
|---|---|---|
| POST | /auth/register | Guest |
| POST | /auth/login | Guest |
| POST | /auth/logout | Authenticated |
| GET | /auth/me | Authenticated |
| GET | /auth/status | Public |
| GET | /profile | Authenticated |
| PATCH | /profile | Authenticated |
| POST | /auth/change-password | Authenticated |

### Register Account

POST /auth/register

Example request:

```json
{
    "name": "Example User",
    "email": "example@example.com",
    "password": "ExampleSecurePassword2026!",
    "confirm_password": "ExampleSecurePassword2026!"
}
```

Registration creates a standard user account.

Clients cannot assign administrative privileges.

### Login

POST /auth/login

Example request:

```json
{
    "email": "example@example.com",
    "password": "ExampleSecurePassword2026!"
}
```

Successful authentication establishes a session
and returns a refreshed CSRF token.

### Update Profile

PATCH /profile

Supported fields:

- name
- email
- current_password

Changing the email address requires verification
of the current password.

### Change Password

POST /auth/change-password

Required fields:

- current_password
- new_password
- confirm_password

## 10. Recipe Management

Total endpoints: 6

| Method | Endpoint | Access |
|---|---|---|
| GET | /recipes | Public |
| GET | /recipes/{id} | Public |
| GET | /recipes/{id}/ingredients | Public |
| POST | /recipes | Administrator |
| PATCH | /recipes/{id} | Administrator |
| DELETE | /recipes/{id} | Administrator |

### List Recipes

GET /recipes

Example:

    /recipes?page=1&limit=12

### Recipe Details

GET /recipes/{id}

Example:

    /recipes/1

### Recipe Ingredients

GET /recipes/{id}/ingredients

Example:

    /recipes/1/ingredients

### Create Recipe

POST /recipes

Example request:

```json
{
    "title": "Kerala Puttu",
    "description": "Traditional steamed rice flour breakfast.",
    "instructions": "Prepare the flour and steam with coconut.",
    "prep_time": 15,
    "cooking_time": 20,
    "servings": 4,
    "difficulty": "Easy",
    "region": "Kerala",
    "category": "Breakfast",
    "dietary_type": "Vegan",
    "image": null
}
```

Recipe ingredient relationships are managed using
separate endpoints.

### Supported Difficulty Values

- Easy
- Medium
- Hard

### Supported Dietary Values

- Vegetarian
- Non-Vegetarian
- Vegan

## 11. Ingredient Management

Total endpoints: 8

| Method | Endpoint | Access |
|---|---|---|
| GET | /ingredients | Public |
| GET | /ingredients/search | Public |
| GET | /ingredients/categories | Public |
| GET | /ingredients/{id} | Public |
| GET | /ingredients/{id}/recipes | Public |
| POST | /ingredients | Administrator |
| PATCH | /ingredients/{id} | Administrator |
| DELETE | /ingredients/{id} | Administrator |

### Create Ingredient

POST /ingredients

Example request:

```json
{
    "name": "Coconut",
    "malayalam_name": "തേങ്ങ",
    "category": "Fruits",
    "description": "Common ingredient in Kerala cuisine."
}
```

Ingredient names must be unique.

Ingredients used by existing recipes cannot be
deleted through the normal ingredient deletion workflow.

## 12. Recipe Ingredient Management

Total endpoints: 3

| Method | Endpoint | Access |
|---|---|---|
| POST | /recipes/{id}/ingredients | Administrator |
| PATCH | /recipes/{id}/ingredients/{ingredientId} | Administrator |
| DELETE | /recipes/{id}/ingredients/{ingredientId} | Administrator |

### Add Ingredient to Recipe

POST /recipes/{id}/ingredients

Example request:

```json
{
    "ingredient_id": 1,
    "quantity": "1/2",
    "unit": "cup"
}
```

### Update Ingredient Quantity

PATCH /recipes/{id}/ingredients/{ingredientId}

Example request:

```json
{
    "quantity": "1",
    "unit": "cup"
}
```

Duplicate recipe and ingredient relationships
are not permitted.

## 13. Recipe Search and Filtering

Total endpoints: 5

| Method | Endpoint | Access |
|---|---|---|
| GET | /recipes/search | Public |
| GET | /recipes/filters | Public |
| GET | /recipes/categories | Public |
| GET | /recipes/regions | Public |
| GET | /recipes/suggestions | Public |

### Search Parameters

| Parameter | Purpose |
|---|---|
| q | Search keyword |
| category | Recipe category |
| region | Regional filter |
| dietary_type | Dietary classification |
| difficulty | Difficulty filter |
| max_prep_time | Maximum preparation time |
| max_cooking_time | Maximum cooking time |
| max_total_time | Maximum combined duration |
| ingredients | Comma-separated ingredient IDs |
| ingredient_match | all or any |
| min_servings | Minimum servings |
| sort | Result ordering |
| page | Page number |
| limit | Results per page |

### Supported Sort Values

- newest
- oldest
- title_asc
- title_desc
- fastest
- slowest
- prep_time
- cooking_time
- servings

### Search Examples

Search by keyword:

    /recipes/search?q=Puttu

Search vegan breakfast recipes:

    /recipes/search?category=Breakfast&dietary_type=Vegan

Search quick recipes:

    /recipes/search?max_total_time=30&sort=fastest

Search using available ingredients:

    /recipes/search?ingredients=1,2&ingredient_match=all

Search with pagination:

    /recipes/search?page=1&limit=12

## 14. Favourites

Total endpoints: 9

| Method | Endpoint | Access |
|---|---|---|
| GET | /favourites | Authenticated |
| GET | /favourites/ids | Authenticated |
| GET | /favourites/count | Authenticated |
| GET | /favourites/summary | Authenticated |
| GET | /favourites/{recipeId} | Authenticated |
| GET | /favourites/{recipeId}/status | Authenticated |
| POST | /favourites | Authenticated |
| POST | /favourites/toggle | Authenticated |
| DELETE | /favourites/{recipeId} | Authenticated |

### Add Favourite

POST /favourites

```json
{
    "recipe_id": 1
}
```

### Toggle Favourite

POST /favourites/toggle

```json
{
    "recipe_id": 1
}
```

The toggle endpoint adds or removes the recipe
according to its current favourite status.

The authenticated session determines the owner.

Clients must not supply another user's ID.

## 15. Ratings and Reviews

Total endpoints: 14

### Public Endpoints

| Method | Endpoint |
|---|---|
| GET | /recipes/{id}/reviews |
| GET | /recipes/{id}/ratings/statistics |
| GET | /reviews/recent |
| GET | /recipes/highest-rated |
| GET | /recipes/most-rated |
| GET | /recipes/unrated |

### Authenticated Endpoints

| Method | Endpoint |
|---|---|
| POST | /ratings |
| PATCH | /ratings/{id} |
| DELETE | /ratings/{id} |
| GET | /ratings/me |
| GET | /ratings/me/count |
| GET | /recipes/{id}/ratings/me |
| GET | /recipes/{id}/ratings/status |

### Administrator Endpoint

| Method | Endpoint |
|---|---|
| GET | /admin/ratings/statistics |

### Create Rating

POST /ratings

```json
{
    "recipe_id": 1,
    "rating": 5,
    "review": "A delicious traditional breakfast."
}
```

### Update Rating

PATCH /ratings/{id}

```json
{
    "rating": 4,
    "review": "Easy to prepare and tastes great."
}
```

### Rating Rules

- Ratings must be integers between 1 and 5.
- Written reviews are optional.
- Reviews have a maximum length of 2000 characters.
- One rating is permitted per user per recipe.
- Users can modify or delete only their own ratings.

## 16. Community Recipe Submissions

Total endpoints: 12

All endpoints require authentication and
the applicable submission permission.

| Method | Endpoint |
|---|---|
| POST | /submissions |
| GET | /submissions |
| GET | /submissions/pending |
| GET | /submissions/approved |
| GET | /submissions/rejected |
| GET | /submissions/statistics |
| GET | /submissions/dashboard |
| GET | /submissions/{id} |
| PATCH | /submissions/{id} |
| DELETE | /submissions/{id} |
| GET | /submissions/{id}/feedback |
| GET | /submissions/{id}/actions |

### Submit Recipe

POST /submissions

```json
{
    "title": "Traditional Kerala Puttu",
    "description": "A steamed Kerala breakfast.",
    "ingredients": [
        {
            "name": "Rice Flour",
            "quantity": "2",
            "unit": "cups"
        },
        {
            "name": "Coconut",
            "quantity": "1/2",
            "unit": "cup"
        }
    ],
    "instructions": "Prepare the flour and steam with coconut.",
    "prep_time": 15,
    "cooking_time": 20,
    "servings": 4,
    "difficulty": "Easy",
    "region": "Kerala",
    "category": "Breakfast",
    "dietary_type": "Vegan"
}
```

New submissions receive Pending status.

Contributors may edit or withdraw their own
pending submissions.

Administrative moderation fields are controlled
by the server.

## 17. Administrative Moderation

Total endpoints: 12

All endpoints require administrator access
and applicable permissions.

| Method | Endpoint |
|---|---|
| GET | /admin/submissions |
| GET | /admin/submissions/pending |
| GET | /admin/submissions/approved |
| GET | /admin/submissions/rejected |
| GET | /admin/submissions/{id} |
| GET | /admin/submissions/{id}/options |
| GET | /admin/submissions/{id}/approval-preview |
| POST | /admin/submissions/{id}/approve |
| POST | /admin/submissions/{id}/reject |
| GET | /admin/contributors/{id}/submissions |
| GET | /admin/contributors/{id}/summary |
| GET | /admin/contributors/{id}/statistics |

### Preview Approval

GET /admin/submissions/{id}/approval-preview

Provides a read-only preview of publication
requirements and potential conflicts.

### Approve and Publish

POST /admin/submissions/{id}/approve

```json
{
    "allow_new_ingredients": false,
    "allow_duplicate_title": false
}
```

Approval publishes the recipe and records
the administrative review information.

### Reject Submission

POST /admin/submissions/{id}/reject

```json
{
    "rejection_reason": "Please provide more detailed cooking instructions."
}
```

Rejected submissions retain contributor feedback.

Some administrative conflict-handling paths
require additional regression verification.

## 18. Administrative Analytics

Total endpoints: 10

| Method | Endpoint |
|---|---|
| GET | /admin/dashboard |
| GET | /admin/analytics |
| GET | /admin/analytics/moderation-time |
| GET | /admin/analytics/top-contributors |
| GET | /admin/analytics/regions |
| GET | /admin/analytics/categories |
| GET | /admin/analytics/dietary-types |
| GET | /admin/analytics/difficulties |
| GET | /admin/analytics/monthly-trends |
| GET | /admin/analytics/reviewers |

These endpoints provide administrative
statistics and moderation analytics.

All require administrator access.

## 19. Pagination

Endpoints supporting pagination accept:

    page=1
    limit=10

Example:

    /recipes?page=2&limit=12

The standard pagination limit is 100
for endpoints using the shared request helper.

Individual endpoints may enforce different limits.

Typical pagination information includes:

- Current page
- Page size
- Total records
- Total pages
- Next page availability
- Previous page availability

The exact response structure must be checked
against each controller before frontend integration.

## 20. JavaScript Integration

The frontend should use the Fetch API
to communicate with the PHP backend.

### Retrieve Recipes

```javascript
async function getRecipes() {
    const response = await fetch(
        '/api/v1/recipes?page=1&limit=12',
        {
            headers: {
                Accept: 'application/json'
            },
            credentials: 'same-origin'
        }
    );

    const result = await response.json();

    if (!response.ok || !result.success) {
        throw new Error(
            result.message || 'Unable to load recipes.'
        );
    }

    return result.data;
}
```

### Search Recipes

```javascript
async function searchRecipes(keyword) {
    const params = new URLSearchParams({
        q: keyword,
        page: '1',
        limit: '12'
    });

    const response = await fetch(
        `/api/v1/recipes/search?${params}`,
        {
            credentials: 'same-origin'
        }
    );

    const result = await response.json();

    if (!response.ok || !result.success) {
        throw new Error(
            result.message || 'Recipe search failed.'
        );
    }

    return result.data;
}
```

### Toggle Favourite

```javascript
async function toggleFavourite(recipeId, csrfToken) {
    const response = await fetch(
        '/api/v1/favourites/toggle',
        {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken
            },
            body: JSON.stringify({
                recipe_id: recipeId
            })
        }
    );

    const result = await response.json();

    if (!response.ok || !result.success) {
        throw new Error(
            result.message || 'Favourite update failed.'
        );
    }

    return result.data;
}
```

These examples illustrate the intended integration.
They are not a complete frontend API client.

## 21. Security Requirements

- Include session cookies for authenticated requests.
- Include valid CSRF tokens for protected mutations.
- Refresh the CSRF token after authentication changes.
- Never expose database credentials to JavaScript.
- Never trust client-provided user roles.
- Validate all input on the server.
- Render user-generated content safely.
- Use HTTPS in production.
- Do not expose internal exception details.

## 22. Planned API Extensions

The following modules are proposed future extensions
and are not part of the current 90 registered routes:

- AI recipe recommendations
- Ingredient substitutions
- AI cooking conversations
- Personal preferences
- Allergen management
- Pantry management
- Meal planning
- Shopping lists
- Regional culinary heritage
- Recommendation feedback

Endpoint names and request contracts for these
modules will be defined during implementation.

## 23. Endpoint Summary

| Module | Endpoints |
|---|---:|
| System | 3 |
| Authentication and profile | 8 |
| Recipe management | 6 |
| Ingredient management | 8 |
| Recipe ingredient management | 3 |
| Recipe search | 5 |
| Favourites | 9 |
| Ratings and reviews | 14 |
| Community submissions | 12 |
| Administrative moderation and contributor operations | 12 |
| Administrative analytics | 10 |
| Total | 90 |

## 24. Verification Status

The API route inventory has been verified
to contain 90 registered endpoints.

The recipe submission API regression suite
previously passed 1773 assertions.

The complete cross-module regression suite
requires further verification.

This reference documents the known endpoint
inventory and intended request contracts.

The current route definitions and controller
implementations remain the authoritative
source for exact API behaviour.

## 25. Document Information

Project: Tasteora AI

Document: REST API Reference

Version: 1.0

API version: v1

Status: Active development
