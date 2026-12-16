# NHL HR Laragon Deployment Checklist

This checklist prepares a production-style Windows/Laragon deployment. It does not
apply migrations or modify employee, payroll, or database records.

## Before deployment

1. Back up `nhl_hr`, application files, and `storage/uploads/`.
2. Review and reconcile the existing duplicate allowance and deduction assignments.
3. Decide the approved migration 009/010 remediation plan before applying those migrations.
4. Create a restricted database account:

   ```sql
   CREATE USER 'nhl_hr_app'@'localhost' IDENTIFIED BY 'YOUR_STRONG_PASSWORD';
   GRANT SELECT, INSERT, UPDATE, DELETE ON nhl_hr.* TO 'nhl_hr_app'@'localhost';
   FLUSH PRIVILEGES;
   ```

5. Create a separate migration account used only for database DDL:

   ```sql
   CREATE USER 'nhl_hr_migrator'@'localhost' IDENTIFIED BY 'ANOTHER_STRONG_PASSWORD';
   GRANT SELECT, INSERT, CREATE, ALTER, INDEX, REFERENCES ON nhl_hr.* TO 'nhl_hr_migrator'@'localhost';
   FLUSH PRIVILEGES;
   ```

## Package preparation

Run:

```powershell
powershell -ExecutionPolicy Bypass -File deploy\prepare-laragon-package.ps1
```

The script excludes tests, Node dependencies, PHPUnit, Playwright configuration,
Git metadata, and source development artifacts. Runtime PHP dependencies under
`vendor/` are copied into the package.

## Database backup

From PowerShell, enter a password when prompted:

```powershell
$password = Read-Host "Database password" -AsSecureString
powershell -ExecutionPolicy Bypass -File deploy\backup-laragon-database.ps1 `
  -DatabaseName "nhl_hr" -DatabaseUser "nhl_hr_app" -DatabasePassword $password
```

Verify the SQL file in `deploy/backups/` and test restoration on a separate
database before deployment.

## Server configuration

1. Point an Apache virtual host document root at `public/`.
2. Use `deploy/laragon-apache-vhost.conf.example` only as a template.
3. Set secrets as Apache environment values, Laragon environment variables, or
   Windows process environment variables. Do not place real secrets in source.
4. Set `APP_ENV=production`, `NHL_COOKIE_SECURE=true` for HTTPS, and a restricted
   `NHL_DB_USER`.
5. Ensure `storage/` exists outside the document root and the application account
   can read/write `storage/uploads/photos` and `storage/uploads/documents`.

## Migration readiness

Before applying anything, inspect pending migrations:

```powershell
$env:APP_ENV = "development"
$env:NHL_DB_NAME = "nhl_hr"
$env:NHL_DB_USER = "nhl_hr_migrator"
$env:NHL_DB_PASS = "migration-account-password"
php database/migration-status.php
```

This command is read-only. It does not apply migrations and does not modify data.
Do not run `database/schema.sql` against `nhl_hr`.

Apply migrations only after:

- a verified backup exists,
- 009/010 duplicate assignments have been reconciled,
- the SQL migrations have been tested on `nhl_hr_test`,
- a rollback/recovery plan is approved.
  Migration 024 requires normalized identity uniqueness and may stop if
  duplicate live phone/email/NIN values exist. Migration 025 adds server-code
  sequences. Migration 026 adds bulk-import re-upload protection.

The deployment operator may then run:

```powershell
$env:APP_ENV = "development"
$env:NHL_DB_NAME = "nhl_hr"
$env:NHL_DB_USER = "nhl_hr_migrator"
$env:NHL_DB_PASS = "migration-account-password"
php database/migrate.php
```

This command modifies the live schema and must remain a separate manual approval.

## Post-deployment verification

1. Confirm login works with the HR administrator account.
2. Verify employee and payroll pages load.
3. Verify private photo/document delivery.
4. Restore and verify a production-style backup on a separate database.
5. Restore the runtime user environment; do not leave migration credentials on the
   web process.
6. Verify `APP_ENV=production` hides PHP errors and rejects a root/blank database account.
