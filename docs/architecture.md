
# Tasteora AI - System Architecture

## 1. Introduction

Tasteora AI is a modular full-stack culinary platform focused on
Kerala food discovery, recipe management, community participation
and artificial intelligence-assisted cooking.

The architecture separates presentation, application logic,
security, data access and intelligent services to improve
maintainability, scalability and extensibility.

## 2. Architectural Approach

The application follows a layered architecture with REST-based
communication between the frontend and backend.

The main architectural layers are:

1. Presentation Layer
2. REST API Layer
3. Security and Middleware Layer
4. Application and Service Layer
5. Data Access Layer
6. Database Layer
7. Artificial Intelligence Layer

The backend layers have been implemented. The modern frontend
and artificial intelligence layers are planned development stages.

## 3. High-Level Architecture

```mermaid
flowchart TD
    U[User Browser]
    F[Frontend Interface - Planned]
    A[REST API]
    R[Request Router]
    S[Security Middleware]
    C[Controllers]
    B[Business Services]
    V[Validators]
    M[Data Models]
    D[(MySQL Database)]
    AI[AI and ML Services - Planned]

    U <--> F
    F <--> A
    A --> R
    R --> S
    S --> C
    C --> B
    B --> V
    B --> M
    M <--> D
    B -.-> AI
```

## 4. Presentation Layer

Status: Planned

Technologies:

- HTML5
- CSS3
- JavaScript
- Bootstrap
- Fetch API

Responsibilities:

- Responsive user interfaces
- Navigation and page rendering
- Recipe discovery
- Search and filtering
- Authentication forms
- User dashboards
- Recipe submissions
- Administrative interfaces
- AI cooking assistant interface
- Loading and error states

The frontend will communicate with the backend using HTTP
requests and JSON responses.

## 5. REST API Layer

Status: Implemented, final regression verification pending

Base URL:

    http://tasteora.local/api/v1

API version:

    v1

Registered routes:

    90

Responsibilities:

- Receive HTTP requests
- Parse request parameters
- Validate JSON request bodies
- Route requests to controllers
- Return standardised JSON responses
- Handle HTTP status codes
- Manage API errors

Core components:

    backend/api/core/Request.php
    backend/api/core/Response.php
    backend/api/core/Router.php
    backend/api/core/ErrorHandler.php
    backend/api/routes/api.php
    public/api/v1/index.php

## 6. Security and Middleware Layer

Status: Implemented, production hardening pending

Responsibilities:

- Session-based authentication
- User identity verification
- Role-based access control
- Ownership verification
- CSRF protection
- Request origin validation
- JSON content-type validation
- Security response headers
- Session expiration
- Permission enforcement

Main components:

    backend/config/session.php
    backend/config/permissions.php
    backend/middleware/AuthMiddleware.php
    backend/api/middleware/CsrfMiddleware.php
    backend/api/middleware/ApiSecurityMiddleware.php

Supported access levels:

- Guest
- Registered User
- Administrator

The backend is responsible for enforcing permissions regardless
of the visibility of frontend controls.

## 7. Controller Layer

Controllers receive validated HTTP requests, coordinate
application operations and return API responses.

Main controllers:

- AuthController
- RecipeController
- IngredientController
- RecipeIngredientController
- RecipeSearchController
- FavouriteController
- RatingReviewController
- RecipeSubmissionController
- AdminModerationController
- AdminAnalyticsController

Location:

    backend/api/controllers/

Controllers should delegate business operations to services
and models rather than duplicating business logic.

## 8. Business Service Layer

Services implement application workflows and business rules.

Main services:

- ProfileService
- PasswordService
- FavouriteService
- RatingReviewService
- RecipeSubmissionService
- RecipeModerationService
- RecipeApprovalService
- RecipeRejectionService
- RecipePublishingService

Location:

    backend/services/

Responsibilities:

- Account management
- Favourite management
- Ratings and reviews
- Recipe submission workflows
- Administrative moderation
- Recipe publication
- Ownership enforcement
- Business rule validation

Database transactions are used for operations that require
multiple related database changes.

## 9. Validation Layer

Validators enforce application data requirements before
database operations are performed.

Main validators:

- UserValidator
- RecipeValidator
- IngredientValidator
- RecipeIngredientValidator
- RecipeSearchValidator
- FavouriteValidator
- RatingReviewValidator
- RecipeSubmissionValidator

Location:

    backend/validators/

Validation responsibilities include:

- Required fields
- Data types
- String lengths
- Numeric ranges
- Allowed enumeration values
- Ingredient list validation
- Unknown field rejection where applicable

## 10. Data Access Layer

Models provide controlled access to the MySQL database.

Main models:

- User
- Recipe
- Ingredient
- RecipeIngredient
- RecipeSearch
- RecipeSearchMetadata
- RecipeSearchSuggestion
- Favourite
- RatingReview
- RatingStatistics
- RecipeSubmission
- SubmissionStatistics

Location:

    backend/models/

Database access uses PHP PDO and prepared SQL statements.

Responsibilities:

- Create records
- Retrieve records
- Update records
- Delete records
- Search and filtering
- Pagination
- Statistical aggregation
- Transaction management

## 11. Database Layer

Database management system:

    MySQL

Database name:

    tasteora_ai

Storage engine:

    InnoDB

Character encoding:

    utf8mb4

Development database inventory:

- 32 tables
- 1403 records
- 64 recipes
- 118 ingredients
- 543 recipe ingredient relationships
- 426 recipe steps
- 183 ingredient aliases
- 30 ingredient substitutions
- 14 regions
- 7 categories

These values represent a development snapshot.

The database contains tables for implemented backend features
and additional tables intended to support future features.

The existence of a table does not necessarily mean that its
corresponding application feature has been implemented.

## 12. Artificial Intelligence Layer

Status: Planned

Proposed technologies:

- Python
- Machine learning libraries
- Natural language processing
- Content-based recommendation algorithms
- Large language model APIs
- Embedding-based semantic retrieval

Planned modules:

### Recipe Recommendation Engine

Recommend recipes using available ingredients, dietary
preferences, cooking time and difficulty.

### Semantic Recipe Search

Allow users to discover recipes using natural language.

### AI Cooking Assistant

Provide interactive cooking guidance grounded in recipe data.

### Ingredient Substitution Engine

Suggest alternative ingredients while considering recipe
requirements, dietary restrictions and potential allergens.

### Personalisation Engine

Use explicit user preferences and feedback to improve
recommendations.

AI-generated responses must be validated where possible and
must not guarantee that a recipe is safe for a user's allergy.

The final AI provider and integration architecture have not
yet been selected.

## 13. API Request Lifecycle

A typical API request follows these stages:

1. The client sends an HTTP request.
2. Apache forwards the API request to the PHP entry point.
3. The application parses the request.
4. API security checks are performed.
5. The router identifies the matching endpoint.
6. CSRF validation is applied when required.
7. The controller enforces applicable access permissions.
8. Input and business rules are validated.
9. Services and models perform the requested operation.
10. The database returns the required information.
11. The API generates a JSON response.
12. The client processes the response.

## 14. User Authentication Workflow

```mermaid
sequenceDiagram
    participant U as User
    participant F as Frontend
    participant A as Auth API
    participant D as Database

    U->>F: Enter email and password
    F->>A: GET /csrf-token
    A-->>F: CSRF token
    F->>A: POST /auth/login
    A->>D: Retrieve account
    D-->>A: Account and password hash
    A->>A: Verify password

    alt Valid credentials
        A->>A: Regenerate session and CSRF token
        A-->>F: User information and new token
        F-->>U: Display authenticated interface
    else Invalid credentials
        A-->>F: Authentication error
        F-->>U: Display error message
    end
```

## 15. Recipe Submission Workflow

```mermaid
flowchart TD
    A[Registered User]
    B[Submit Recipe]
    C[Pending Submission]
    D[Administrator Review]
    E{Moderation Decision}
    F[Approval and Publication]
    G[Rejection with Feedback]
    H[(Published Recipes)]
    I[Contributor Feedback]

    A --> B
    B --> C
    C --> D
    D --> E
    E -->|Approve| F
    E -->|Reject| G
    F --> H
    F --> I
    G --> I
```

Recipe submissions remain separate from published recipes
until they are approved and published by an administrator.

## 16. Deployment Architecture

Current environment:

- Windows development workstation
- WampServer
- Apache web server
- PHP runtime
- MySQL database
- Local virtual host

Public application directory:

    public/

Application URL:

    http://tasteora.local

Private backend configuration and database files are located
outside the public document root.

Production deployment will require:

- HTTPS
- Production database credentials
- Environment-specific configuration
- Rate limiting
- Monitoring and logging
- Secure secret management
- Backup automation
- Additional security testing

## 17. Backup and Recovery

The development database has been exported to a private SQL
backup outside the Git repository.

A separate recovery database was used to test restoration.

Verified results:

- All 32 tables recovered
- All 1403 records recovered
- Matching record fingerprints across all tables

Outstanding verification:

- 30 schema fingerprint comparisons require investigation
- Complete backend regression verification remains pending

The application database must not be replaced with the
recovery database without additional verification.

## 18. Architectural Design Principles

- Separation of concerns
- Modular development
- Reusable application components
- Server-side access control
- Secure database access
- Consistent API responses
- Maintainable code structure
- Incremental feature development
- Testable application workflows
- Protection of private credentials

## 19. Future Architectural Improvements

- Responsive frontend component system
- Dedicated recommendation service
- AI provider abstraction
- Background task processing
- Application caching
- Database query optimisation
- Centralised application logging
- Automated continuous integration
- Production deployment pipeline

These improvements will be evaluated as the project develops.

## 20. Document Status

Document version: 1.0

Project: Tasteora AI

Status: Active development

This document describes the implemented backend architecture
and the proposed architecture for future development stages.
