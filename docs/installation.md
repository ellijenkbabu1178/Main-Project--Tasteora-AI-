
# Tasteora AI - Installation and Configuration Guide

## 1. Introduction

This document explains how to install, configure and run
Tasteora AI in a local Windows development environment.

The application uses PHP, MySQL, Apache and a REST API.

The modern frontend and artificial intelligence modules
will be integrated during subsequent development stages.

## 2. System Requirements

### Recommended Hardware

| Component | Recommendation |
|---|---|
| Processor | Modern 64-bit processor |
| RAM | 8 GB or higher |
| Storage | At least 10 GB available |
| Internet | Required for initial setup and future AI services |

These are recommended development specifications,
not independently benchmarked minimum requirements.

### Software Requirements

| Software | Requirement |
|---|---|
| Operating System | Windows 10 or Windows 11 |
| WampServer | Compatible 64-bit release |
| Apache | 2.4 series |
| PHP | 8.4 or newer |
| MySQL | Compatible modern MySQL release |
| phpMyAdmin | Database administration |
| Git | Version control |
| Visual Studio Code | Development environment |
| Browser | Chrome, Edge or Firefox |

## 3. Development Environment

The current development environment includes:

- Windows 11 64-bit
- WampServer 3.4.3
- Apache 2.4
- PHP 8.4 and 8.5 development runtimes
- MySQL 9.7.4
- phpMyAdmin 5.2.3
- Visual Studio Code
- Git and GitHub

Other software versions may require compatibility testing.

## 4. Clone the Repository

Open PowerShell in the directory where the project
should be installed.

```powershell
git clone https://github.com/ellijenkbabu1178/Main-Project--Tasteora-AI-.git
```

Navigate into the project directory:

```powershell
cd "Main-Project--Tasteora-AI-"
```

Open the project in Visual Studio Code:

```powershell
code .
```

If the project is already cloned, this step can be skipped.

Do not initialise another Git repository inside
the existing project directory.

## 5. Install and Start WampServer

Install a compatible 64-bit version of WampServer.

Install any required Microsoft Visual C++
Redistributable packages.

Start WampServer and confirm that Apache and MySQL
are running successfully.

The WampServer tray icon should normally become green
when all configured services are running.

Default installation directory:

    C:\wamp64

Local server URL:

    http://localhost

Database administration interface:

    http://localhost/phpmyadmin

The exact phpMyAdmin URL may vary by installation.

## 6. Configure PHP

Confirm the installed PHP version.

Example PowerShell command:

```powershell
$php = "C:\wamp64\bin\php\php8.5.13\php.exe"

& $php -v
```

Adjust the executable path to match the installed version.

### Required PHP Extensions

- PDO
- PDO MySQL
- mbstring
- JSON
- cURL
- OpenSSL
- Session support

Check available extensions:

```powershell
& $php -m
```

The Apache PHP runtime and command-line PHP runtime
should be checked separately because their configuration
may differ.

## 7. Create the Database

Open phpMyAdmin and select the SQL tab.

Execute:

```sql
CREATE DATABASE IF NOT EXISTS tasteora_ai
CHARACTER SET utf8mb4
COLLATE utf8mb4_unicode_ci;
```

Select the tasteora_ai database.

Do not execute destructive schema imports against
an existing database containing important records.

## 8. Import the Database Schema

The project schema is located at:

    database/tasteora.sql

For a fresh installation:

1. Open the empty tasteora_ai database.
2. Select Import.
3. Choose database/tasteora.sql.
4. Select SQL format.
5. Use UTF-8 character encoding.
6. Execute the import.

Verify the imported tables:

```sql
SHOW TABLES FROM tasteora_ai;
```

The current development database contains 32 tables.

The distributed schema must be checked against this
inventory before a complete installation can be guaranteed.

## 9. Create a Restricted Database Account

The application must not use the MySQL root account
for normal database operations.

Execute the following SQL using an administrative account.

Replace the example password with a unique, strong password.

```sql
CREATE USER 'tasteora_app'@'localhost'
IDENTIFIED BY 'REPLACE_WITH_A_STRONG_PASSWORD';

GRANT SELECT, INSERT, UPDATE, DELETE
ON tasteora_ai.*
TO 'tasteora_app'@'localhost';
```

Verify the assigned privileges:

```sql
SHOW GRANTS FOR 'tasteora_app'@'localhost';
```

If the account already exists, do not recreate it
or change its password unnecessarily.

The restricted application account does not require
database creation or schema modification privileges.

## 10. Configure the Database Connection

Create the following private configuration file:

    backend/config/database.local.php

Example configuration:

```php
<?php

declare(strict_types=1);

return [
    'host' => 'localhost',
    'port' => 3306,
    'database' => 'tasteora_ai',
    'username' => 'tasteora_app',
    'password' => 'REPLACE_WITH_YOUR_PASSWORD',
    'charset' => 'utf8mb4'
];
```

Replace the example password with the actual password
assigned to the restricted application account.

Save the file using UTF-8 without BOM.

The PHP opening tag must appear at the beginning
of the file.

The application database connection implementation
is located at:

    backend/config/database.php

The private configuration file must remain excluded
from version control.

Verify the Git exclusion:

```powershell
git check-ignore backend/config/database.local.php
```

Never publish actual database passwords.

## 11. Seed the Database

The original development datasets are located at:

    database/datasets/ingredients.json
    database/datasets/recipes.json

The corresponding seeders are located at:

    database/seeders/seed-ingredients.php
    database/seeders/seed-recipes.php
    database/seeders/seed-all.php

For a fresh database with the compatible schema,
run the main seeder:

```powershell
$php = "C:\wamp64\bin\php\php8.5.13\php.exe"

& $php "database\seeders\seed-all.php"
```

The original seeders provide the baseline
recipe and ingredient dataset.

They may not reproduce all 1403 records currently
present in the extended development database.

Additional reviewed datasets and migrations will
be required for complete reproducibility.

## 12. Configure the Apache Virtual Host

The application must use the public directory
as its web document root.

Example Apache configuration:

```apache
<VirtualHost *:80>
    ServerName tasteora.local

    DocumentRoot "C:/Projects/Tasteora-AI/public"

    <Directory "C:/Projects/Tasteora-AI/public">
        Options None
        AllowOverride None
        Require local
        DirectoryIndex index.php

        <FilesMatch "^\.">
            Require all denied
        </FilesMatch>
    </Directory>

    RewriteEngine On

    RewriteRule ^/api/v1/?$ /api/v1/index.php [END]

    RewriteRule ^/api/v1/(?!index\.php$).+$ /api/v1/index.php [END]

    ErrorLog "logs/tasteora-error.log"
    CustomLog "logs/tasteora-access.log" combined
</VirtualHost>
```

Replace the example project directory with the
actual project location.

The Apache virtual host configuration file is
typically named:

    httpd-vhosts.conf

Its location depends on the installed Apache version.

Ensure Apache mod_rewrite is enabled.

Do not expose the entire project directory
as the public document root.

The backend, database, tests and private configuration
directories must remain outside the public document root.

## 13. Configure the Windows Hosts File

Open the Windows hosts file using a text editor
with administrator privileges.

File location:

    C:\Windows\System32\drivers\etc\hosts

Add the following entry if it does not already exist:

    127.0.0.1 tasteora.local

Save the file.

Restart Apache or restart all WampServer services.

The local hostname should now resolve to the
development workstation.

## 14. Launch Tasteora AI

Open the following URL in a browser:

    http://tasteora.local

The application should display its current
public interface.

The API base URL is:

    http://tasteora.local/api/v1

The modern dynamic frontend will be implemented
during the next development phase.

## 15. Verify API Availability

Run the following in PowerShell:

```powershell
$baseUrl = "http://tasteora.local/api/v1"

Invoke-RestMethod "$baseUrl/health" |
    ConvertTo-Json -Depth 10
```

The API should return a successful JSON response.

Test the recipe endpoint:

```powershell
Invoke-RestMethod "$baseUrl/recipes?page=1&limit=3" |
    ConvertTo-Json -Depth 10
```

Test the ingredient endpoint:

```powershell
Invoke-RestMethod "$baseUrl/ingredients?page=1&limit=3" |
    ConvertTo-Json -Depth 10
```

Test recipe search:

```powershell
Invoke-RestMethod "$baseUrl/recipes/search?q=Puttu" |
    ConvertTo-Json -Depth 10
```

These requests are read-only and do not require
the MySQL root password.

## 16. Authentication Configuration

The application uses PHP sessions.

The frontend must:

1. Retrieve a CSRF token.
2. Include the session cookie.
3. Submit authentication requests.
4. Store the refreshed CSRF token in application memory.
5. Include the current token in protected mutations.

Authentication and permissions are enforced
by the backend.

Production environments must use HTTPS.

## 17. Running Development Tests

The project includes:

- Model tests
- Validator tests
- Service tests
- API tests
- Security tests
- Integration tests
- Database verification scripts

Before running tests that create or delete records,
use an isolated development environment and maintain
a verified database backup.

Example backend test command:

```powershell
& $php "tests\run-backend-tests.php"
```

Example integration test command:

```powershell
& $php "tests\run-integration-tests.php"
```

The complete regression results remain subject
to final verification.

Do not assume every test has passed simply
because the application is accessible.

## 18. Database Backup and Recovery

Private database backups must be stored outside
the Git repository and public document root.

A separate recovery database should be used
when testing backup restoration.

Example recovery database:

    tasteora_ai_restore_test

Do not restore a backup directly over the
active application database without a reviewed
recovery procedure.

The current development backup recovered:

- 32 tables
- 1403 records
- Matching record content fingerprints

Outstanding schema fingerprint differences
require further investigation.

## 19. Troubleshooting

### WampServer Icon Is Not Green

Possible causes:

- Apache is not running.
- MySQL is not running.
- A required port is occupied.
- A required Visual C++ runtime is missing.

Check the WampServer service status and logs.

### PHP Command Is Not Recognised

Use the full path to the PHP executable.

Example:

```powershell
& "C:\wamp64\bin\php\php8.5.13\php.exe" -v
```

Adjust the version directory as required.

### Database Connection Failed

Check:

- MySQL service status
- Database name
- Hostname
- Port
- Application username
- Application password
- Assigned database privileges

Do not expose passwords in screenshots or logs.

### API Returns 404

Check:

- Apache virtual host configuration
- Windows hosts file
- Public document root
- Apache mod_rewrite
- API rewrite rules
- API route registration

### API Returns 403

Possible causes:

- Insufficient permissions
- Invalid CSRF token
- Missing CSRF token
- Request origin restrictions
- Apache access restrictions

### API Returns 500

Inspect the PHP and Apache error logs.

Do not enable public exception output
in production environments.

### MySQL Requests a Password

Administrative MySQL commands may request
the MySQL account password.

This is expected when using the password option.

If the local account has no password,
press Enter when prompted.

Do not remove authentication requirements
merely to avoid repeated prompts.

### PHP Strict Types Error

Ensure the PHP file begins with the PHP opening tag.

Save the file as UTF-8 without BOM.

The strict_types declaration must appear before
other executable statements.

## 20. Production Deployment Requirements

Before production deployment:

- Configure HTTPS.
- Use environment-specific database credentials.
- Configure secure session cookies.
- Review API origin restrictions.
- Implement appropriate rate limiting.
- Implement production monitoring.
- Configure automated database backups.
- Review database indexes.
- Complete regression testing.
- Complete security testing.
- Verify all database schema definitions.
- Remove development test accounts.
- Configure secure AI provider credentials.
- Review privacy and data retention requirements.

The current local configuration is not intended
for direct public internet exposure.

## 21. Installation Checklist

- [ ] Git repository cloned
- [ ] WampServer installed
- [ ] Apache running
- [ ] MySQL running
- [ ] PHP runtime verified
- [ ] Required PHP extensions enabled
- [ ] Database created
- [ ] Reviewed schema imported
- [ ] Restricted database account configured
- [ ] Private database configuration created
- [ ] Database seeded
- [ ] Apache virtual host configured
- [ ] Windows hosts file configured
- [ ] Application accessible
- [ ] API health endpoint accessible
- [ ] Recipe endpoint accessible
- [ ] Ingredient endpoint accessible
- [ ] Private credentials excluded from Git
- [ ] Development tests reviewed
- [ ] Database backup available

## 22. Related Documentation

- README.md
- docs/architecture.md
- docs/database.md
- docs/api-reference.md

## 23. Document Information

Project: Tasteora AI

Document: Installation and Configuration Guide

Version: 1.0

Environment: Local Windows development

Status: Active development
