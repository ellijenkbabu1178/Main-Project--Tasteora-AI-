
# Tasteora AI - Security Documentation

## 1. Introduction

This document describes the security architecture,
implemented security controls and future security
requirements of Tasteora AI.

The application follows a defence-in-depth approach
to protect user accounts, application resources,
database records and future AI services.

The current application is intended for local development
and requires further security hardening before production.

## 2. Security Objectives

The primary security objectives are:

- Confidentiality of user information
- Integrity of application records
- Availability of application services
- Secure user authentication
- Controlled access to resources
- Protection against unauthorised modification
- Secure database communication
- Protection of application credentials
- Safe integration of artificial intelligence

## 3. Security Architecture

The application implements security controls across
multiple architectural layers:

1. Web server security
2. API security middleware
3. Authentication
4. Authorisation
5. Application validation
6. Database security
7. Configuration protection
8. Future AI security

Security controls must be enforced on the backend.

Frontend controls alone must never be considered
sufficient protection.

## 4. Authentication

Tasteora AI uses PHP session-based authentication.

Main components:

    backend/models/User.php
    backend/validators/UserValidator.php
    backend/config/session.php
    backend/middleware/AuthMiddleware.php
    backend/api/controllers/AuthController.php

Authentication operations include:

- Account registration
- User login
- User logout
- Session verification
- Account information retrieval
- Password changes

The application retrieves the current user identity
from the authenticated server-side session.

Clients cannot establish their identity by supplying
an arbitrary user ID.

## 5. Password Security

User passwords are hashed using PHP password
hashing functions with bcrypt.

Security requirements:

- Never store plaintext passwords.
- Never return password hashes through API responses.
- Verify passwords using password_verify().
- Rehash passwords when required.
- Reject invalid password values.
- Require current password verification for sensitive
  account changes.

### Current Password Policy

- Minimum length: 15 characters
- Maximum length: 72 bytes
- Valid UTF-8 input required
- Null bytes are not permitted
- Whitespace-only passwords are not permitted

The maximum byte length reflects bcrypt limitations.

Password confirmation is required during registration
and password changes.

Passwords must not appear in application logs,
documentation or version control.

## 6. Session Security

Session configuration:

    backend/config/session.php

Current session cookie name:

    TASTEORA_SESSION

Implemented session controls include:

- Server-side session storage
- Session ID regeneration during authentication
- Strict session mode
- Cookie-based session identifiers
- HttpOnly session cookies
- SameSite=Lax cookie configuration
- Secure cookies when HTTPS is detected
- Session expiration
- Session destruction during logout

### Session Time Limits

| Property | Duration |
|---|---|
| Idle timeout | 30 minutes |
| Absolute session lifetime | 8 hours |

Expired sessions must not permit access
to protected application resources.

Production deployment requires HTTPS and
appropriate secure cookie configuration.

Revocation of all other active sessions following
a password change requires further implementation.

## 7. Role-Based Access Control

The application implements role-based access control.

Main configuration:

    backend/config/permissions.php

Supported roles:

- Guest
- Registered User
- Administrator

Guest is an unauthenticated access level rather
than a stored registered account role.

### Guest Permissions

Guests can access public features such as:

- Recipe browsing
- Recipe searching
- Ingredient discovery

Permission definitions also anticipate future
recommendation and regional heritage features.

### Registered User Permissions

Registered users can access:

- Personal profile management
- Password changes
- Favourite management
- Ratings and reviews
- Community recipe submissions

Future permissions include AI conversation access.

### Administrator Permissions

Administrators can access:

- Published recipe management
- Ingredient management
- Recipe submission moderation
- Recipe approval
- Recipe rejection
- Administrative analytics

Some defined permissions may anticipate future
administrative functionality.

The backend must verify the applicable permissions
before executing protected operations.

## 8. Ownership Verification

Resource ownership is verified using the
authenticated user's identity.

Ownership checks apply to:

- Personal favourites
- Personal ratings
- Written reviews
- Recipe submissions
- Account information

Users must not be able to modify another user's
resources by changing an identifier in a request.

Administrative access must not automatically bypass
personal resource ownership restrictions unless
explicitly required by an authorised workflow.

This reduces the risk of insecure direct object
references and broken object-level authorisation.

## 9. CSRF Protection

Cross-Site Request Forgery protection is implemented
through a session-associated CSRF token.

Main component:

    backend/api/middleware/CsrfMiddleware.php

Token generation uses cryptographically secure
random bytes.

Current token format:

- 32 random bytes
- Hexadecimal encoding
- 64 hexadecimal characters

Clients obtain a token using:

    GET /api/v1/csrf-token

Protected state-changing requests include:

    X-CSRF-Token: <current-token>

CSRF protection applies to applicable unsafe
HTTP methods, including:

- POST
- PATCH
- PUT
- DELETE

Authentication operations may rotate the token.

The frontend must use the refreshed token after
login and other applicable session changes.

Missing or invalid tokens must result in
request rejection.

CSRF tokens must not be included in URLs.

## 10. API Security Middleware

Main component:

    backend/api/middleware/ApiSecurityMiddleware.php

Responsibilities include:

- Request origin validation
- Request content-type validation
- Method override rejection
- Security response headers
- Protection against inappropriate cross-origin requests

Current development origin:

    http://tasteora.local

Production origins must be configured according
to the actual deployment environment.

The development origin configuration must not
be reused blindly in production.

## 11. HTTP Security Headers

The API applies security headers intended
to reduce common browser-based risks.

Implemented API header controls include:

- X-Content-Type-Options
- X-Frame-Options
- Referrer-Policy
- Cache-Control
- Cross-Origin-Resource-Policy
- Content-Security-Policy

The API Content Security Policy is intended
for JSON responses.

The future HTML frontend will require its own
appropriate Content Security Policy.

Production HTTPS deployment should evaluate
HTTP Strict Transport Security.

## 12. Input Validation

Input validation is performed before
application operations and database writes.

Main validator components:

- UserValidator
- RecipeValidator
- IngredientValidator
- RecipeIngredientValidator
- RecipeSearchValidator
- FavouriteValidator
- RatingReviewValidator
- RecipeSubmissionValidator

Validation controls include:

- Required field checks
- Data type validation
- String length limits
- Numeric range validation
- Allowed enumeration values
- Positive identifier validation
- Structured ingredient validation
- Unknown field rejection where applicable
- Duplicate relationship prevention

The server must not rely on HTML form
validation as its only validation mechanism.

## 13. SQL Injection Protection

The application uses PHP PDO for database access.

Main configuration:

    backend/config/database.php

Prepared statements are used for database
operations involving user-supplied values.

Example:

```php
$stmt = $pdo->prepare(
    'SELECT id, title FROM recipes WHERE id = :id'
);

$stmt->execute([
    'id' => $recipeId
]);
```

User input must not be concatenated directly
into SQL statements.

Dynamic SQL identifiers and sorting expressions
must use explicit allowlists.

Search wildcard characters must be handled
appropriately when constructing LIKE queries.

## 14. Database Security

The application uses a restricted database account.

Database account:

    tasteora_app

Assigned permissions:

- SELECT
- INSERT
- UPDATE
- DELETE

The normal application account does not require:

- CREATE
- DROP
- ALTER
- GRANT

Administrative database credentials are reserved
for authorised database administration tasks.

The principle of least privilege must be maintained.

## 15. Database Integrity

Database integrity controls include:

- Primary keys
- Foreign keys
- Unique constraints
- Check constraints
- Required fields
- Transactions

Transactions are used for operations requiring
multiple related database changes.

Examples include:

- Recipe publication
- Recipe moderation
- Favourite toggling
- Controlled ingredient deletion

Transactions should be rolled back when an
operation cannot be completed successfully.

Concurrent operation behaviour requires
additional verification.

## 16. Cross-Site Scripting Protection

The future frontend must safely render
user-generated and database-provided content.

Potentially untrusted content includes:

- User names
- Recipe titles
- Recipe descriptions
- Cooking instructions
- Written reviews
- Community submissions
- AI-generated responses

Use safe DOM APIs when rendering plain text.

Example:

```javascript
const title = document.createElement('h3');

title.textContent = recipe.title;
```

Avoid inserting untrusted content directly
through innerHTML.

If rich HTML content is required, use a
reviewed sanitisation approach.

PHP-rendered HTML must use appropriate
context-specific output escaping.

Frontend XSS protection requires verification
during interface development.

## 17. File and Directory Security

Only the public directory is exposed
through the Apache document root.

Public directory:

    public/

Private directories include:

    backend/
    database/
    tests/
    docs/

Sensitive configuration files must remain
outside the public document root.

The Apache development configuration restricts
access to local clients.

The production configuration will require
a separate security review.

## 18. Configuration and Secret Management

Private database configuration:

    backend/config/database.local.php

Potential future secret locations include:

    .env
    backend/config/secrets.php
    ai/secrets.json

Sensitive files must be excluded from Git.

Never commit:

- Database passwords
- AI provider API keys
- Access tokens
- Private database backups
- Session information
- Personal user records
- Production configuration secrets

Git exclusion rules do not remove sensitive
files that have already been committed.

If a credential is exposed, rotate it and
review the repository history.

## 19. API Error Handling

Main component:

    backend/api/core/ErrorHandler.php

The API uses centralised exception handling.

Public error responses should not disclose:

- Database credentials
- SQL query details
- Internal file paths
- Stack traces
- Sensitive configuration values

Unexpected exceptions are handled using
generic public error responses.

Internal logs should contain sufficient
diagnostic information without exposing secrets.

## 20. Request Size Protection

The shared API request component applies
a maximum request body size.

Current application-level limit:

    1 MB

Oversized requests should be rejected.

Future image uploads will require separate
file size limits and validation controls.

Apache and PHP request limits must also
be configured appropriately.

## 21. File Upload Security

Status: Planned

The current recipe image fields primarily
represent image references or filenames.

A complete image upload workflow requires:

- File size restrictions
- MIME type verification
- File extension allowlists
- Actual image content validation
- Random server-generated filenames
- Path traversal protection
- Non-executable storage
- Authorisation checks
- Image metadata handling

User-supplied filenames must not be trusted
as filesystem paths.

## 22. Administrative Security

Administrative operations require:

- Valid authentication
- Administrator role
- Applicable permissions
- CSRF protection for state-changing requests
- Input validation

Administrative moderation must use the
server-verified reviewer identity.

Clients cannot assign their own administrative
role or moderation status.

Recipe approval and publication should remain
transactional operations.

Administrative audit logging requires
further integration and verification.

## 23. Rate Limiting and Abuse Prevention

Status: Pending

Future rate limiting should protect:

- Registration
- Login
- Password recovery
- Recipe submissions
- Written reviews
- AI conversation requests
- Recommendation requests

Potential controls include:

- Per-account request limits
- Appropriate per-IP limits
- Progressive login delays
- Temporary throttling
- AI usage quotas
- Request monitoring

Rate limiting should avoid unnecessary
denial of service to legitimate users.

The existence of a login_attempts table
does not establish that rate limiting
has already been implemented.

## 24. Artificial Intelligence Security

Status: Planned

Future AI integration introduces additional
security and privacy risks.

### Prompt Injection Protection

Recipe descriptions, user submissions and
retrieved content must be treated as untrusted data.

Retrieved content must not override
application-level security instructions.

### AI Provider Credential Protection

AI API keys must remain on the backend.

They must never be exposed through:

- JavaScript source code
- HTML documents
- Browser storage
- Public API responses
- GitHub repositories

### AI Output Validation

AI-generated content must be treated
as untrusted output.

Validate structured AI responses before
using them in application workflows.

### AI Access Control

AI services must not receive unrestricted
database or administrative access.

Use narrowly scoped application services
for permitted operations.

### AI Cost and Abuse Controls

Implement:

- Request quotas
- Token limits
- Request timeouts
- Input length restrictions
- Usage monitoring
- Appropriate abuse prevention

### AI Privacy

Only necessary information should be sent
to external AI providers.

Users should be informed about relevant
data processing and retention practices.

### Food and Allergen Safety

AI-generated recommendations must not
guarantee that food is allergen-free.

Ingredient substitutions require careful
consideration of:

- Allergens
- Dietary restrictions
- Ingredient composition
- Cross-contamination risks
- Food preparation safety

AI-generated cooking instructions must
not replace appropriate food safety guidance.

## 25. Security Threat Model

| Threat | Current or Proposed Control |
|---|---|
| SQL injection | Prepared statements |
| CSRF | Session-associated CSRF tokens |
| Broken access control | Role and ownership verification |
| Session fixation | Session ID regeneration |
| Password exposure | bcrypt password hashing |
| Credential leakage | Private configuration and Git exclusions |
| Mass assignment | Allowed-field validation |
| Malformed requests | Request validation |
| Oversized requests | Request body limits |
| Information disclosure | Centralised error handling |
| Cross-site scripting | Safe frontend rendering, pending verification |
| Brute-force attacks | Rate limiting, pending |
| Malicious file uploads | Upload validation, planned |
| Prompt injection | AI security controls, planned |
| AI data leakage | Scoped AI data access, planned |
| AI resource abuse | Usage quotas, planned |

The threat model must be reviewed when
new application features are introduced.

## 26. Database Backup Security

Database backups may contain sensitive
application information.

Backups must be:

- Stored outside the public document root
- Stored outside the Git repository
- Accessible only to authorised individuals
- Verified using checksums
- Tested through isolated restoration

Production backups should use appropriate
encryption and retention policies.

The current development SQL backup is
not confirmed to be encrypted.

Recovery verification confirmed matching
record contents across 32 tables.

Thirty schema fingerprint differences
remain under investigation.

## 27. Security Testing

The project includes security-related
validation and regression tests.

Relevant test files include:

    tests/run-auth-tests.php
    tests/run-backend-security-tests.php
    tests/api/test-backend-access-security.php
    tests/api/test-backend-session-security.php
    tests/api/test-backend-input-security.php
    tests/api/test-backend-rbac-security.php
    tests/api/test-backend-file-security.php

Security testing should cover:

- Unauthenticated access
- Unauthorised administrative access
- Resource ownership
- Missing CSRF tokens
- Invalid CSRF tokens
- Invalid input
- Session expiration
- Protected configuration files
- Malformed requests
- Unexpected application errors

Complete security regression results
remain subject to final verification.

## 28. Security Incident Response

Proposed response process:

1. Identify the affected application component.
2. Restrict affected access where necessary.
3. Preserve relevant diagnostic information.
4. Investigate the root cause.
5. Rotate exposed credentials.
6. Correct the security weakness.
7. Restore affected data if required.
8. Execute relevant regression tests.
9. Document the incident and corrective actions.

Production incident response procedures
require further development.

## 29. Production Security Checklist

- [ ] HTTPS configured
- [ ] Secure session cookies verified
- [ ] Production origins configured
- [ ] Login rate limiting implemented
- [ ] Email verification implemented
- [ ] Secure password recovery implemented
- [ ] Frontend XSS protection verified
- [ ] Frontend Content Security Policy configured
- [ ] File upload security verified
- [ ] Administrative audit logging implemented
- [ ] Sensitive files excluded from Git
- [ ] Development accounts removed
- [ ] Database privileges reviewed
- [ ] Database backups encrypted
- [ ] Database recovery fully verified
- [ ] Complete security regression passed
- [ ] AI provider credentials protected
- [ ] AI prompt injection controls evaluated
- [ ] AI usage quotas implemented
- [ ] Privacy and retention requirements reviewed
- [ ] Production monitoring configured

## 30. Security Limitations

The current application is under active development.

Implemented security controls do not constitute
a guarantee that the application is secure.

The project has not completed an independent
penetration test or comprehensive production
security assessment.

Outstanding security and regression requirements
must be addressed before public deployment.

## 31. Document Information

Project: Tasteora AI

Document: Security Documentation

Version: 1.0

Status: Active development

This document must be updated when new features,
security controls or deployment environments
are introduced.
