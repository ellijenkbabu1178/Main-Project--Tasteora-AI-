
# Tasteora AI - Database Documentation

## 1. Introduction

The Tasteora AI database provides persistent storage for
recipe management, user accounts, ingredients, community
participation, administrative operations and future
artificial intelligence features.

The database uses MySQL and a relational data model.

## 2. Database Configuration

| Property | Value |
|---|---|
| Database name | tasteora_ai |
| Database management system | MySQL |
| Development MySQL version | 9.7.4 |
| Storage engine | InnoDB |
| Character encoding | utf8mb4 |
| Default collation | utf8mb4_unicode_ci |
| Database access | PHP PDO |
| Total tables | 32 |
| Development records | 1403 |

Database connection settings are stored in a private
configuration file outside the public document root.

    backend/config/database.local.php

The configuration file must not be committed to GitHub.

## 3. Database Design Objectives

- Maintain data consistency
- Reduce unnecessary data duplication
- Enforce relational integrity
- Support efficient recipe discovery
- Support secure user management
- Support community participation
- Enable future AI integration
- Support regional culinary information
- Maintain extensibility

## 4. Complete Database Inventory

The following groups represent logical application modules.
Some tables support features that are not yet implemented
in the application.

### 4.1 User Management

| Table | Purpose | Records |
|---|---|---:|
| users | User accounts | 3 |
| user_preferences | Personal preferences | 0 |
| user_allergens | Allergen preferences | 0 |
| login_attempts | Login activity tracking | 0 |
| password_reset_tokens | Password recovery support | 0 |

### 4.2 Recipe Management

| Table | Purpose | Records |
|---|---|---:|
| recipes | Published recipes | 64 |
| recipe_ingredients | Recipe ingredient relationships | 543 |
| recipe_steps | Structured cooking instructions | 426 |
| recipe_images | Recipe image information | 0 |
| recipe_views | Recipe viewing activity | 0 |
| categories | Recipe categories | 7 |
| regions | Kerala regional information | 14 |

### 4.3 Ingredient Intelligence

| Table | Purpose | Records |
|---|---|---:|
| ingredients | Ingredient information | 118 |
| ingredient_aliases | Alternative ingredient names | 183 |
| ingredient_substitutions | Ingredient alternatives | 30 |
| pantry_items | User ingredient inventory | 0 |

### 4.4 Community and Moderation

| Table | Purpose | Records |
|---|---|---:|
| favourites | Saved recipes | 0 |
| ratings_reviews | Ratings and written reviews | 0 |
| recipe_submissions | Community recipe submissions | 0 |
| moderation_history | Moderation activity | 0 |
| content_reports | Reported content | 0 |

### 4.5 Personal Planning

| Table | Purpose | Records |
|---|---|---:|
| meal_plans | Personal meal plans | 0 |
| meal_plan_items | Individual meal plan entries | 0 |
| shopping_lists | Personal shopping lists | 0 |
| shopping_list_items | Shopping list entries | 0 |
| notifications | User notifications | 0 |

### 4.6 Artificial Intelligence

| Table | Purpose | Records |
|---|---|---:|
| chat_sessions | AI conversation sessions | 0 |
| chat_messages | AI conversation messages | 0 |
| recommendation_feedback | Recommendation feedback | 0 |

### 4.7 System Management

| Table | Purpose | Records |
|---|---|---:|
| application_settings | Application configuration | 10 |
| audit_logs | Application audit information | 0 |
| schema_migrations | Database migration tracking | 5 |

## 5. Core Database Tables

The following seven tables support the original
implemented backend modules.

### 5.1 Users

Purpose:

Store registered user accounts and access roles.

| Column | Description |
|---|---|
| id | Primary identifier |
| name | User display name |
| email | Unique email address |
| password | Secure password hash |
| role | User or administrator |
| created_at | Account creation timestamp |

Security requirements:

- Passwords must be hashed.
- Password hashes must not appear in API responses.
- Email addresses must be unique.
- Administrative privileges must be controlled by the server.

### 5.2 Recipes

Purpose:

Store published recipe information.

| Column | Description |
|---|---|
| id | Primary identifier |
| title | Recipe name |
| description | Recipe description |
| instructions | Cooking instructions |
| prep_time | Preparation duration in minutes |
| cooking_time | Cooking duration in minutes |
| servings | Number of servings |
| difficulty | Easy, Medium or Hard |
| region | Regional information |
| category | Recipe category |
| dietary_type | Dietary classification |
| image | Recipe image reference |
| created_by | Recipe contributor |
| created_at | Creation timestamp |
| updated_at | Last update timestamp |

Supported dietary classifications:

- Vegetarian
- Non-Vegetarian
- Vegan

Preparation time and cooking time are stored separately.

### 5.3 Ingredients

Purpose:

Maintain reusable ingredient information.

| Column | Description |
|---|---|
| id | Primary identifier |
| name | Unique ingredient name |
| malayalam_name | Malayalam ingredient name |
| category | Ingredient classification |
| description | Ingredient information |

Ingredient names can be reused across multiple recipes.

### 5.4 Recipe Ingredients

Purpose:

Implement the many-to-many relationship between
recipes and ingredients.

| Column | Description |
|---|---|
| id | Primary identifier |
| recipe_id | Related recipe |
| ingredient_id | Related ingredient |
| quantity | Ingredient quantity |
| unit | Measurement unit |

The recipe and ingredient combination must be unique.

Quantities are stored as text to support values such
as fractions and descriptive quantities.

### 5.5 Favourites

Purpose:

Store recipes saved by registered users.

| Column | Description |
|---|---|
| id | Primary identifier |
| user_id | Account identifier |
| recipe_id | Saved recipe identifier |
| created_at | Date saved |

A user cannot save the same recipe more than once.

### 5.6 Ratings and Reviews

Purpose:

Store user ratings and optional written reviews.

| Column | Description |
|---|---|
| id | Primary identifier |
| user_id | Reviewer identifier |
| recipe_id | Reviewed recipe |
| rating | Integer rating from 1 to 5 |
| review | Optional written review |
| created_at | Creation timestamp |
| updated_at | Last update timestamp |

Business rules:

- One rating per user per recipe.
- Ratings must be between 1 and 5.
- Users may update or remove their own reviews.
- Average ratings are calculated from stored ratings.

### 5.7 Recipe Submissions

Purpose:

Store community recipes awaiting administrative review.

| Column | Description |
|---|---|
| id | Primary identifier |
| user_id | Contributor identifier |
| title | Submitted recipe name |
| description | Recipe description |
| ingredients | Structured ingredient information |
| instructions | Cooking instructions |
| prep_time | Preparation duration |
| cooking_time | Cooking duration |
| servings | Number of servings |
| difficulty | Difficulty classification |
| region | Regional information |
| category | Recipe category |
| dietary_type | Dietary classification |
| image | Image reference |
| status | Moderation status |
| reviewed_by | Reviewing administrator |
| reviewed_at | Review timestamp |
| rejection_reason | Administrative feedback |
| published_recipe_id | Published recipe reference |
| submitted_at | Submission timestamp |

Supported moderation statuses:

- Pending
- Approved
- Rejected

The listed fields describe the original core schema.
The current SQL schema remains the authoritative source
for exact column definitions and any later additions.

## 6. Core Entity Relationship Diagram

```mermaid
erDiagram
    USERS ||--o{ FAVOURITES : saves
    RECIPES ||--o{ FAVOURITES : receives

    USERS ||--o{ RATINGS_REVIEWS : writes
    RECIPES ||--o{ RATINGS_REVIEWS : receives

    RECIPES ||--o{ RECIPE_INGREDIENTS : contains
    INGREDIENTS ||--o{ RECIPE_INGREDIENTS : used_in

    USERS ||--o{ RECIPE_SUBMISSIONS : submits
    USERS o|--o{ RECIPE_SUBMISSIONS : reviews

    USERS o|--o{ RECIPES : contributes
    RECIPES o|--o{ RECIPE_SUBMISSIONS : publication_reference
```

This diagram represents the seven original core tables.
The remaining 25 tables require an extended schema
relationship audit before a complete physical ERD
can be documented accurately.

## 7. Database Relationships

| Parent | Child | Relationship |
|---|---|---|
| users | favourites | One-to-many |
| recipes | favourites | One-to-many |
| users | ratings_reviews | One-to-many |
| recipes | ratings_reviews | One-to-many |
| recipes | recipe_ingredients | One-to-many |
| ingredients | recipe_ingredients | One-to-many |
| users | recipe_submissions | One-to-many |
| users | recipes | Optional contributor |
| users | recipe_submissions | Optional reviewer |
| recipes | recipe_submissions | Optional publication reference |

The recipe_ingredients table resolves the many-to-many
relationship between recipes and ingredients.

## 8. Database Integrity

The original core schema includes:

- Primary key constraints
- Foreign key constraints
- Unique constraints
- Rating range check constraint
- Required field constraints
- Enumeration constraints

Application validators provide additional validation
before database operations.

### Unique Constraints

Examples:

- users.email
- ingredients.name
- recipe_ingredients recipe and ingredient combination
- favourites user and recipe combination
- ratings_reviews user and recipe combination

### Referential Integrity

The original core foreign keys use cascading deletion
for dependent relationships where appropriate.

Optional contributor, reviewer and publication references
use nullable foreign keys.

The complete extended database constraint inventory
must be verified separately.

## 9. Database Normalisation

The original relational schema separates users,
recipes, ingredients and community interactions.

Reusable ingredient information is stored separately
from recipe-specific ingredient quantities.

Relationship tables reduce unnecessary duplication.

Some fields, such as recipe instructions and submitted
ingredient information, intentionally contain structured
or descriptive text.

Full third normal form compliance across all 32 tables
has not yet been independently established.

## 10. Database Indexing

Primary keys and unique constraints support efficient
record identification and integrity enforcement.

Foreign key indexes support relational queries.

Additional indexing may be considered for:

- Recipe title searches
- Category filtering
- Regional filtering
- Dietary filtering
- Difficulty filtering
- Cooking time filtering
- Ingredient-based recommendations
- User-specific activity queries

Additional indexes must be evaluated using actual
query execution plans before deployment.

## 11. AI and Machine Learning Data Support

### Ingredient-Based Recommendations

Relevant tables:

- recipes
- ingredients
- recipe_ingredients
- ingredient_aliases
- pantry_items
- user_preferences

These tables provide a foundation for comparing
available ingredients with recipe requirements.

### Ingredient Substitution

Relevant tables:

- ingredients
- ingredient_aliases
- ingredient_substitutions
- user_allergens
- user_preferences

The database contains 30 ingredient substitution records.

Substitution suggestions require contextual validation.
Stored substitutions must not be treated as a guarantee
of allergen safety.

### AI Cooking Assistant

Relevant tables:

- recipes
- recipe_steps
- recipe_ingredients
- chat_sessions
- chat_messages

The database contains 426 structured recipe steps.

The planned assistant can use these records as grounding
information for cooking-related responses.

### Recommendation Feedback

Relevant tables:

- recommendation_feedback
- favourites
- ratings_reviews
- user_preferences

Future recommendation algorithms may use explicit
preferences and feedback to improve personalisation.

These AI integrations are planned and are not yet
confirmed as implemented application features.

## 12. Regional Culinary Heritage

The regions table contains 14 records.

Regional information can support future features such as:

- District-based recipe discovery
- Regional food exploration
- Traditional Kerala cuisine
- Regional recipe variations
- Interactive culinary heritage maps

## 13. Database Access Security

The application uses a restricted MySQL account.

Application database permissions:

- SELECT
- INSERT
- UPDATE
- DELETE

Administrative database credentials must not be used
for normal application requests.

Additional security measures:

- Prepared statements
- Input validation
- Server-side permission checks
- Secure password hashing
- Transaction-based operations
- Private configuration files

## 14. Database Files

Schema:

    database/tasteora.sql

Datasets:

    database/datasets/ingredients.json
    database/datasets/recipes.json

Seeders:

    database/seeders/seed-ingredients.php
    database/seeders/seed-recipes.php
    database/seeders/seed-all.php

The original seed datasets may not reproduce all
records currently present in the extended database.

The schema export must be checked against the current
32-table database before distribution.

## 15. Backup and Recovery

Original database:

    tasteora_ai

Recovery database:

    tasteora_ai_restore_test

The full SQL backup is stored outside the Git repository.

Backup verification includes:

- SHA-256 file checksum
- Database availability
- Table inventory
- Record counts
- Record content fingerprints
- Schema fingerprints

### Latest Recovery Results

| Verification | Result |
|---|---|
| Original tables | 32 |
| Restored tables | 32 |
| Original records | 1403 |
| Restored records | 1403 |
| Record content comparisons | 32 passed |
| Schema comparisons | 2 passed |
| Total verification tests | 101 |
| Passed tests | 71 |
| Failed tests | 30 |

The database restoration successfully recovered all
record contents according to the verification script.

The remaining schema fingerprint differences require
further investigation.

Private backups must not be committed to GitHub.

## 16. Database Development Roadmap

- Complete extended schema verification
- Verify the distributed schema export
- Document all extended foreign key relationships
- Review database indexing
- Implement personal preference workflows
- Implement pantry management
- Implement meal planning
- Implement shopping lists
- Integrate recommendation feedback
- Integrate AI conversation storage
- Implement production backup automation

## 17. Document Information

Project: Tasteora AI

Document: Database Documentation

Version: 1.0

Status: Active development

Database statistics represent the verified development
snapshot and may change during future development.