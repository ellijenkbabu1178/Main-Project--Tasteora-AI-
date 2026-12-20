
# Tasteora AI - Favourites REST API

## Overview

The Favourites REST API allows authenticated users
to save, retrieve, remove and toggle favourite recipes.

Each favourite belongs to the authenticated user.
Administrators also manage only their own collections
through these endpoints.

## Base URL

http://tasteora.local/api/v1

## Authentication

Session-based authentication is required.

Permission:

favourite.manage

POST and DELETE requests require a valid CSRF token.

Header:

X-CSRF-Token: <token>

## Endpoints

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | /favourites | Retrieve saved recipes |
| GET | /favourites/ids | Retrieve saved recipe IDs |
| GET | /favourites/count | Retrieve favourite count |
| GET | /favourites/summary | Retrieve collection summary |
| GET | /favourites/{recipeId} | Retrieve saved recipe details |
| GET | /favourites/{recipeId}/status | Check favourite status |
| POST | /favourites | Save a recipe |
| POST | /favourites/toggle | Toggle favourite status |
| DELETE | /favourites/{recipeId} | Remove saved recipe |

## Add Favourite

POST /favourites

Content-Type: application/json

Request:

{
    "recipe_id": 1
}

Example successful response data:

{
    "action": "added",
    "is_favourite": true,
    "favourite_id": 1,
    "recipe_id": 1,
    "message": "Recipe added to favourites.",
    "total_favourites": 1
}

## Toggle Favourite

POST /favourites/toggle

Request:

{
    "recipe_id": 1
}

The endpoint adds the recipe when it is not saved,
or removes it when it is already saved.

## Favourite Status

GET /favourites/1/status

Example response data:

{
    "recipe_id": 1,
    "is_favourite": true
}

## Favourite Count

GET /favourites/count

Example response data:

{
    "total_favourites": 1
}

## Remove Favourite

DELETE /favourites/1

Repeated removal requests are designed to be
idempotent.

## HTTP Status Codes

- 200: Successful request
- 400: Invalid request
- 401: Authentication required
- 403: Forbidden or invalid CSRF token
- 404: Recipe or favourite not found
- 405: Unsupported HTTP method
- 415: Unsupported media type
- 422: Validation failure
- 500: Internal server error

## Database Design

Table: favourites

Columns:

- id
- user_id
- recipe_id
- created_at

The combination of user_id and recipe_id is unique.

Foreign keys reference the users and recipes tables.

## Security Controls

- Session-based authentication
- Role and permission validation
- CSRF protection
- Same-origin mutation protection
- Server-side ownership enforcement
- Prepared SQL statements
- Input validation
- Duplicate relationship prevention

Client-supplied user IDs are not accepted.

## Regression Testing

Master test runner:

tests/run-favourite-api-tests.php

The runner executes 11 test suites covering:

- Service contract
- Controller validation
- Add favourite
- Remove favourite
- Toggle favourite
- Retrieve favourites
- Favourite summary
- General API routes
- Favourite routes
- Security verification
- HTTP integration

## Implementation Status

Development implementation supplied.

Release readiness requires successful local
regression testing and database verification.

Production HTTPS, concurrency testing and
deployment security review remain separate tasks.
