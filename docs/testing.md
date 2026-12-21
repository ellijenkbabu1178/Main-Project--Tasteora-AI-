
# Tasteora AI - Testing and Quality Assurance

## 1. Introduction

This document describes the testing strategy,
quality assurance procedures, regression testing
and database recovery processes for Tasteora AI.

The objective is to improve application reliability,
security, maintainability and data integrity throughout
the software development lifecycle.

## 2. Testing Objectives

- Verify individual application components.
- Validate business rules.
- Verify REST API behaviour.
- Prevent unauthorised access.
- Protect database integrity.
- Identify application defects.
- Prevent regression of existing functionality.
- Verify database backup and recovery.
- Support future frontend and AI development.

## 3. Testing Environment

| Component | Environment |
|---|---|
| Operating system | Windows 11 |
| Web server | Apache |
| Local server platform | WampServer |
| Backend language | PHP |
| Database | MySQL |
| API format | JSON |
| Development environment | Visual Studio Code |
| Version control | Git and GitHub |
| Application URL | http://tasteora.local |
| API base URL | http://tasteora.local/api/v1 |

The current testing environment is intended
for local software development.

A separate isolated testing environment is
recommended before production deployment.

## 4. Testing Strategy

The project uses multiple levels of testing:

1. Unit testing
2. Model testing
3. Validation testing
4. Service testing
5. API testing
6. Integration testing
7. Security testing
8. Database integrity testing
9. Backup and recovery testing
10. Frontend testing
11. AI evaluation

Frontend testing and AI evaluation will be
expanded during subsequent development phases.

## 5. Unit and Model Testing

Unit and model tests verify individual
application components.

Main model areas:

- Users
- Recipes
- Ingredients
- Recipe ingredients
- Recipe search
- Favourites
- Ratings and reviews
- Recipe submissions
- Statistical calculations

Typical operations:

- Create records
- Retrieve records
- Update records
- Delete records
- Search records
- Detect duplicate records
- Handle invalid identifiers
- Handle missing records
- Enforce relationship constraints

## 6. Validation Testing

Validation tests verify that invalid data
is rejected before database operations.

Test categories include:

- Missing required fields
- Empty values
- Invalid data types
- Excessive string lengths
- Invalid numeric values
- Invalid enumeration values
- Invalid identifiers
- Duplicate ingredients
- Unknown request fields
- Invalid rating values
- Invalid email addresses
- Invalid password values

Validation must be performed on the backend
regardless of frontend validation.

## 7. Service Testing

Service tests verify application business rules.

Main service areas:

- Profile management
- Password management
- Favourite management
- Ratings and reviews
- Recipe submissions
- Administrative moderation
- Recipe approval
- Recipe rejection
- Recipe publication

Service testing should verify:

- Authentication requirements
- Permission requirements
- Resource ownership
- State transitions
- Transaction handling
- Duplicate prevention
- Error handling

## 8. REST API Testing

The current API contains 90 registered routes.

API tests evaluate:

- HTTP methods
- Route matching
- Request parameters
- JSON request bodies
- HTTP response codes
- Response structures
- Authentication
- Authorisation
- CSRF protection
- Input validation
- Error responses
- Pagination
- Search and filtering

### API Module Inventory

| Module | Registered Routes |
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
| Administrative operations | 22 |
| Total | 90 |

Route registration does not establish that
every endpoint has passed functional testing.

## 9. Integration Testing

Integration tests verify communication
between multiple application components.

The integration workflows include:

- Authentication
- Recipe discovery
- Favourite management
- Ratings and reviews
- Recipe submission
- Administrative moderation
- Recipe publication

The integration testing infrastructure
includes an HTTP client and assertion helpers.

Main helper:

    tests/helpers/ApiIntegrationClient.php

Integration test directory:

    tests/integration/

Master integration runner:

    tests/run-integration-tests.php

Complete integration regression results
remain subject to final verification.

## 10. Security Testing

Security testing evaluates application
access controls and defensive mechanisms.

Main test categories:

- Unauthenticated access
- Unauthorised access
- Administrator restrictions
- Resource ownership
- Invalid CSRF tokens
- Missing CSRF tokens
- Session management
- Input validation
- Request origin validation
- Protected file access
- Error information disclosure

Security test runner:

    tests/run-backend-security-tests.php

Security test files:

    tests/api/test-backend-access-security.php
    tests/api/test-backend-session-security.php
    tests/api/test-backend-input-security.php
    tests/api/test-backend-rbac-security.php
    tests/api/test-backend-file-security.php

Complete security regression results
have not yet been confirmed.

## 11. Backend Regression Testing

The project includes separate regression
runners for major backend modules.

| Module | Test Runner |
|---|---|
| Authentication | tests/run-auth-tests.php |
| Recipe search | tests/run-recipe-search-tests.php |
| Favourites | tests/run-favourite-api-tests.php |
| Ratings and reviews | tests/run-rating-review-api-tests.php |
| Recipe submissions | tests/run-submission-api-tests.php |
| Administration | tests/run-admin-api-tests.php |

The combined backend regression runner is:

    tests/run-backend-tests.php

The master runner is intended to execute
six module runners containing 73 child suites.

This is the intended suite inventory,
not a confirmed complete passing result.

The combined runner requires further correction
of its test summary parsing and verification logic.

## 12. Running Tests

Before executing tests:

1. Start WampServer.
2. Confirm Apache and MySQL are running.
3. Verify the PHP executable.
4. Verify API availability.
5. Confirm the intended test database.
6. Maintain a private database backup.
7. Review tests that create or delete records.

Example PHP configuration in PowerShell:

```powershell
$php = "C:\wamp64\bin\php\php8.5.13\php.exe"

& $php -v
```

Adjust the PHP executable path as required.

### Authentication Tests

```powershell
& $php "tests\run-auth-tests.php"
```

### Recipe Search Tests

```powershell
& $php "tests\run-recipe-search-tests.php"
```

### Favourite API Tests

```powershell
& $php "tests\run-favourite-api-tests.php"
```

### Ratings and Reviews Tests

```powershell
& $php "tests\run-rating-review-api-tests.php"
```

### Recipe Submission Tests

```powershell
& $php "tests\run-submission-api-tests.php"
```

### Administrative API Tests

```powershell
& $php "tests\run-admin-api-tests.php"
```

### Security Regression

```powershell
& $php "tests\run-backend-security-tests.php"
```

### Integration Regression

```powershell
& $php "tests\run-integration-tests.php"
```

### Combined Backend Regression

```powershell
& $php "tests\run-backend-tests.php"
```

These commands are intended for a reviewed,
isolated development testing environment.

Some tests perform database mutations.

Do not run mutation tests against production
or important user data.

## 13. Test Reporting

Test reports should include:

- Test module
- Execution date
- Total assertions
- Passed assertions
- Failed assertions
- Execution duration
- Error details
- Process exit status
- Database integrity results

Example report generation:

```powershell
$report = Join-Path $env:TEMP "tasteora-test-report.txt"

& $php "tests\run-backend-tests.php" 2>&1 |
    Tee-Object -FilePath $report
```

A test run should not be marked as passed
when its exit status, assertion results or
database integrity checks indicate failure.

Reports must not expose private credentials
or personal information.

## 14. Recorded Verification Results

The following results represent previously
observed development test runs.

| Module | Recorded Result |
|---|---|
| Authentication | 10 of 10 standalone suites passed |
| Recipe search | 14 of 14 suites passed |
| Recipe submission API | 12 of 12 suites passed |
| Recipe submission assertions | 1773 passed |
| Recipe submission failures | 0 |
| Registered API routes | 90 |
| Combined backend regression | Not fully verified |
| Security regression | Final result unconfirmed |
| Integration regression | Final result unconfirmed |

Previous passing results do not guarantee
that later application changes preserve
the same behaviour.

## 15. Database Integrity Testing

Database integrity tests evaluate:

- Table availability
- Record counts
- Primary keys
- Foreign keys
- Unique constraints
- Duplicate relationships
- Orphaned records
- Rating constraints
- Data consistency

Relevant audit files:

    tests/audit-database-integrity.php
    tests/audit-extended-database.php

The original core database contains seven
primary application tables.

The extended database currently contains
32 tables.

The full extended schema requires additional
verification.

## 16. Database Backup Strategy

Database backups protect application records
against accidental deletion, corruption
and development failures.

The current backup strategy uses:

- Full MySQL SQL exports
- Private backup storage
- SHA-256 checksums
- Backup metadata manifests
- Separate recovery databases

Private backups must remain outside the
Git repository and public document root.

Backup files may contain sensitive information
and require appropriate access protection.

## 17. Database Recovery Procedure

The recovery procedure consists of:

1. Locate the verified private backup.
2. Verify its SHA-256 checksum.
3. Review the backup for unsafe database
   selection or database-level operations.
4. Create a separate recovery database.
5. Import the backup into the recovery database.
6. Compare table inventories.
7. Compare record counts.
8. Compare record contents.
9. Compare database schema definitions.
10. Document the verification results.

Original database:

    tasteora_ai

Recovery database:

    tasteora_ai_restore_test

The active application database must not be
overwritten during recovery testing.

## 18. Recovery Verification Script

Recovery verification script:

    tests/verify-database-recovery.ps1

Example execution:

```powershell
$report = Join-Path $env:TEMP "tasteora-database-recovery-verification.txt"

powershell.exe -NoProfile -ExecutionPolicy Bypass `
    -File "tests\verify-database-recovery.ps1" 2>&1 |
    Tee-Object -FilePath $report
```

The script may request the MySQL
administrative account password.

Repeated password prompts are expected
when separate authenticated MySQL commands
are executed.

Passwords must not be embedded in
source code or committed scripts.

## 19. Latest Recovery Verification Results

| Verification | Result |
|---|---:|
| Original database tables | 32 |
| Restored database tables | 32 |
| Original database records | 1403 |
| Restored database records | 1403 |
| Matching table names | 32 |
| Matching record counts | 32 |
| Matching record contents | 32 |
| Matching schema fingerprints | 2 |
| Total assertions | 101 |
| Passed assertions | 71 |
| Failed assertions | 30 |

The database import completed successfully
through phpMyAdmin.

The import executed 318 SQL queries.

All table inventories, record counts and
record content fingerprints matched.

However, 30 schema fingerprint comparisons
failed.

Additional metadata comparisons reported
matching table properties for the displayed
tables.

The exact cause of the schema fingerprint
differences remains unresolved.

The overall recovery verification result
must therefore remain recorded as failed
until the remaining differences are resolved.

## 20. Test Data Management

Tests may create temporary:

- User accounts
- Recipes
- Ingredients
- Favourite records
- Ratings
- Reviews
- Recipe submissions
- Moderation records

Test data must be identifiable and isolated.

Tests should remove temporary records
when execution is complete.

Database snapshots should be compared
before and after applicable test suites.

Auto-increment identifiers may advance
even after temporary records are deleted.

Test cleanup must not delete genuine
application records.

## 21. Frontend Testing Strategy

Status: Planned

Frontend testing will evaluate:

- Responsive page layouts
- Desktop compatibility
- Tablet compatibility
- Mobile compatibility
- Navigation
- Form validation
- Recipe card rendering
- Recipe search
- Search filters
- Pagination
- Authentication interfaces
- User dashboards
- Administrative interfaces
- Loading states
- Error states
- Empty states

Frontend tests must also verify safe
rendering of user-generated content.

## 22. Accessibility Testing

Status: Planned

Accessibility testing will evaluate:

- Keyboard navigation
- Visible focus indicators
- Form labels
- Alternative image descriptions
- Text readability
- Colour contrast
- Semantic HTML
- Accessible error messages
- Screen reader compatibility

WCAG 2.2 Level AA is a proposed
accessibility target.

Compliance has not yet been established.

## 23. Performance Testing

Status: Planned

Performance testing will evaluate:

- API response times
- Database query execution
- Recipe search performance
- Pagination performance
- Frontend loading times
- Image loading performance
- Concurrent requests
- Recommendation response times
- AI response times

Performance targets must be established
using measured application behaviour.

No production scalability claims are
made at this development stage.

## 24. AI and Machine Learning Evaluation

Status: Planned

Future AI features require specialised
evaluation in addition to traditional
software testing.

### Recommendation Engine

Evaluation areas:

- Ingredient matching accuracy
- Dietary preference matching
- Recommendation relevance
- Ranking quality
- Cooking time constraints
- Difficulty constraints
- Handling unavailable ingredients

Potential evaluation metrics:

- Precision at K
- Recall at K
- Mean reciprocal rank
- Recommendation coverage
- User feedback

Metrics will be selected according
to the implemented algorithm and
available evaluation data.

### AI Cooking Assistant

Evaluation areas:

- Recipe grounding
- Factual accuracy
- Instruction consistency
- Response relevance
- Unsupported claims
- Unsafe cooking advice
- Prompt injection resistance

### Ingredient Substitution

Evaluation areas:

- Culinary suitability
- Ingredient availability
- Dietary compatibility
- Allergen awareness
- Contextual relevance

AI-generated recommendations must not
be treated as guaranteed allergen-safe.

## 25. Defect Management

Identified defects should be recorded
with the following information:

| Field | Description |
|---|---|
| Defect ID | Unique identifier |
| Module | Affected component |
| Description | Explanation of the issue |
| Severity | Critical, High, Medium or Low |
| Reproduction steps | Steps to reproduce |
| Expected result | Intended behaviour |
| Actual result | Observed behaviour |
| Status | Current resolution state |
| Resolution | Corrective action |

Proposed defect lifecycle:

    Open
      -> Investigating
      -> In Progress
      -> Resolved
      -> Retested
      -> Closed

A defect should only be closed after
its corrective action has been verified.

## 26. Known Outstanding Verification Items

### QA-001 - Combined Regression Runner

Issue:

The combined backend regression runner
does not consistently interpret the
individual module test summaries.

Status: Open

### QA-002 - Database Schema Fingerprints

Issue:

Thirty restored table schema fingerprint
comparisons failed despite matching
record contents.

Status: Open

### QA-003 - Related Recipe Integration

Issue:

A previous integration test did not
identify the selected recipe in the
related ingredient recipe response.

The exact response contract and final
test correction require verification.

Status: Open

### QA-004 - Complete Security Regression

Issue:

Final security regression results have
not been confirmed.

Status: Pending verification

### QA-005 - Administrative Conflict Handling

Issue:

Some administrative publication and
moderation conflict paths require
additional verification.

Status: Pending verification

### QA-006 - Fresh Installation Reproducibility

Issue:

The distributed schema and seeders
have not been verified to reproduce
the complete extended database.

Status: Pending verification

## 27. Quality Assurance Checklist

- [x] Core backend development
- [x] API route inventory verification
- [x] Authentication standalone test run
- [x] Recipe search standalone test run
- [x] Recipe submission regression run
- [x] Private database backup creation
- [x] Backup checksum verification
- [x] Database restoration
- [x] Database record content comparison
- [ ] Complete backend regression
- [ ] Complete security regression
- [ ] Complete integration regression
- [ ] Complete database schema verification
- [ ] Fresh installation verification
- [ ] Frontend functional testing
- [ ] Responsive interface testing
- [ ] Accessibility testing
- [ ] Performance testing
- [ ] AI recommendation evaluation
- [ ] AI cooking assistant evaluation
- [ ] Ingredient substitution evaluation
- [ ] Production deployment verification

## 28. Release Criteria

A production-ready release should require:

- Passing critical functional tests
- Passing security regression tests
- Verified database integrity
- Verified database recovery
- Resolution of critical defects
- Verified frontend functionality
- Reviewed AI safety controls
- Secure deployment configuration
- Updated project documentation

The current backend checkpoint is a
development milestone rather than
a production-ready release.

## 29. Related Documentation

- README.md
- docs/architecture.md
- docs/database.md
- docs/api-reference.md
- docs/installation.md
- docs/security.md

## 30. Document Information

Project: Tasteora AI

Document: Testing and Quality Assurance

Version: 1.0

Status: Active development

This document must be updated whenever
new test results, defects or application
features are introduced.
